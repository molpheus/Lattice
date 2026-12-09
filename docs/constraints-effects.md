# Phase 3：Constraint・Effect・トランザクション・シミュレーション

## 制約を定義する

Constraintは必要なFactとリソースを引数で受け取り、Decisionを返す通常のPHPメソッドです。
登録したクラスにつき一つの `#[Constraint]` メソッドを定義します。

```php
use Lattice\Attribute\Constraint;
use Lattice\Decision;

final class Authenticated
{
    #[Constraint]
    public function verify(AccessToken $token, TokenVerifier $verifier): Decision
    {
        return Decision::from($verifier->valid($token->value));
    }
}
```

TokenVerifierや認証方式は利用側で実装・登録します。
`Decision::allow()`、`Decision::deny($reason)`、`Decision::from($bool, $reason)` を使用できます。
Decision以外の戻り値型、省略可能・nullable・参照・可変長引数などは登録時に拒否します。
`true` や `null` を暗黙に許可として扱うことはありません。

```php
$app->register(Authenticated::class, OrderOwnership::class, FetchOrder::class, CreateOrderView::class);
$app->resource(TokenVerifier::class, $verifier);
$app->intent('order.view')
    ->input(AccessToken::class, OrderId::class)
    ->require(OrderOwnership::class)
    ->result(OrderView::class);
```

必要な制約が未登録ならビルドエラーです。制約の依存不足、Factと制約をまたぐ循環も拒否します。
ConstraintはDecisionを生成するFactの候補にはならず、成立条件として計画に入ります。

## 読み取り前の制約

Intentの所有権制約がOrderを必要とする場合、その判定のためにOrderを取得します。
認証前の読み取りを防ぐには、取得Operationに認証の制約を指定します。

```php
use Lattice\Attribute\Operation;

final class FetchOrder
{
    #[Operation(requires: [Authenticated::class])]
    public function execute(OrderId $id, OrderStorage $storage): Order
    {
        return $storage->find($id->value);
    }
}
```

Operationのrequiresは、そのOperationの依存Factを解決する前に判定します。
制約自身にも `#[Constraint(requires: [Authenticated::class])]` と指定できます。
同じ制約が複数の箇所で必要になっても、一つの実行内では一度だけ判定します。
判定結果を別のIntent実行へ持ち越すことはありません。
ConstraintのインスタンスもApplicationで共有します。認可結果やリクエスト固有の情報を
インスタンスに保持せず、その実行の引数から判定してください。

Intentのrequireは最終結果を返すための必須条件です。結果が入力やリソースから得られ、
生成Operationを呼ばない場合にも評価します。
一方、OperationのrequiresはそのOperationを実行する場合の境界です。
どの経路でも必要な条件はIntentにも指定してください。
requireの列挙順だけに認証・機密読み取りの順序を依存させず、保護対象Operationに制約を宣言します。

拒否は `ConstraintViolation` になり、後続の処理とEffectを実行しません。
HTTPでは拒否理由を隠したJSONの403を返します。入力検証で422が必要な場合は
`InputException` を使用できます。HTTP、内部呼び出し、シミュレーションで制約は共通です。

## 副作用を宣言する

Effectの要求は通常のPHPオブジェクトです。要求の内容が後から変わらないようreadonly等で不変にし、OperationからはOutcomeを返します。

```php
#[Operation(produces: User::class, requires: [RegistrationOpen::class])]
public function execute(RegistrationInput $input): \Lattice\Outcome
{
    $user = new User($input->name, $input->email);
    return \Lattice\Outcome::of($user)
        ->effect(new SaveUser($user))
        ->effect(new QueueWelcomeMail($user));
}
```

PHPの戻り値型はOutcomeなので、実際のFact型をproducesに明示します。
producesのないOutcome、通常の戻り値へのproduces指定、Outcome自体をpayload型にする指定は拒否します。
実行時にもOutcome内の値が宣言型を満たすか検証します。
Outcomeは不変で、effectを呼ぶと要求を追加した新しいOutcomeを返します。

IntentのresultはUser等のFact型です。`run()` はUserを返し、Outcomeをそのまま返しません。
後続のOperationも同じUserをFactとして受け取れます。

## ハンドラーの登録と実行順序

```php
$app->effect(SaveUser::class, static function (SaveUser $effect) use ($db): void {
    $db->prepare('INSERT INTO users (email, name) VALUES (?, ?)')
        ->execute([$effect->user->email, $effect->user->name]);
});
```

コールバックや呼び出し可能なオブジェクト／メソッドを明示登録します。
Effectの具象クラスと完全一致するハンドラーを一つ登録します。インターフェースへの
暗黙の振り分け、クラスの自動探索、ハンドラー引数への自動DIは行いません。

実行の流れは次のとおりです。

1. 入力を検証し、制約とOperationを計画順に実行する。
2. OutcomeからFactとEffect要求を取り出す。この時点ではハンドラーを呼ばない。
3. 全処理が成功したら、要求された全クラスのハンドラーがあるか確認する。
4. TransactionManagerがあれば開始し、要求を宣言順に実行する。
5. 成功時にコミットし、Intentの結果を返す。

