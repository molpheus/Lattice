# Latticeの設計とMVPの境界

## 中心となる考え方

アプリケーションをクラスの呼び出し順ではなく、成立条件と結果の関係として定義する。
実行目的（Intent）、値（Fact）、変換（Operation）、成立条件（Constraint）、
外部変更要求（Effect）、情報の生存範囲（Context）、外部接続（Adapter）を区別する。
HTTPやCLIはIntentへの入口として扱い、アプリケーションの実行モデルから独立させる。

この実装では、最初の段階としてIntent・Fact・Operation・Contextと明示的なリソースを扱う。
小さな計算まで個別のノードにせず、Operationの内部では通常のPHPコードを記述する。

## 実装構造

| 構成要素 | 責務 |
| --- | --- |
| `Application` | 明示登録、Intent定義、コンパイルと実行の入口 |
| `Intent` | 入力型と結果型の定義、変更時の計画キャッシュ破棄 |
| `OperationDefinition` | 属性付きメソッドから型契約を取得・検証 |
| `Planner` | 出力からの逆引き、依存検証、トポロジカル順の作成 |
| `Compiler\PhpCompiler` | 依存解決済みの直接メソッド呼び出しをPHPコードへ変換 |
| `Compiler\PlanCache` / `Fingerprint` | 計画の永続化・復元、定義とソースの変更・破損の検出 |
| `ExecutionPlan` | 固定した計画を同期実行、リソースの注入 |
| `Context` | 実行ごとの入力検証とFactの保持 |
| `Http\Router` / `Route` | HTTPメソッド・経路とIntentの接続、リクエストからFactへの明示変換 |
| `Http\Request` / `Response` / `Json` | HTTP境界での入力、JSON応答、基本エラーの表現 |
| `Console\Command` / `Generator` | 機能・ページの名前からひな形を作る開発用CLI |
| `Console\Adapter` / `CommandRoute` / `Arguments` | CLI引数・オプションから同じIntentを起動、出力・終了コードの変換 |
| `Database\Connection` | 遅延PDO接続、プリペアドSQL、同じ接続でのEffectトランザクション |
| `ConstraintDefinition` / `Decision` | 制約の依存契約と実行時の許可・拒否 |
| `Outcome` / `Effects\EffectBuffer` | Factと副作用の要求を分けて実行単位で収集 |
| `Effects\EffectExecutor` / `TransactionManager` | 副作用の順序、実行とトランザクション境界 |
| `Testing\Simulation` | 制約を適用し、Effectを実行せず結果を検証 |
| `Inspection\Inspector` / `Sources` | 登録グラフの静的検証、Mermaid出力、契約・ソース変更の影響検出 |
| `Runtime\Loop` / `Io` / `ConcurrentExecutor` | Constraint境界内で依存が解決したOperationの協調I/Oを並行実行 |
| `Runtime\Worker` / `Resettable` | 常駐実行、ジョブごとのContextと共有状態の解放 |
| `Runtime\Codec` / `ProcessExecutor` / `RemoteExecutor` | 明示したFact変換、別プロセス・別ノードへのIntent委譲 |

HTTP境界は独立したアダプターとして実装する。
Intent、Operation、PlannerはHTTP型に依存しない。
HTTPの各メソッド、JSON・フォーム本文とHTML応答を扱い、認証・認可の条件はConstraintとして組み込める。
認証方式自体とセッションは別のアダプターの責務とする。
Routeの出力コールバックにより、Intentの結果を利用側でResponseへ変換できる。
ページのひな形は通常のPHPテンプレートを使い、表示値をHTMLエスケープする。
生成コマンドは明示登録用のファイルを作り、既存アプリへの自動登録やディレクトリ探索は行わない。

業務CLIも同じApplicationを使用し、引数をFactへ変換する。HTTP・CLIのアダプターのコンパイルでは
読み込み済みの生成PHP計画を維持する。DB接続は明示登録したConnection単位で初回SQL・PDO利用時に開く。
ConnectionをTransactionManagerとして指定するとEffect書き込みを同じ接続へまとめる。
接続設定を生成計画へ保存せず、コンパイル時のDB接続も要求しない。詳細は [adapters.md](adapters.md) を参照。

Factは通常のPHPオブジェクトで、専用のインターフェースを要求しない。
型はクラス名／インターフェース名で識別し、リフレクションで正規化する。
同一型に異なる意味を持たせたい場合は、現段階では別の値オブジェクト型を使う。
名前付きFactと生成元の選択指定は将来の追加機能とする。

## 計画の構築

