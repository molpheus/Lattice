# 実行基盤：協調I/O・常駐ワーカー・HTTP委譲

Phase 6では同じIntentに対して、同期実行、協調I/O、別プロセス、別ノードへの委譲を選べます。
実行モデル、Constraint、Fact、Effectは共通です。通常の `run()` の実行経路に非同期の処理を追加しません。

## 協調I/O

```php
use Lattice\Runtime\Io;

// Operation内のリソース実装で使用。$streamはこの処理が所有するTCP等のストリーム。
Io::write($stream, $requestBytes, timeout: 5);
$bytes = Io::read($stream, 8192, timeout: 5);

$result = $app->runConcurrent('dashboard', $input);
// 個別に同時実行数を制限する場合
$result = $app->plan('dashboard')->executeConcurrent([$input], concurrency: 8);
```

`Io::read()` は指定バイト数以下の読み取りで、EOFは空文字列です。必要な長さやフレームの組み立ては利用側で行います。
`Io::write()` は全文を書き込みます。各呼び出しは正のタイムアウト秒数を受け付けます。
待機の計測にはmonotonic clockを使います。`Io::sleep()` は協調的なタイマーです。
これらは同期の `run()` 内でも動き、その場合は呼び出した処理で待機します。

Executorは既存の計画をConstraintで区切り、同じ区間内で入力が揃ったOperationを波ごとに並行実行します。
既定の同時実行数は64です。共有Factは一度だけ生成します。
先行する区間が完了してから次のConstraintを判定するため、制約を越えて未承認の処理を開始しません。
全Constraint・Operationの成功後にEffectを既存の計画順で実行します。完了が早いOperationのEffectを先に実行しません。
Effectのプリフライト、トランザクション、ロールバックは同期実行と同じものを使います。

途中の失敗は待機中のFiberへキャンセル例外を渡し、finallyでの解放を試みます。
実行済みの外部I/Oを取り消すものではありません。書き込みはEffectに分離してください。
処理自体が例外を握りつぶしたり無限ループしたりする場合に強制停止する仕組みではありません。

FiberはCPU処理を並列化しません。通常のPDO、ブロッキングHTTP、`sleep()` はイベントループ全体を止めます。
非同期対応リソースは `Io` を使い、同じ接続を複数Operationから同時に読み書きしない構成にしてください。
ストリームの接続・DNS解決をこれらのヘルパーが非同期化するわけではありません。
`Loop::run($closure)` / `Loop::all($closures, $concurrency)` はグラフ外の協調I/Oにも使えます。
ループの入れ子や任意の `Fiber::suspend()` は未対応です。

コンパイル済みApplicationも受け付け、有効な生成計画を保持します。
協調実行は依存グラフを使う別のExecutorで、生成された同期PHPクロージャーは呼びません。
シミュレーションは従来どおり制約を適用しEffectを実行しない同期方式です。

## FactのJSON変換

```php
use Lattice\Runtime\Codec;

$codec = new Codec();
$codec->register('user-id', UserId::class,
    static fn (UserId $id): array => ['value' => $id->value],
    static function (array $data): UserId {
        if (!is_int($data['value'] ?? null) || $data['value'] < 1) {
            throw new InvalidArgumentException('Invalid id.');
        }
        return new UserId($data['value']);
    },
);
// 戻り値のFactにも別のCodecを登録する。
```

呼び出し元とワーカーの両方へ同じ別名・型・変換を登録します。具象クラスを完全一致で照合します。
ワイヤ上は `{"type":"user-id","value":{"value":1}}` です。
未登録の別名、想定外のデコード結果、オブジェクト・リソース・非有限数を含む値を拒否します。
入力の形式・範囲はデコーダーが検証します。バリデーション失敗にはInvalidArgumentExceptionを投げます。
受信データから任意のクラスを生成せず、PHPの `unserialize()` は使いません。
リソース、PDO、クロージャー、Operation自体は送信せず、ワーカーのbootstrapで生成します。

## 常駐ワーカーと状態の解放

`worker.php` はApplicationとCodecを用意してWorkerを返します。

```php
return new \Lattice\Runtime\Worker($app, $codec, concurrent: true);
```

```sh
php bin/lattice worker --bootstrap=examples/worker.php --max-jobs=100
```

このコマンドは標準入力から1行1件のJSONを読み、標準出力へ1行1件の応答を書きます。
入力を待つコマンドなので、終了するにはEOFを送ります。`--max-jobs=0` は件数制限なしです。
プロセスプールのソケットは、次のジョブが届くまでの待機時間を読み取りタイムアウトに含めません。
CLIオプションは `--key=value` 形式です。Workerは起動時に計画を検証し、ジョブ間で再利用します。

```json
{"version":1,"id":"job-1","intent":"calculate","inputs":[{"type":"task","value":{"value":21,"delayMs":0}}]}
```

プロトコルはversion 1で、1メッセージの上限は1 MiBです。標準入出力形式は末尾改行が必須です。
戻り値は同じidと `ok:true,result:{type,value}`、失敗は `ok:false,error:{code}` を持ちます。
エラーコードはinvalid_request、invalid_input、forbidden、execution_failed、reset_failedです。
未定義Intent・Intent入力の不備はinvalid_input、Operationの戻り値契約など内部の定義エラーはexecution_failedです。
例外の本文、資格情報、Constraintの拒否理由は応答に含めません。
不正なJSONはエラー応答後に次のジョブへ進み、巨大／途中で切れたフレームはコード2で停止します。
EOF・件数到達は終了0、リセット失敗等は1です。

