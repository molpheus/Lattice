# Lattice

*Application as an Execution Graph*

アプリケーションを、情報（Fact）と処理（Operation）の依存関係で定義するPHPランタイムです。
Intentに必要な入力と最終出力を宣言すると、Plannerが必要なOperationを逆引きし、同期実行します。
HTTP、MVC、ORM、DIコンテナには依存しません。

現在は **Phase 6まで実装済み** です。
依存検証、PHPコード生成・永続キャッシュ、Constraint、Effect、トランザクション、シミュレーションと
HTTP・CLI・JSON・PDO接続のアダプターを備えています。同じIntentをHTTPとCLIから実行できます。
開発用CLIから機能・ページのひな形を生成し、依存グラフの検査・可視化・変更影響の確認ができます。
協調的な非同期I/O、常駐プロセスプール、HTTP経由の別ノードへの実行委譲にも対応します。

## 実行環境

- PHP 8.2以上
- 実行時の外部パッケージ依存なし
- Composer対応（サンプルとテストはComposerなしでも実行可能）

```sh
php examples/profile.php
php tests/run.php
php tests/compiler.php
php tests/phase3.php
php tests/phase4.php
php tests/inspection.php
php tests/runtime.php
php tests/benchmarks.php
php tests/http.php
php tests/console.php
```

Composerを使用する場合は、`composer install` 後に `vendor/autoload.php` を読み込みます。
`composer test` と `composer example` でも実行できます。
このリポジトリの `autoload.php` は、依存なしでサンプルとテストを動かすためのものです。

### Dockerで動作確認

Docker Desktopを起動し、Linuxコンテナが利用可能な状態で、リポジトリのルートから実行します。
以下はPowerShell用です。ホストへのPHPインストールは不要です。

```powershell
docker run --rm --mount "type=bind,source=$PWD,target=/app,readonly" --workdir /app php:8.2-cli php -d error_reporting=-1 tests/run.php
docker run --rm --mount "type=bind,source=$PWD,target=/app,readonly" --workdir /app php:8.2-cli php examples/profile.php
```

ソースは読み取り専用でマウントし、実行終了時にコンテナを削除します。
初回は公式PHPイメージをダウンロードします。
2026年12月3日にDocker Engine 29.5.2／Linux・PHP 8.2.36で、38件のテスト、
全PHPファイルの構文検査、サンプルのAlice・BobのJSON出力を確認しました。

Phase 4ではWindows・DockerのLinux/PHP 8.2の両方で全テストを確認しています。
SQLiteの確定・ロールバック、生成済みプランによる実HTTP通信（JSON・フォーム・HEAD・エラー応答）と
同じプランを使うCLI実行も確認しています。詳しいAPIは [docs/adapters.md](docs/adapters.md) を参照してください。

## 使い方

Factは基底クラスやインターフェースを要求しない通常のPHPオブジェクトです。
同一Contextで共有するため、原則として不変にします。

```php
use Lattice\Application;
use Lattice\Attribute\Operation;

final readonly class UserId
{
    public function __construct(public int $value) {}
}

final readonly class UserProfile
{
    public function __construct(public int $id, public string $name) {}
}

interface UserStorage
{
    public function find(int $id): UserProfile;
}

final class FetchUser
{
    #[Operation]
    public function execute(UserId $id, UserStorage $storage): UserProfile
    {
        return $storage->find($id->value);
    }
}

$storage = new class implements UserStorage {
    public function find(int $id): UserProfile
    {
        return new UserProfile($id, 'Alice');
    }
};

$app = new Application();
$app->register(FetchUser::class);
$app->resource(UserStorage::class, $storage);
$app->intent('user.profile')
    ->input(UserId::class)
    ->result(UserProfile::class);

$app->compile();
$profile = $app->run('user.profile', new UserId(1));
```

クラスの配置先やディレクトリ名は任意です。自動探索せず、`register()` したクラスの
`#[Operation]` メソッドだけを登録します。引数付きコンストラクターが必要なクラスは、
`register(new FetchUser(...))` のようにインスタンスを渡します。
リソースもインスタンス、または必須コンストラクター引数のない実装クラス名で明示登録します。

