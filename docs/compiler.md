# Phase 2：PHPコード生成と実行計画キャッシュ

## 基本的な使い方

`bootstrap.php` はOperation・リソース・Intentを明示登録し、Applicationを返すファイルです。
既存アプリのディレクトリ配置を変更する必要はありません。
例えば、テンプレート生成コマンドで作成した機能は次のように登録できます。

```php
<?php

require __DIR__ . '/vendor/autoload.php';

$app = new \Lattice\Application();
(require __DIR__ . '/application/Features/User/Profile/register.php')($app);
return $app;
```

プロジェクトのルートから実行します。

```sh
php vendor/bin/lattice build
php vendor/bin/lattice build --bootstrap=bootstrap.php --output=generated/plans.php
```

このリポジトリ内では `php bin/lattice` を使います。付属の例は次の2コマンドで実行できます。

```sh
php bin/lattice build --bootstrap=examples/bootstrap.php --output=generated/plans.php
php examples/compiled.php
```

ビルドはOperationのメソッドを呼ばず、全Intentの依存を検証します。
ただしbootstrap自体のPHPコードと登録時のコンストラクターは実行されます。
bootstrapにはアプリの宣言を置き、リクエスト処理やレスポンス送信は入口側に置いてください。
出力ファイルの親ディレクトリは必要に応じて作成します。
相対パスの基準は、bootstrapの場所ではなくコマンドを実行したディレクトリです。

## APIと実行モード

| API | 挙動 |
| --- | --- |
| `$app->compile()` | 全Intentを解析し、メモリ上の通常計画を構築する。ファイルは不要 |
| `$app->build($file)` | 全Intentを解析し、PHPコードを保存して生成済み計画を有効にする |
| `$app->loadCompiled($file)` | 定義・ソース・整合性を照合し、解析済みの計画を復元する。不一致は例外 |
| `$app->loadCompiled($file, verifySources: false)` | 型・依存契約と生成ファイルの整合性を照合し、ソース内容の照合を省略する |
| `$app->compile($file)` | キャッシュを読み込み、欠落・変更・破損時にビルドし直す。ソースも照合する |
| `$app->plans()` | 全Intentの計画をIntent名をキーにした配列で取得する |
| `$app->plan($name)->isCompiled()` | 生成PHPを使う計画か確認する |

本番の入口では、宣言したApplicationに計画を読み込んでから実行します。

```php
$app = require __DIR__ . '/bootstrap.php';
$app->loadCompiled(__DIR__ . '/generated/plans.php');
$result = $app->run('user.profile', $input);
```

`loadCompiled()` は失敗時に自動ビルドしません。デプロイ漏れや定義の不一致を
`Lattice\Exception\CacheException` として呼び出し元に通知します。
開発中に自動再生成したい場合は `compile($file)` を使用します。
既定の `compile()` と `run()` の使い方は維持しています。

### ソース照合を省く読み込み

ファイルを変更しないリリース単位の配布環境では、明示的に次のように指定できます。

```php
$app->loadCompiled(__DIR__ . '/generated/plans.php', verifySources: false);
```

この場合も、登録されたOperationのメソッド・引数・戻り値、Intentの入力・結果、リソースの
型と実装クラス、PHPのmajor/minor、キャッシュ形式、生成ファイルのチェックサムは検証します。
実行時の入力検証も維持します。Operationやリソースの実体はそのApplicationから受け取ります。

Operationの本体だけが変わり型・依存契約が同じ場合や、フレームワークのソースファイルだけが
変わった場合の検出は省きます。アプリとフレームワークの更新時には計画も再ビルドして配布してください。
既定の `verifySources: true` は、これらのソース変更も検出します。
生成形式や実行契約の互換性を変更するフレームワーク開発では `PlanCache::VERSION` を更新します。

## 生成するPHP

計画はグラフを逆引きし、必要なOperationを依存順に固定します。
生成PHPでは、各Operationの引数はすでに確定しています。

```php
$context = \Lattice\Context::fromInputs($declaredInputs, $inputs);
$fact0 = $operations['Example\\FetchUser::execute']->execute(
    $context->get('Example\\UserId'),
    $resources['Example\\UserStorage'],
);
return $fact0;
```

実際のファイルはバージョン、フィンガープリント、チェックサム、Intentごとの型情報と
このような実行クロージャーを返します。名前付き関数やクラスを再定義しないため、
一つのPHPプロセスでも同じファイルを再読み込みできます。`eval()` や `unserialize()` は使いません。

依存しているFactはローカル変数で再利用し、同じContext内で一度だけ生成します。
入力はContext生成時にすべて検証し、毎回新しいContextで実行します。
Operationの例外は伝播し、以降の処理は呼びません。
Operationのインスタンス、リソースの状態、認証情報、入力値、接続、パスワード等は保存しません。

`steps`・入力型・結果型などの計画メタデータは、生成PHPでも参照できます。
Phase 3以降のstepsにはOperationDefinitionとConstraintDefinitionの両方が入ります。
ConstraintはDecisionをFactとして供給せず、生成PHP内で `assertAllowed()` を必ず実行します。
Outcomeの結果型と各Operation・Constraintの必須制約も契約フィンガープリントに含めます。
引数付きコンストラクターで作成したOperationや、利用側で構築したリソースも使用できます。
ビルド時のインスタンスを復元する処理はありません。

