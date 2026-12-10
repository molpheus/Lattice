# HTTP・CLI・DBアダプター

Phase 4では同じApplication・IntentをHTTPとCLIから起動します。入力は境界でFactへ変換し、
Constraint・Operation・Effectは共通の計画で実行します。`loadCompiled()` した計画も維持します。

## HTTP

`Router` は `get`（HEADも登録）、`post`、`put`、`patch`、`delete`、`options`、`head` と
`map(['PUT', 'PATCH'], '/items/{id}')` を提供します。同じ経路でもメソッドを分けて登録できます。
登録順に照合し、同じ形でメソッドが重なる経路は拒否します。OPTIONSの応答は明示登録します。

```php
use Lattice\Http\Request;
use Lattice\Http\Router;
use Lattice\Exception\InputException;

$http = new Router($app); // item.createの入力はCreateInput、結果はCreated
$http->post('/items')->intent('item.create')->status(201)
    ->input(CreateInput::class, static function (Request $request): CreateInput {
        $body = $request->json();
        if (!isset($body['name']) || !is_string($body['name']) || trim($body['name']) === '') {
            throw new InputException('A name is required.');
        }
        return new CreateInput($body['name']);
    });
$http->compile(); // 起動時にバインドとIntent入力の一致を検証
$http->handleGlobals()->send();
```

`bind('id', Id::class, fn (string $id) => new Id(...))` は経路変数を一つずつ変換します。
`input(Fact::class, fn (Request $request, array $parameters) => ...)` は経路変数・クエリ・ヘッダー・本文を
まとめてFactへ変換します。各Fact型はIntentの入力と過不足なく一致する必要があります。
PHPの型変換へ任せず、値の範囲と形式を検証し、不正値には `InputException` を投げてください。

| RequestのAPI | 内容 |
| --- | --- |
| `query()` / `query('value', $default)` | クエリ全体／指定値。PHPの`parse_str`と同じ配列・キー変換規則 |
| `header('Content-Type', $default)` | 大文字・小文字を区別しないヘッダー取得 |
| `json()` | `application/json` または `application/*+json` のオブジェクトを連想配列へ変換 |
| `form()` | `application/x-www-form-urlencoded` を配列へ変換 |
| `body` / `method` / `path` | 本文文字列、正規化したメソッド、経路 |

JSON配列・スカラー・不正なJSONは400、非対応Content-Typeは415です。
クエリ・フォームでPHPの入力数／深さの制限を超える場合は400にし、切り詰めた値を実行しません。
`parse_str` は重複キーを上書きし、ドット等を変換します。厳密なキー保存が必要なら独自に解析してください。
multipartのファイルアップロードは未対応です。

`handleGlobals($maxBodyBytes)` は既定1 MiBまで本文を読み、上限を超えると413を返します。
`new Request('POST', '/items', ['Content-Type' => 'application/json'], '{"name":"Alice"}')`
でテスト用リクエストも作れます。`handle(Request)` は構築済みRequestを受け取ります。
グローバル入力の構築時エラーもHTTP応答へ変換するには `handleGlobals()` を使います。

既定出力はJSONです。`status(201)` でステータスを変更し、
`output(fn (Created $result): Response => ...)` でHTML等へ変更できます。
独自Responseは自身のステータスを優先します。204・205・304・1xxの本文は空にし、HEADでも本文を送信しません。
レスポンスヘッダー名は大文字・小文字を区別せず、同じ名前が重なると最後の指定を使います。
HEADへの変換は繰り返してもContent-Lengthを保持し、Transfer-Encodingと同時にContent-Lengthを追加しません。

| 状態 | 既定HTTPコード |
| --- | --- |
| 経路なし／メソッド違い | 404／405（該当経路のAllow付き） |
| 不正なリクエスト／本文超過／非対応メディア | 400／413／415 |
| Intent入力や値の検証失敗 | 422（詳細は公開しない） |
| Constraint拒否 | 403（理由は公開しない） |
| その他の失敗 | 500（例外詳細は公開しない） |

`onError(fn (Throwable $error, ?Request $request): ?Response => ...)` で記録や独自応答を実装できます。
Request構築に失敗した場合は第二引数がnullです。nullを返すと既定処理へ進み、
エラーハンドラー自身が失敗した場合は500へ戻します。
`HttpException($status, $publicMessage, $headers)` は公開可能なHTTPエラーだけに使います。
認証方式・セッション・CORS・CSRF・レート制限は利用側で用意します。

## 業務CLI

