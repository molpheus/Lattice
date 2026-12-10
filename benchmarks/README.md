# Latticeのレイテンシ計測

## 実行方法

リポジトリのルートで実行します。PHP 8.2以上で、外部ライブラリは不要です。

```sh
php benchmarks/run.php
php benchmarks/run.php --iterations=50000 --warmup=5000
php benchmarks/run.php --iterations=50000 --warmup=5000 --format=json > result.json
composer bench -- --iterations=50000 --warmup=5000
```

## Phase 2の生成PHPと比較する

```sh
php benchmarks/compiled.php --iterations=10000 --warmup=1000
php benchmarks/compiled.php --iterations=10000 --warmup=1000 --format=json
composer bench:compiled -- --iterations=10000 --warmup=1000
```

同じsingle・diamondの処理を、通常の計画と生成PHPで比較します。
`*.run` はコンパイル・ロード済みのApplicationの実行だけを計測します。
`*.bootstrap` はクラスがロード済みの状態からApplicationを新しく構築し、通常の計画構築または
生成計画の厳密な読み込みを行って結果を生成するまでを含めます。
後者では登録時のリフレクション、フィンガープリント・チェックサム検証、ファイルI/Oも含みます。
PHPプロセス自体の起動、HTTP、実アプリの外部I/Oは含みません。

事前に一時ファイルへビルドし、読み込み時の再生成は行いません。終了時に一時ファイルを削除します。
`compiled-contracts.bootstrap` はソース内容の照合を省き、型・依存契約と生成ファイルの整合性を確認します。
10ケースを出力し、JSONの `includes_bootstrap` で計測範囲を区別できます。
小さなグラフでは、読み込み時の確認により `compiled.bootstrap` が通常構築より遅くなる場合があります。
温まった実行だけの値をリクエスト全体の改善率として扱わず、実際の利用形態で評価してください。

`--iterations` は各ケースの計測回数（1〜1,000,000、既定10,000）、
`--warmup` は各ケースの事前実行回数（0〜1,000,000、既定1,000）です。
`--format=text|json` で形式を指定します。`--help` でオプションを表示します。
不正な引数は終了コード2、計測中のエラーは非ゼロで終了します。

Docker DesktopのLinuxエンジンでも実行できます。以下はPowerShell用です。

```powershell
docker run --rm --mount "type=bind,source=$PWD,target=/app,readonly" --workdir /app php:8.2-cli php benchmarks/run.php --iterations=50000 --warmup=5000

New-Item -ItemType Directory -Force benchmark-results | Out-Null
docker run --rm --mount "type=bind,source=$PWD,target=/app,readonly" --workdir /app php:8.2-cli php benchmarks/run.php --format=json > benchmark-results/docker-php82.json
```

`benchmark-results/` はGitの対象外です。比較したい結果は実行条件とともに保管してください。
Dockerの起動・イメージ取得・コンテナ起動時間は計測に含まれません。

## 計測範囲

同じOperationを使う2種類のワークロードがあります。どちらもインメモリのリソースを使い、
DBやネットワークを含みません。Factは通常のreadonlyオブジェクトです。

- `single`：入力とリソースから結果を生成する1 Operation。
- `diamond`：共有Factを生成し、左右に分岐してから結果を統合する4 Operations。

どちらのアプリにも4つのOperationを登録します。実行するのは出力から到達するものだけです。
ケースごとに事前実行して結果の正しさを検証し、その検証自体は計測区間の外で行います。

| ケース末尾 | 計測に含めるもの |
| --- | --- |
| `direct` | 同じOperationとリソースを通常のPHPで直接呼び出す。Contextや計画を使わない比較基準 |
| `plan.execute` | コンパイル済み計画の実行、入力検証、Context生成、依存Factの取得、結果の生成 |
| `app.run` | `plan.execute` に加え、ApplicationのIntent検索と計画のキャッシュ参照 |
| `compile` | 定義済みアプリの依存解析とメモリ内計画の再構築。登録やOperation実行は含めない |
| `bootstrap.run` | Application生成、明示登録、登録時リフレクション、Intent定義、初回コンパイル、実行 |

全ケースを一つのPHPプロセス内で順に実行します。`bootstrap.run` もクラスのロードは済んでおり、
PHPプロセスの起動やautoloadを含む完全なコールドスタートではありません。
入力オブジェクトは区間外で一度生成し、すべての実行ケースで再利用します。
リソースとOperationの生成も `bootstrap.run` 以外では区間外です。

## 指標の定義

単調時計の `hrtime(true)` で各呼び出しを計り、ナノ秒からマイクロ秒（us）へ変換します。
1 ms = 1,000 usです。通常の実行経路にプロファイラーやコールバックは追加しません。
計測用コールバック呼び出しと時計読み取りのオーバーヘッドは含まれ、補正・差し引きは行いません。
特に小さい値では、単独の数値より同じ条件での反復比較を重視してください。