Phase 3のキャッシュ形式はバージョン2です。Phase 2の生成物は再ビルドしてください。
`verifySources: false` でも、古い形式や制約契約の不一致は拒否します。
読み込み時には制約の実行順序・必須境界もメタデータで検証します。
EffectハンドラーとTransactionManagerは現在のApplicationから受け取り、生成ファイルへ保存しません。
生成PHPはOutcomeからFactと副作用の要求を取り出すところまでを担当し、Effectの実行または
シミュレーションでの収集は共通のExecutionPlanが制御します。

## 変更の検出

型・依存契約のフィンガープリントには全Intent、登録Operation、リソースの登録を含めます。
未到達のOperationの追加もフィンガープリントを変更します。
一方、同じクラスのインスタンスの状態や同じリソースの設定値は含めません。
同じ契約であれば、実行時に新しく構築したインスタンスを使えます。

ソース照合を有効にした場合は、対象クラスのPHPファイル、親クラス・trait・interface、
計画生成と実行に関係するフレームワークのソースをSHA-256で照合します。
時刻とファイルサイズだけの照合ではないため、タイムスタンプを維持した変更も検出します。
実ファイルから読めない動的なクラス定義（`eval()` 等）は、このビルドの対象外です。
匿名クラスの識別名は定義元パスにも依存するため、環境をまたぐ計画には名前付きクラスを使ってください。

生成PHP自体にもチェックサムを持ち、偶発的な編集や破損を検出します。
これは署名やPHPの実行制限ではありません。生成ファイルは信頼するアプリケーションコードとして
扱い、外部入力やアップロードから読み込むファイルを選ばないでください。

## 書き込みと失敗時の扱い

全Intentを検証してから一時ファイルを作成し、完成したファイルをrenameで公開します。
依存不足・循環・曖昧な生成元のエラーでは、既存の計画ファイルを置き換えません。
同じPHPコードを再度ビルドした場合はファイルを書き直しません。
キャッシュヒット時も更新時刻を変更しません。

出力先が既存のPHPや設定ファイルなら、Latticeの生成ファイルとして認識できない限り上書きを拒否します。
生成元bootstrap自身もCLIでは出力先に指定できません。
既存の生成ファイルを修復できるのは生成ヘッダーが残っている場合です。
ヘッダーが失われた場合は対象ファイルを確認して取り除き、再ビルドしてください。

読み込みとビルドは全Intent単位で有効化します。途中まで有効な計画だけをApplicationへ残しません。
Applicationの登録やIntentを変更すると、生成済み計画もメモリ上から無効化します。
その後の `run()` は通常の計画を構築します。永続計画を再び使う場合は
`compile($file)` または `build($file)` を明示的に呼んでください。
すでに取得したExecutionPlanは、従来と同様に取得時点のスナップショットです。

## HTTPとデプロイ

HTTPルートは通常どおり登録し、生成計画を読み込んだApplicationをRouterへ渡します。

```php
$app = require __DIR__ . '/bootstrap.php';
$app->loadCompiled(__DIR__ . '/generated/plans.php');

$http = new \Lattice\Http\Router($app);
(require __DIR__ . '/routes.php')($http);
$http->compile()->handle(\Lattice\Http\Request::fromGlobals())->send();
```

ルートのcompileは、既存の有効なApplication計画を保持します。
JSON・HTML用の出力コールバックはHTTP側で定義し、Operationの計画ファイルには保存しません。

デプロイ対象のソースとPHP環境でビルドし、そのソースと生成ファイルを同じリリースとして配布します。
生成物の既定ディレクトリ `generated/` はGit対象外です。
読み込みだけの本番では、書き込み権限は不要です。自動再生成を使う場所には書き込み権限が必要です。
ビルド時には現在のプロセスのOPcacheを無効化します。別のFPMプールや常駐ワーカーのOPcache、
ロード済みクラスには反映されないため、コード更新時はその環境のOPcache更新・ワーカー再起動を行ってください。

## 性能と検証

PHP生成はOperation間の型キー解決とステップのループを、固定したPHP呼び出しに置き換えます。
登録時のリフレクション、型・契約照合、生成ファイルの読み込み、整合性検証は残ります。
ソース照合を有効にすると追加のハッシュ計算とファイルI/Oがあります。
小さなグラフでのリクエストごとの読み込みでは、このコストが通常の計画構築を上回ることがあります。

`php benchmarks/compiled.php` で、温まった実行とApplication構築・読み込みを含む実行を
分けて比較できます。`compiled-contracts.bootstrap` ではソース照合を省いた場合も計測します。
詳細は [../benchmarks/README.md](../benchmarks/README.md) を参照してください。

`php tests/compiler.php` では、通常実行との一致、共有Fact、入力検証、HTTP接続、
別プロセスでの読み込み、変更・破損・形式不一致、キャッシュ再利用、既存ファイル保護、
ビルド失敗時の保存済み計画の保持を確認します。GitHub Actionsは使用しません。
