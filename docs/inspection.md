# Inspectorと静的グラフ解析

Phase 5の開発用ツールです。登録されたIntent・Operation・Constraint・リソースの型契約を読み、
実行順と依存関係を表示します。通常のIntent実行には検査処理を追加しません。
実行時と同じPlannerで各Intentを個別に検証します。

## コマンド

リポジトリのルートから実行できます。Composerで導入したアプリは `php vendor/bin/lattice` を使います。
`--bootstrap` の既定値は現在のディレクトリの `bootstrap.php` で、Applicationを返すPHPファイルを指定します。
オプションは `--key=value` と `--key value` の両方を受け付けます。

```sh
php bin/lattice inspect --bootstrap=examples/bootstrap.php
php bin/lattice inspect number.double --bootstrap=examples/bootstrap.php --format=json
php bin/lattice inspect number.double --bootstrap=examples/bootstrap.php --format=mermaid
php bin/lattice check --bootstrap=examples/bootstrap.php --format=json
```

| コマンド | 出力と役割 |
| --- | --- |
| `inspect [intent]` | 入力・出力・Operation・Constraintの順番。text／json／mermaid |
| `check` | 全Intentの依存を検証し、診断をまとめて返す。text／json |
| `snapshot` | 比較用のJSONスナップショット。既定は標準出力 |
| `impact` | 以前のスナップショット／変更ファイルから影響するIntentを表示。text／json |

終了コードは正常0、グラフの検証失敗やファイル書き込み失敗1、引数・比較JSONの不備2です。
警告だけなら0です。GitHub Actionsは追加していません。

## 検証する内容

- 依存Factの不足、循環、複数の生成元による曖昧性
- 入力とリソースの衝突、Intentの結果型の指定漏れ
- 必須Constraintの不足、ConstraintとFactをまたぐ循環
- 未使用の入力と、どのIntentからも到達しないOperation・Constraintの警告

あるIntentが不正でも他のIntentを検査します。不正なIntentがある場合、到達不能の警告は出しません。
静的な契約検証なのでConstraintの許可／拒否は判定せず、Operationの結果値も検証しません。
属性付きメソッドのシグネチャ不備等は登録時の検証で例外になるため、その場合はbootstrapの読み込み時点で停止します。

bootstrapは実際にPHPとして読み込みます。bootstrap内のI/Oや、明示登録時のコンストラクターは通常どおり動きます。
Inspector自身はOperation・Constraint・Effectハンドラー・トランザクションを呼びません。
遅延PDO接続のリソースも開きません。DB接続をbootstrapの外で事前に要求する設計は避けてください。

## 依存グラフの可視化

Mermaid出力を対応するエディターやMarkdownへ貼り付けて表示できます。
グラフ全体、またはIntent一つを指定できます。共有Factは一つのノードで表します。
入力・リソース・通常のFact・Operation・Constraint・Intentをラベルで区別します。
実線はFactの生成・消費と結果、破線の `requires` は制約の成立条件です。
Intentの必須制約は、出力が入力・リソースだけから得られる場合も表示します。
動的なEffectの具体的な発生件数やHTTPルートはグラフへ含めません。

ノードIDは自動生成し、名前に含まれる引用符・記号等をエスケープします。
登録順だけを変えても同じ定義なら同じレポートを返します。

## スナップショットと変更影響

```sh
php bin/lattice snapshot --bootstrap=examples/bootstrap.php --output=before.json
# ソースや登録定義を変更した後
php bin/lattice impact --bootstrap=examples/bootstrap.php --baseline=before.json --format=json
# スナップショットなしで、指定ファイルを使うIntentを検索
php bin/lattice impact --bootstrap=examples/bootstrap.php --changed=examples/bootstrap.php
php bin/lattice impact --bootstrap=examples/bootstrap.php --changed=src/Application.php --changed=unknown.php
```

`--output` は新規ファイルだけを作り、既存ファイル・ソース・シンボリックリンクを上書きしません。
保存先ディレクトリは先に用意してください。保存せずにJSONを受け取る場合は `--output` を省略します。
グラフが不正ならスナップショットを作成しません。