| JSONのフィールド | 意味 |
| --- | --- |
| `min_us` / `max_us` | 計測した1呼び出しの最小／最大時間 |
| `mean_us` | 各呼び出し時間の算術平均 |
| `p50_us` | 中央付近の応答時間 |
| `p95_us` / `p99_us` | 95%／99%の呼び出しが収まった時間 |
| `iterations` | ウォームアップを除く計測回数 |
| `wall_ms` | 計測ループ全体の経過時間。時計読み取りとサンプル記録も含む |
| `serial_iterations_per_second` | 計測回数 ÷ 計測ループの経過秒数。逐次CLI実行の値 |

分位数は昇順データの `ceil(n × p)` 番目を使うnearest-rank方式です。
`serial_iterations_per_second` はHTTPのrequests/secや並行処理のスループットを意味しません。
`process_peak_memory_bytes` はプロセス全体のピーク値で、ケース別のメモリ使用量ではありません。

ウォームアップ後、各ケースの計測開始前に循環参照を回収します。
計測中はGCの設定を変更しません。GC、OSスケジューリング、Docker VM、CPU負荷による遅延も
実測値に含まれます。外れ値を削除したり、性能を良く見せるために最大値を除外したりしません。

JSONにはPHPバージョン、OS、CPU、アーキテクチャ、OPcache／JIT、Xdebug、GCの状態、
計測回数、ウォームアップ回数、UTCの計測日時を含みます。`schema_version` は現在1です。
タイムゾーンに依存せず結果を比較できるよう、保存日時はUTCを使います。

## 比較するときの条件

同じPHPバージョン、コンテナイメージ、OPcache/JIT設定、ホスト、CPU負荷で複数回実行します。
Xdebugを無効にし、計測中に別の重い処理を動かさない条件を基本とします。
`app.run` と `direct` の差から、同じ処理に対するランタイムの追加コストを観察できますが、
別々の区間での計測なので差分は概算です。小さな差を一度の計測だけで評価しないでください。

集計ロジックは `php tests/benchmarks.php`、短い実行は
`php benchmarks/run.php --iterations=100 --warmup=10` で確認できます。
速度の固定閾値で合否を判定しません。
HTTP応答時間を測る場合は、対象のアプリをHTTPサーバーで起動し、実際の入力・データ・
同時接続数で別途測定してください。このコア計測にはHTTP往復は含まれません。

## 自分のIntentを計測する

`Support.php` の `Runner` は任意のコールバックを計れます。アプリの構築・コンパイルと入力生成を
区間外で済ませると、Intentの実行時間を計測できます。ウォームアップでも処理は実行されるため、
外部書き込みのあるIntentにはテスト用リソースと専用データを使ってください。

```php
require 'autoload.php';
require 'benchmarks/Support.php';

// $app と $input は利用側で構築する。
$app->compile();
$runner = new \Lattice\Benchmarks\Runner(
    new \Lattice\Benchmarks\Options(iterations: 10000, warmup: 1000),
);
$summary = $runner->measure(fn () => $app->run('user.profile', $input));
echo json_encode($summary, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
```

この場合はアプリ固有のDBや外部API呼び出しもコールバックの区間に含まれます。

## 実行基盤の計測

```sh
php benchmarks/runtime.php --iterations=20 --warmup=2
php benchmarks/runtime.php --iterations=20 --warmup=2 --format=json
composer bench:runtime -- --iterations=20 --warmup=2
```

4つのIntentを1サンプルとして、逐次実行、Intent内の協調I/O、2常駐プロセスへの委譲を比較します。
各Intentは独立した10 msの待機を2つ持ち、結果とジョブ状態のリセットも検証します。
プロセスプールの計測にはJSON変換・ソケット往復・リセットを含み、初回起動を別の値に記録します。
CPU処理や実際の外部API・DB・HTTPの性能を示す計測ではありません。

DockerのPHP 8.2.36、20回・ウォームアップ2回で確認した一例です。単位は4 Intent分のミリ秒です。

| 実行方法 | 平均 | p95 |
| --- | ---: | ---: |
| 逐次 | 80.82 | 80.96 |
| Intent内の協調I/O | 40.58 | 40.68 |
| 2常駐プロセス＋Intent内の協調I/O | 20.81 | 20.98 |

この実行のプロセス起動を含む初回バッチは166.05 msでした。
短い処理を1回だけ実行する場合は起動と通信の費用が大きく、常駐時と分けて評価してください。
環境や負荷で変わるため固定閾値でテストの合否を判断しません。