毎回新しいContextで実行し、成功・入力不備・実行失敗のいずれでも `Application::reset()` を呼びます。
登録リソース、Operation、Constraint、TransactionManagerのうち `Runtime\Resettable` を実装した
インスタンスの `reset()` を同一オブジェクトにつき一度呼びます。一つ失敗しても残りのフックを試みます。
フックが失敗したワーカーはreset_failedを返して停止し、以後そのApplicationを再利用しません。
共有する他のオブジェクトはステートレスにし、独自の状態にはResettableを実装してください。
クロージャーのキャプチャ、static、グローバル変数を自動で消すものではありません。

`Database\Connection::reset()` は残ったトランザクションをロールバックし、接続を解放して次回利用時に開き直します。
メモリSQLite等の接続に属するデータも失われます。生PDOを直接共有する場合は独自のリセット管理が必要です。
ジョブ中に `echo` した出力は抑制しますが、標準出力への直接のfwriteや出力バッファー操作は避けてください。
診断の記録は標準エラー出力や専用ロガーへ送ります。

## 別プロセスでの並列実行

```php
use Lattice\Runtime\Job;
use Lattice\Runtime\ProcessExecutor;

$pool = new ProcessExecutor(__DIR__ . '/worker.php', $codec, workers: 2, timeout: 30, startupTimeout: 10);
try {
    $results = $pool->runMany([
        new Job('user.profile', [new UserId(1)]),
        new Job('user.profile', [new UserId(2)]),
    ]);
} finally { $pool->close(); }
```

`run($intent, ...$inputs)` は1件、`runMany(list<Job>)` は入力順の結果を返します。
同じバッチ内のidは一意である必要があります。プロセス数は1〜64です。
Intent全体を子プロセスへ渡し、グラフの個々のOperationを別々のプロセスへ分割しません。
これはCPU処理の並列実行にも使えます。

子プロセスは同じPHPバイナリでローカルのWorker bootstrapを読み、親からリソースを継承しません。
非公開のループバックTCPと一時トークンで通信し、Windowsでも匿名パイプの非同期機能に依存しません。
PHPの `proc_open` とTCPソケットが必要です。子は環境変数と通常のPHP設定を継承しますが、親の `php -d` 引数は引き継ぎません。
拡張やOPcache等は子にも適用するINI・環境変数で設定してください。

ワーカーは後続バッチでも再利用します。空き待ちのキューを永続保存する仕組みはありません。
同じProcessExecutorを複数のFiberから同時に呼ぶこと、イベントループ内での入れ子実行は未対応です。
1バッチのいずれかが失敗するとプールを閉じます。次の明示的な呼び出しでは新しいプロセスを生成します。
タイムアウトでは子プロセスを終了し、自動再試行しません。
`close()` は作業を待たずに子を終了するため、実行完了後に呼んでください。

## 別ノードへのHTTP委譲

```php
$remote = new \Lattice\Runtime\RemoteExecutor('https://worker.example/intent', $token, $codec, timeout: 30);
$result = $remote->run('user.profile', new UserId(1));
// 同じ相関idで1件を明示送信する場合
$result = $remote->dispatch(new \Lattice\Runtime\Job('user.profile', [new UserId(1)], id: 'job-123'));
```

受信側で `Worker::http($request, $token)` を呼びます。例は `examples/worker-http.php` です。
POST・JSONのみを受け付け、32バイト以上の設定済みBearerトークンを定数時間比較します。
認証失敗は401、メソッド違いは405、メディア違いは415です。
ジョブの成功・失敗はHTTP 200内のRPC応答で区別します。
HTTPクライアントには `allow_url_fopen` とHTTP(S)ストリームが必要です。
リダイレクトを追わず、HTTPSでは証明書とホスト名を検証します。
このクライアントは同期HTTPで、協調I/O用の非同期HTTPクライアントではありません。
timeoutはHTTPストリームの通信タイムアウトで、別ノードの処理を強制停止する期限ではありません。

ローカル確認では環境変数 `LATTICE_WORKER_TOKEN` に十分な長さのランダム値を設定し、
`php -S 127.0.0.1:8080 examples/worker-http.php` を起動します。
実際の別ノードへの配備ではHTTPSと到達範囲の制限を用意し、同じCodecとアプリを配布します。
PHP組み込みサーバーの例は動作確認用です。ノードの選択、負荷分散、認証トークンの管理は配備側で行います。

`LATTICE_RUNTIME_CACHE` に生成計画の絶対パスを設定すると、付属Worker例はその計画を厳密に読み込みます。
生成には `php bin/lattice build --bootstrap=examples/runtime-bootstrap.php --output=generated/runtime.php` を使います。

## 実行保証と検証

Jobのidは相関用で、重複排除・実行履歴・exactly-onceの保証ではありません。
通信断・応答の変換失敗・タイムアウト・リセット失敗の前にEffectが確定している可能性があります。
他のバッチ内ジョブも既に成功している場合があります。同じidを再送しても自動で抑止しません。
書き込みの再送が必要なら、アプリ側で永続的な冪等性キーを実装してください。
キュー、Outbox配信、ノード自動探索、チェックポイント、分散トランザクション、監査・Replayは含みません。

```sh
php examples/runtime.php
php tests/runtime.php
php benchmarks/runtime.php --iterations=20 --warmup=2 --format=json
```

WindowsとDockerのLinux/PHP 8.2で、ソケット待機、Fiberのキャンセル、制約、Effect順序、SQLiteロールバック、
常駐子プロセス、タイムアウト、実HTTP通信を検証しています。
生成計画を読む受信ワーカーとクライアントを別々のDockerコンテナに置いた委譲も確認しています。
計測の範囲と数値例は [../benchmarks/README.md](../benchmarks/README.md) を参照してください。