```php
use Lattice\Console\Adapter;
use Lattice\Console\Arguments;

$cli = new Adapter($app);
$cli->command('item:create {name}')->intent('item.create')
    ->option('prefix') // --prefix=value または --prefix value
    ->option('uppercase', takesValue: false)
    ->input(CreateInput::class, static function (Arguments $args): CreateInput {
        $name = $args->option('prefix', '') . $args->argument('name');
        return new CreateInput($args->option('uppercase', false) ? strtoupper($name) : $name);
    });
return $cli; // console.php
```

```sh
php bin/lattice run --bootstrap=console.php item:create Alice --prefix=Team-
php bin/lattice run --bootstrap=console.php item:create --help
php bin/lattice run --bootstrap=console.php -- item:create -- --leading-dashes
```

`run` の既定bootstrapは現在のディレクトリの `console.php` です。
bootstrapはローカルPHPファイルでAdapterを返します。実際の例は `examples/console.php` です。
`command('name {required}')` の位置引数はすべて必須で、未宣言・重複オプションや余分な引数は拒否します。
`--` 以降を位置引数として扱います。短縮オプション・省略可能引数は未対応です。
単独の引数変換には `bind('name', Fact::class, $mapper)` も使えます。

既定の標準出力はJSONと末尾改行です。`output(fn (Created $result): string => ...)` で変更できます。
`handle($argv)` は `Result`（stdout・stderr・exitCode）を返し、`run($argv)` は出力して終了コードを返します。
`exit($cli->run(array_slice($argv, 1)));` で直接起動する構成にもできます。

| 結果 | 終了コード |
| --- | --- |
| 成功・ヘルプ | 0 |
| 実行失敗 | 1（詳細は隠す） |
| 引数・オプション・Intent入力の不備 | 2（InputExceptionのメッセージを表示） |
| Constraint拒否 | 3（理由は隠す） |

`onError(fn (Throwable $error): ?Result => ...)` で独自コード・出力へ変更できます。
nullは既定処理へ進み、エラーハンドラーの失敗はコード1です。秘密情報をInputExceptionへ含めないでください。

## DB

PDO拡張と利用DBのPDOドライバーが必要です。接続はConnectionごとに初回利用時に開き、再利用します。
コンストラクターとApplicationのコンパイルは接続しません。

```php
use Lattice\Database\Connection;

$db = new Connection('sqlite:/var/lib/my-app/data.sqlite');
$app->resource(Connection::class, $db);
$app->transaction($db);
$app->effect(SaveItem::class, static function (SaveItem $effect) use ($db): void {
    $db->execute('INSERT INTO items (name) VALUES (?)', [$effect->name]);
});
$item = $db->query('SELECT name FROM items WHERE name = :name', ['name' => 'Alice'])->fetch();
```

`query()` は実行済みPDOStatement、`execute()` は影響行数、`pdo()` は同じPDOを返します。
利用者指定のPDOオプションにも対応し、FETCH_ASSOCを既定にします。
失敗時のロールバックのためERRMODE_EXCEPTIONは固定します。
接続・SQL失敗は一般化したメッセージのDatabaseExceptionに包み、元のPDOExceptionを保持します。
DSN・ユーザー名・パスワードを生成計画へ保存しません。

読み取りはOperationのリソース、書き込みはEffectハンドラーへ分けます。
TransactionManagerに登録した同じConnectionをすべてのハンドラーで使ってください。
Effectの途中で失敗すると同じDB接続上の書き込みをロールバックします。
利用者が開始済みのPDOトランザクションを引き取らず、入れ子の開始は拒否します。
外部メール送信を巻き戻す機能はなく、配信要求を同じDBのOutboxへ保存します。
Operation内の任意の書き込みを自動追跡するものではありません。
ORM・マイグレーション・自動再接続・自動再試行・接続プールは提供しません。

## 実行例と検証

```sh
php bin/lattice run --bootstrap=examples/console.php number:double 21
php -S 127.0.0.1:8080 examples/http.php
# 別ターミナル
curl -H "Content-Type: application/json" -d '{"value":21}' http://127.0.0.1:8080/double
php tests/phase4.php
```

生成計画を使う場合は、まず `php bin/lattice build --bootstrap=examples/bootstrap.php --output=generated/adapters.php`
を実行し、環境変数 `LATTICE_PLAN_CACHE` に生成ファイルの絶対パスを設定します。
`examples/http.php` と `examples/console.php` が同じ計画を厳密に読み込みます。
`tests/phase4.php` はHTTP・CLI変換、プロセス終了コード、遅延接続、SQLiteでの制約と
Effectの確定・ロールバックを通常計画／生成PHPの両方で検証します。
PDOまたはSQLiteがない環境ではDBテストをスキップします。DB込みで確認する場合はpdo_sqliteを有効にしてください。