## 計画と実行の契約

1. Intentの出力から必要なOperationを再帰的に探し、依存先から実行する計画を作ります。
2. 宣言された入力とリソースは解決の終端です。これらを生成するOperationは呼びません。
3. 同一Fact型を複数のOperationが必要としても、一つの実行につき一度だけ生成します。
4. 到達可能な依存の不足・循環・複数生成元はコンパイルエラーです。到達しないOperationは計画に含めません。
5. 入力は実行前にすべて検証します。欠落、重複、未宣言のFactを拒否します。未使用でも宣言した入力は必須です。
6. 毎回新しいContextを作ります。Factを別の実行へ持ち越しません。

型は完全一致で解決します。例えばOperationが具象型を返す場合、そのインターフェース型の
生成元には自動的に採用しません。Operationの宣言する戻り値型を揃えてください。
入力オブジェクトとリソースの値には、宣言したインターフェースの実装を渡せます。
入力オブジェクトが複数の宣言型に該当する場合は曖昧さとして拒否します。
同じ型を入力とリソースの両方には登録できません。

Operationは、必須の非nullクラス／インターフェース型の引数と、一つの同様の戻り値型を持つ
publicなインスタンスメソッドに限定します。スカラー、union、intersection、nullable、
`self` / `static` / `parent`、参照渡し、可変長引数、省略可能引数は未対応です。
引数なしのOperationは利用できます。登録済みクラスに複数のOperationを定義することもできます。

`compile()` は全Intentを検証し、メモリ上に計画を保持します。未コンパイルの状態では
`plan()` / `run()` が初回にコンパイルします。定義や登録を変更するとキャッシュを破棄します。
リフレクションは登録・定義時に使い、計画の実行中はメソッドを直接呼びます。
`build()` ではこの計画を直接呼び出しのPHPへ変換し、`loadCompiled()` で別のプロセスから再利用できます。

```php
$plan = $app->plan('user.profile');
foreach ($plan->steps as $step) {
    echo $step->id() . ($step instanceof \Lattice\ConstraintDefinition ? ' [constraint]' : ' -> ' . $step->output) . PHP_EOL;
}
```

取得済みの計画は定義のスナップショットです。その後アプリケーションの定義を変更しても
既存の計画は変化しません。最新の定義を使う場合は再び `plan()` / `run()` を呼びます。

## PHPコード生成と永続キャッシュ

Applicationを返すPHPファイルを指定してビルドします。まず付属の例で確認できます。

```sh
php bin/lattice build --bootstrap=examples/bootstrap.php --output=generated/plans.php
php examples/compiled.php
# {"value":42}
```

自分のアプリでは `bootstrap.php` に明示登録とIntent定義を記述し、Applicationを返します。

```php
// 本番：ビルド済みの計画を厳密に読み込む。
$app = require __DIR__ . '/bootstrap.php';
$app->loadCompiled(__DIR__ . '/generated/plans.php');

// 開発：キャッシュが欠落・古い・破損していれば再生成する。
// $app->compile(__DIR__ . '/generated/plans.php');
```

生成コードは依存解決済みの順番でOperationを呼び出します。Operationや接続オブジェクトの状態は
保存せず、実行時のApplicationから受け取ります。入力検証とContextの分離は維持します。
既定では定義・対象ソース・PHPのmajor/minorバージョンが変わるとキャッシュを無効化し、
`loadCompiled()` は不一致を例外にします。HTTPルーターも読み込んだ計画を利用できます。

登録時のリフレクションと読み込み時のソース・整合性確認は実行時にも行います。
小さなグラフでは、この確認コストが通常の依存解析より大きくなる場合があります。
ソースを固定したリリースでは `loadCompiled($file, verifySources: false)` でソース内容の照合を省き、
型・依存契約と生成ファイルの整合性を確認するモードも利用できます。
詳しい契約とデプロイ手順は [docs/compiler.md](docs/compiler.md) を参照してください。

## 制約・副作用・シミュレーション