スナップショットのversionは1で、Intentごとの `contract`（SHA-256）と `sources`（パスからSHA-256への対応）を持ちます。
比較元は実行可能PHPではなくJSONです。バージョン・ハッシュ等を検証し、不正な比較データを拒否します。
Inspectorはリソースのプロパティ、DSN、パスワード、クロージャーのキャプチャ値をシリアライズしません。
スナップショットには型名・ソースのパス・ハッシュが含まれます。

| 理由 | 意味 |
| --- | --- |
| `intent.added` / `intent.removed` | Intentが追加／削除された |
| `contract.changed` | 入出力・制約・実行ステップ・使用リソース実装・ハンドラー等の契約が変わった |
| `source.changed:path` | 利用ソースの内容が変わった、または追跡対象ファイルが追加／削除された |
| `file.changed:path` | `--changed` で指定したパスを利用している |

`affected` はIntent名から理由の一覧への対応で、削除したIntentも含みます。
`unmatched` は追跡対象に一致しなかった指定パスです。一致しないことは影響がない保証にはなりません。
変更が検出された場合も終了コードは0です。解析失敗との区別に使えます。

追跡するソースは入力・出力Fact、実行されるOperation・Constraint、使用リソースの実装と、それぞれの
親クラス・トレイト・インターフェースです。クラスと同じファイルの変更は、そのクラスを使うIntentへ保守的に影響します。
コア実行エンジンのソースも追跡するため、その変更は全Intentへ影響します。
Outcomeを返すIntentは、全登録Effect型・ハンドラーの定義ファイルとスコープのクラス、
TransactionManagerのソースを候補として含めます。どのEffectを宣言するかは実行時に決まるためです。
CLIはbootstrapファイルを全Intentの定義ソースとして追加します。
常駐Workerの終了処理で呼ばれるResettableの登録も、`lifecycle` 契約とソースに含めます。
依存グラフから未使用のリソース・Operation・Constraintでも、リセット処理の変更は全Intentへ影響します。

パスは現在のディレクトリを基準にし、基準内のソースは相対パス、外部ソースは絶対パスで記録します。
`--changed` は絶対パス／相対パスを受け付け、区切りを `/` に統一します。
存在するファイルは実際の読み込み先へ解決し、シンボリックリンク経由の指定も同じソースとして照合します。
異なる作業コピーを比較するときは同じプロジェクトルートから実行してください。
外部ソースの配置先が異なる場合やファイル全体の改行が変わった場合も変更として検出します。

この解析は登録グラフに対するものです。任意のPHPコードの呼び出し先、動的include、テンプレート、
外部関数の本体、環境変数、リソースの内部状態、DBデータ、HTTP／CLI側だけの設定は自動追跡しません。
結果は必要なテストを絞る手掛かりに使い、未追跡の依存がある場合は別途確認してください。

## PHPから利用

```php
$app = require __DIR__ . '/bootstrap.php';
$inspector = $app->inspect(__DIR__, [__DIR__ . '/bootstrap.php', __DIR__ . '/config.php']);
$report = $inspector->report();
if ($inspector->hasErrors()) {
    // $report['diagnostics']を表示する
} else {
    $diagram = $inspector->mermaid('number.double');
    $snapshot = $inspector->snapshot();
    $impact = $inspector->impact($previousSnapshot, ['src/MyOperation.php']);
}
```

第一引数はパス表示の基準ディレクトリ、第二引数は追加で追跡する定義ファイルです。
定義ファイルには絶対パス、または現在のディレクトリからのパスを渡します。
パス表示の基準と現在のディレクトリが異なっていても、実際に読み込んだファイルを記録します。
取得時点のスナップショットなので、その後Applicationの定義を変更しても既存Inspectorは変化しません。
生成済み実行計画を保持し、検査のために通常プランへ戻すこともありません。
不正なグラフでも `report()` は有効なIntentと全診断を返しますが、`snapshot()`・`impact()`・`mermaid()` は拒否します。

`php tests/inspection.php` でグラフ検証、出力の決定性、ソース追跡、差分、CLIプロセスの終了コード、
ファイル保護、生成済み計画の保持を確認できます。WindowsとDockerのLinux/PHP 8.2で検証しています。