複数Operationが要求したEffectは計画の実行順、各Outcome内ではeffect呼び出し順になります。
途中で制約の拒否やOperationの例外が起きた場合、すでに収集した要求も実行しません。
必要なハンドラーの不足も最初の書き込み前に検出します。
ハンドラーは失敗を例外として通知してください。戻り値は使用しません。

ハンドラーの実行時に例外が起きたら、以降のEffectは呼びません。
`EffectException` で元の例外を `getPrevious()` に保持します。
ハンドラー自体が別の書き込みを直接行う場合、その全てを検証できるという意味ではありません。

## トランザクションとOutbox

```php
$db = new PDO($dsn, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$app->transaction(new \Lattice\Effects\PdoTransactionManager($db));
```

同じPDO接続をハンドラーでも使うと、その接続上の書き込みを一つのトランザクションで扱えます。
独自のDB等には `TransactionManager` のbegin・commit・rollbackを実装できます。
Effectがなければトランザクションを開始しません。
トランザクション範囲はEffectの実行部分です。制約・読み取りとの競合制御が必要な処理では、
ハンドラー内の条件付き更新やバージョン確認なども利用側で実装してください。
開始が成功した後のハンドラー・コミットの例外ではrollbackを試みます。
rollbackにも失敗した場合は、その情報をEffectExceptionへ含めます。

PDO版は既存のトランザクションへの暗黙の参加を拒否します。呼び出し元が開始した
トランザクションを勝手にコミット・ロールバックしません。入れ子やsavepointは未対応です。

TransactionManagerを指定しなければ、ハンドラーは逐次実行し、自動ロールバックしません。
PDO以外の接続、メール、HTTP、ファイル等への変更を一括で巻き戻す保証はありません。

メール等はQueueWelcomeMailのハンドラーで直接送信する代わりに、同じDBのOutboxへ
配信要求を保存します。付属の例はユーザー保存とOutbox登録を同じ接続で行います。
配信ワーカー、再試行、冪等性キー、実行履歴、exactly-onceの保証は今回の範囲には含めません。
再実行が必要なアプリでは重複を防ぐ契約を利用側で設計してください。

## シミュレーション

```php
$result = $app->simulate('user.register')
    ->with(new RegistrationInput('Alice', 'alice@example.com'))
    ->replace(UserLookup::class, new FakeUserLookup())
    ->run();

$result->assertOutput(User::class)
    ->assertEffect(SaveUser::class, 1)
    ->assertEffect(QueueWelcomeMail::class, 1)
    ->assertNoEffectsExecuted();

$user = $result->output;
$effects = $result->effects;
```

シミュレーションも入力と制約を検証します。拒否や型不一致は通常実行と同じ例外です。
EffectハンドラーとTransactionManagerは呼ばず、ハンドラー未登録の状態でも要求を検証できます。
登録済みのリソース型に合うFakeへ置き換えられます。未知のリソースの追加や型不一致は拒否します。
元のApplicationのリソース登録は変更しません。

Operationインスタンス自体はApplicationで共有するため、リクエスト固有の状態を保持しない設計にします。
`assertNoEffectsExecuted()` が確認するのはEffectハンドラーを実行していないことです。
PHPメソッド内の任意のI/Oを検出・禁止するものではありません。そのため、外部書き込み全体を
証明する `assertNoExternalWrites()` は提供しません。副作用をEffectへ分離し、外部リソースはFakeへ差し替えてください。

## 生成PHPとキャッシュ

制約判定は生成PHPにも直接の呼び出しとして含め、Outcomeからの取り出しも生成します。
Effectの実行とシミュレーションの切り替えは共通のExecutionPlanで制御します。
`verifySources: false` でも制約と生成型の契約を照合し、実行時にはDecisionを毎回評価します。

Effectハンドラー、TransactionManager、リソースの実体は読み込み側のApplicationから受け取ります。
ハンドラーやトランザクション設定の変更はメモリ上の計画を無効化します。必要に応じて再度
`loadCompiled()` を呼ぶと、同じ生成コードを新しい実体へ結び直せます。
これらのコールバックや接続は生成ファイルに保存しません。

キャッシュ形式はバージョン2です。Phase 2の生成物は再ビルドしてください。
`compile($file)` では、既存のLattice生成ファイルを自動再生成できます。

## 実行できる例

DBを使わないシミュレーションです。

```sh
php examples/simulation.php
php bin/lattice build --bootstrap=examples/registration-bootstrap.php --output=generated/registration.php
php examples/simulation.php generated/registration.php
```

PDO SQLiteを有効にすると、実際のユーザー保存とOutbox書き込みも確認できます。

```sh
php examples/registration.php
php examples/registration.php generated/registration.php
```

シミュレーション後はusers=0・outbox=0、通常実行後はusers=1・outbox=1になります。
この例はインメモリDBを使い、メールは送信しません。
`tests/phase3.php` は通常実行・生成PHPでの制約境界、拒否時の副作用破棄、現在のハンドラーへの
再結合、シミュレーション、SQLiteのコミット・ロールバックを検証します。
SQLiteドライバーがない環境ではDB結合テストをSKIPと表示します。