`#[Constraint]` のメソッドは `Decision` を返し、IntentまたはOperationの成立条件になります。
Intentに指定した制約は、結果が入力やリソースから得られる場合も省略しません。
データ取得前の認証が必要な場合は、そのOperation自体に `#[Operation(requires: [Authenticated::class])]`
を指定します。制約の依存不足や循環もビルド時に検出します。

副作用を宣言するOperationは、生成するFact型を明示します。

```php
#[Operation(produces: User::class)]
public function execute(RegistrationInput $input): \Lattice\Outcome
{
    $user = new User($input->name, $input->email);
    return \Lattice\Outcome::of($user)
        ->effect(new SaveUser($user))
        ->effect(new QueueWelcomeMail($user));
}
```

ハンドラーは `$app->effect(SaveUser::class, $handler)` で明示登録します。
すべての制約とOperationが成功してから、ハンドラーの存在を全件確認し、宣言順に実行します。
`$app->transaction(new PdoTransactionManager($pdo))` を指定すると、同じPDO接続上の
書き込みをコミット・ロールバックできます。メール送信要求は同じDBのOutboxへ保存する構成を使います。

```php
$result = $app->simulate('user.register')
    ->with(new RegistrationInput('Alice', 'alice@example.com'))
    ->run();
$result->assertOutput(User::class)
    ->assertEffect(SaveUser::class)
    ->assertNoEffectsExecuted();
```

シミュレーションでも制約と入力を検証し、EffectハンドラーとTransactionManagerは呼びません。
`replace(ResourceType::class, $fake)` で登録済みリソースを差し替えられます。
生成PHPでも同じ実行境界を使います。

```sh
php examples/simulation.php
php bin/lattice build --bootstrap=examples/registration-bootstrap.php --output=generated/registration.php
php examples/simulation.php generated/registration.php
# PDO SQLiteを有効にして実行
php examples/registration.php generated/registration.php
```

詳細と実行保証の範囲は [docs/constraints-effects.md](docs/constraints-effects.md) を参照してください。

## 状態とエラー

### HTTPとの接続

Intentはそのままで、GET経路からの入力をFactへ変換できます。
以下は上記のユーザー取得アプリに接続する例です。

```php
use Lattice\Exception\InputException;
use Lattice\Http\Request;
use Lattice\Http\Router;

$http = new Router($app);
$http->get('/users/{id}')
    ->intent('user.profile')
    ->bind('id', UserId::class, static function (string $id): UserId {
        if (!preg_match('/^[0-9]{1,9}$/D', $id) || (int) $id < 1) {
            throw new InputException('A positive user id is required.');
        }
        return new UserId((int) $id);
    });
$http->compile();
$http->handleGlobals()->send();
```

結果はJSONへ変換します。GET/HEAD・POST・PUT・PATCH・DELETE・OPTIONSに対応します。
存在しない経路は404、未登録メソッドは405（Allow付き）、入力変換やIntent入力の不備は422、
制約の拒否は403、予期しない例外は詳細を隠して500を返します。
経路の定義不備は `compile()` で検出できます。`handle()` の初回にも自動コンパイルします。
同じ形でメソッドが重なる経路と、Intent入力に一致しないバインドを拒否します。

`->output(static fn (ResultType $result): Response => ...)` を指定すると、Intentの結果から
HTMLなどの独自レスポンスを生成できます。指定しなければJSONを返します。

`->input(Fact::class, $mapper)` でRequest全体からFactを生成し、JSON・URLエンコード形式の本文、
クエリ・ヘッダーを明示的に変換できます。本文の既定上限は1 MiBです。
`->status(201)` で既定JSON応答のステータスを指定し、`onError()` でエラー応答を変更できます。
認証・認可の判定はConstraintで組み込めます。認証方式そのもの、セッション、multipart、
CORS、CSRF、レート制限は提供しません。

### CLI・DBとの接続

```sh
php bin/lattice run --bootstrap=examples/console.php number:double 21
# {"value":42}
php bin/lattice run --bootstrap=examples/console.php number:double 21 --negate
# {"value":-42}
php bin/lattice run --bootstrap=examples/console.php number:double --help
php -S 127.0.0.1:8080 examples/http.php
```