型ごとの生成元を索引化し、Intentの結果から深さ優先で依存を解決する。
解決中の型を再訪したら循環、生成元がなければ不足、複数なら曖昧性として拒否する。
解決済み型を記録し、共有依存を複数回実行しない。
リソースと宣言入力を最初から解決済みとして扱う。

検証の対象は、登録された全メソッドのシグネチャと、全Intentから到達する依存グラフ。
到達しないグラフの循環や複数生成元は拒否しない。新しいIntentから到達した時点で検証する。
コンパイルはOperationのメソッドを呼ばないが、クラス名による登録ではコンストラクターを呼ぶ。
登録時のオブジェクト生成も制御したい場合は、利用側で構築済みインスタンスを渡す。

実行計画を中間表現としてメモリ上に保持し、通常実行では型キーから引数を取得する。
Phase 2では、この中間表現から直接メソッド呼び出しのPHPを生成する。
生成したクロージャーは入力を検証し、ローカル変数で共有Factを一度だけ生成する。
Operationやリソースをシリアライズせず、Applicationで登録した実体を渡す。
永続キャッシュの読み込みでは定義・型・対象ソース・フレームワークのソースを照合する。
これらの確認には読み込み時のコストがあるため、通常実行と起動時を分けて計測する。
詳細は [compiler.md](compiler.md) を参照。

## 制約と副作用の実行境界

Phase 3ではIntentのrequireとOperation・Constraintのrequiresを計画へ組み込む。
制約依存も含むグラフで循環・不足を検出し、必要なFactを解決してDecisionを判定する。
機密データの読み取りはOperation自体に認証等の制約を指定して保護する。
Intentの必須制約は、結果が入力・リソースに存在する場合も省略しない。
通常実行と生成PHPの両方で同じ境界を維持し、Decision自体は実行間でキャッシュしない。

OutcomeのFact型は `#[Operation(produces: FactType::class)]` で明示する。
副作用は実行ごとに収集し、全制約と処理の成功後にだけEffect Executorへ渡す。
シミュレーションは同じ計画で制約と結果型を検証し、Effectハンドラーを呼ばずに要求を返す。
読み取りリソースのFake差し替えも可能にする。

トランザクションは明示したTransactionManager一つの範囲とする。PDO版では同じ接続上の
ユーザー保存とOutbox登録をまとめられる。SMTP等の外部システムを一括で巻き戻すとは扱わない。
冪等性、配信ワーカー、再試行、監査履歴、分散トランザクションは後続の設計範囲とする。
PHPメソッド内の任意の書き込みを言語レベルで阻止するものではない。
詳細は [constraints-effects.md](constraints-effects.md) を参照。

## 配布と実行基盤の拡張

Phase 5のInspectorは登録定義から独立した値のスナップショットを作る。IntentごとにPlannerで検証し、
一つのIntentの不備で他のIntentの診断を中断しない。Operation・Constraint・Effectを呼ばず、
Applicationが保持する計画も置き換えない。可視化では型依存と制約依存を分け、共有Factを一つのノードにする。
ソースのハッシュと型契約の差分から影響するIntentを求める。動的なEffectは、Outcomeを持つIntentについて
登録ハンドラー全体を候補にする。任意のPHP呼び出し・外部データまで完全に追跡する解析とはしない。
詳細は [inspection.md](inspection.md) を参照。

当面は `lattice/kernel` 一つにまとめ、コアの契約が安定した段階でcontracts、compiler、
effects、http、console、worker、testing、inspectorへの分割を検討する。
現時点で存在しないComposerパッケージへの依存は定義しない。
公開ライセンスは未決定のため、Composerのlicense指定とLICENSEファイルはまだ設けていない。

Phase 6では非同期I/OとCPU並列実行を分ける。runConcurrentはConstraintで区切った範囲内を
依存が解決した波ごとに実行する。Fiberの導入だけでCPU処理が並列化するとは扱わない。
プロセスプールはIntent全体を独立プロセスへ渡し、各プロセスがbootstrapからリソースを生成する。
HTTP(S)による別ノードへの委譲も同じ版付きJSONプロトコルを使う。Fact型はCodecへ明示登録し、
リソース・クロージャー・PHPオブジェクトの内部状態は送信しない。

各ジョブは新しいContextを持ち、終了時は登録オブジェクトのResettableフックを一度ずつ呼ぶ。
リセット失敗後のワーカーは再利用しない。Connectionは未完了トランザクションを取消し、次回利用時に接続を開く。
Effectは全処理の成功後に既存の計画順で実行する。通信断やタイムアウト後は既にコミットした可能性があり、
自動再試行やexactly-onceを保証しない。キュー、Outbox配信、ノード自動探索、分散トランザクション、
Factの有効期限、監査記録、Replayは別の追加機能とする。詳細は [runtime.md](runtime.md) を参照。