CLIは引数・オプションをFactへ変換し、成功を終了コード0、入力不備を2、制約拒否を3、
実行失敗を1で返します。`Database\Connection` は初回利用時にPDO接続を開き、プリペアドSQLを実行します。
同じConnectionをリソースとTransactionManagerへ登録すると、Effectの書き込みをまとめて確定・取消できます。
DB利用時はPDOと対象DBのドライバーが必要です。ORM、マイグレーション、自動再試行は含みません。
HTTP・CLI・DBの設定例と契約は [docs/adapters.md](docs/adapters.md) を参照してください。

### Contextと実行エラー

Contextの分離は、Factやリソースのディープコピーを意味しません。登録したOperationの
インスタンスとリソースはアプリケーションの生存期間中共有します。
Operationにリクエスト固有の状態を保存せず、Factを変更しない設計にしてください。
常駐Workerはジョブごとに `Application::reset()` を呼び、`Runtime\Resettable` を実装した
リソース・Operation・Constraint・TransactionManagerの状態を解放します。
それ以外の共有インスタンスはステートレスにするか、Resettableを実装してください。

- `DefinitionException`：不正なシグネチャ、重複登録、未定義Intentなど
- `PlanningException`：依存不足、循環、曖昧な生成元、入力とリソースの衝突
- `InputException`：実行時入力の欠落、重複、型の曖昧さ、未宣言入力
- `CacheException`：生成計画の欠落、不一致、破損、書き込み失敗
- `ConstraintViolation`：制約の拒否。HTTPでは理由を隠して403を返す
- `EffectException`：ハンドラーの不足、副作用やトランザクションの失敗
- `DatabaseException`：PDO接続・SQL実行の失敗（元の例外を保持）

Operation内の例外はそのまま呼び出し元に伝わり、宣言された副作用は実行しません。
同期実行では後続のOperationも実行しません。並行実行で既に開始した外部I/Oは取り消せません。
Effectハンドラーの失敗はEffectExceptionに包み、元の例外を保持します。
PHPメソッド内の任意のI/Oを禁止する仕組みはありません。副作用をEffectとして宣言し、
シミュレーションでは必要なリソースも差し替えてください。自動再試行や外部システム全体の
ロールバックは提供しません。

## 実装範囲と次の段階

| 段階 | 内容 | 状態 |
| --- | --- | --- |
| Phase 1 | Intent、Fact、Operation、Context、明示登録、同期実行 | 実装済み |
| Phase 2 | 依存検証、計画キャッシュ、PHPコード生成 | 実装済み（ビルドCLI・永続化・変更検出を含む） |
| Phase 3 | Constraint、Effect、トランザクション、シミュレーション | 実装済み（PDOトランザクションとOutbox書き込み例を含む） |
| Phase 4 | HTTP、CLI、JSON、DBアダプター | 実装済み（本文解析、業務CLI、遅延PDO接続、エラー応答を含む） |
| Phase 5 | テンプレート生成、Inspector、Mermaid、静的解析、変更影響の検出 | 実装済み（登録グラフの静的検証、契約・ソース差分を含む） |
| Phase 6 | 非同期I/O、ワーカー、分散実行 | 実装済み（協調I/O、常駐プロセスプール、認証付きHTTP委譲） |

設計方針と拡張上の注意は [docs/design.md](docs/design.md) を参照してください。

## 検証

`php tests/run.php` は外部ライブラリ不要のテストランナーです。依存順、共有Factの一度限りの生成、
Contextの分離、入力検証、循環・曖昧性・依存不足、定義変更後の再コンパイル、
例外発生後の再実行、未対応シグネチャの拒否を検証します。
PHPの `assert()` 設定には依存しません。

## 機能・ページのテンプレート生成

機能名またはページ名を指定して、実行可能なひな形を生成します。

```sh
php bin/lattice make:feature user.profile
php bin/lattice make:page Dashboard --title="ダッシュボード"
php bin/lattice make:page UserList --path=/users --title="ユーザー一覧" --dry-run
```

機能は `application/Features/User/Profile/` にInput・Result・Operation・登録コード、
ページは `application/Pages/Dashboard/` にデータ・Operation・登録コード・
ルート・HTMLテンプレートを作成します。各生成先のREADMEに登録と実行の例を出力します。
生成したページはIntentから情報を生成し、通常のPHPテンプレートでHTMLを返します。

`--directory` と `--namespace` で出力先と名前空間を変更できます。
既存の生成先を上書きせず、`--dry-run` ではファイルを書き込みません。
Composer経由でインストールしたプロジェクトでは `php vendor/bin/lattice ...` を利用できます。
詳細は [docs/generators.md](docs/generators.md) を参照してください。

## Inspector・依存グラフ・変更影響

```sh
php bin/lattice inspect --bootstrap=examples/bootstrap.php
php bin/lattice inspect number.double --bootstrap=examples/bootstrap.php --format=mermaid
php bin/lattice check --bootstrap=examples/bootstrap.php --format=json
php bin/lattice snapshot --bootstrap=examples/bootstrap.php --output=before.json
php bin/lattice impact --bootstrap=examples/bootstrap.php --baseline=before.json
php bin/lattice impact --bootstrap=examples/bootstrap.php --changed=examples/bootstrap.php
```

Operation・Constraint・Effectを呼ばずに、登録済みグラフを解析します。
Intentごとの実行順、共有Fact、リソース、制約を表示し、依存の不足・循環・曖昧性などをまとめて報告します。
スナップショットは型契約とソースのハッシュを記録し、Intentの追加・削除や変更ファイルの影響を比較できます。
既存の生成済みプランは保持し、通常のIntent実行経路に検査処理を追加しません。
PHPファイルの任意の制御フローや環境変数・DBの値までは解析しません。
手順と検出範囲は [docs/inspection.md](docs/inspection.md) を参照してください。

## 非同期I/O・常駐ワーカー・別ノード実行

```sh
php examples/runtime.php
php bin/lattice worker --bootstrap=examples/worker.php --max-jobs=100
php benchmarks/runtime.php --iterations=20 --warmup=2
```

`runConcurrent()` はConstraintを実行境界にし、独立したOperationの協調I/OをFiberで並行実行します。
既存の `run()` は同期実行を維持します。`Runtime\Io` の待機・ストリーム読み書きは両方で使用できます。
`Runtime\ProcessExecutor` は複数の常駐PHPプロセスにIntent全体を渡し、各ワーカーがリソースを生成します。
`Runtime\RemoteExecutor` は同じJSONプロトコルでHTTP(S)のワーカーへ委譲します。
Factの型と変換はCodecへ明示登録し、任意のPHPオブジェクトを逆シリアライズしません。

ワーカーCLIは標準入力から1行1件のJSONジョブを読みます。キューの自動監視や自動再試行は行いません。
プロセスプールは `proc_open`、HTTPクライアントはHTTPストリームラッパーが必要です。
実行保証、状態リセット、タイムアウト、配備方法は [docs/runtime.md](docs/runtime.md) を参照してください。

## 応答速度の計測

```sh
php benchmarks/run.php
php benchmarks/run.php --iterations=10000 --warmup=1000 --format=json
php benchmarks/compiled.php --iterations=10000 --warmup=1000
# Composerの場合
composer bench -- --iterations=10000 --warmup=1000
```

Dockerでも同じ計測ができます（PowerShell、リポジトリルートで実行）。

```powershell
docker run --rm --mount "type=bind,source=$PWD,target=/app,readonly" --workdir /app php:8.2-cli php benchmarks/run.php
```

単一Operationと4つのOperationからなるダイヤモンド型グラフについて、直接呼び出し、計画の実行、
Application経由の実行、コンパイル、アプリ構築からの実行を比較します。
平均・中央値・p95・p99・最大レイテンシをマイクロ秒で表示し、JSONでは最小値・
計測時間・実行環境も保存できます。コアの実行経路に計測処理は追加していません。

これは外部I/OのないCLIでのIntent実行の計測です。HTTP応答時間や同時接続時の性能は
含みません。各計測範囲、結果の読み方、自分のIntentの計測方法は
[benchmarks/README.md](benchmarks/README.md) を参照してください。
