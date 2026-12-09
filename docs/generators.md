# 機能・ページのひな形生成

## コマンド

リポジトリのルートで実行します。

```sh
php bin/lattice make:feature user.profile
php bin/lattice make:page Dashboard --title="ダッシュボード"
php bin/lattice --help
```

ComposerでLatticeを依存に追加したプロジェクトでは、プロジェクトのルートで
`php vendor/bin/lattice make:feature user.profile` のように実行します。
実行時にひな形生成の処理が読み込まれるのは、この開発用コマンドを呼び出した場合だけです。
HTTPの通常の実行には生成処理を追加しません。

## 機能の生成

`make:feature user.profile` は、以下を生成します。

```text
application/Features/User/Profile/
  Input.php
  Result.php
  Execute.php
  register.php
  README.md
```

名前空間は `App\Features\User\Profile`、Intent名は `user.profile` です。
`Input` と `Result` は通常のreadonlyオブジェクトで、`Execute` は属性付きOperationです。
最初は文字列の入力をそのまま結果へ渡す処理を生成します。入力項目と処理を機能に合わせて変更してください。

登録はアプリケーション側で明示的に行います。

```php
require 'vendor/autoload.php';

$app = new \Lattice\Application();
(require 'application/Features/User/Profile/register.php')($app);
$app->compile();

$result = $app->run('user.profile', new \App\Features\User\Profile\Input('example'));
```

このリポジトリ内で試す場合は、最初のrequireを `require 'autoload.php';` に変更します。
`register.php` は必要なクラスを読み込むため、利用側のComposer設定を自動編集しません。
生成したディレクトリはまとめて移動できます。移動後は登録ファイルの参照先を変更してください。

## ページの生成

`make:page Dashboard --title="ダッシュボード"` は、以下を生成します。

```text
application/Pages/Dashboard/
  PageData.php
  BuildPage.php
  register.php
  routes.php
  template.php
  README.md
```

名前空間は `App\Pages\Dashboard`、Intent名は `dashboard.view`、URLは `/dashboard` です。
`BuildPage` が `PageData` を生成し、ルートの出力処理が `template.php` をHTMLとして表示します。
ページの表示タイトルは `--title`、URLは `--path` で指定できます。

プロジェクトのルートに `http.php` を作成します。

```php
<?php

require 'vendor/autoload.php';

$app = new \Lattice\Application();
(require 'application/Pages/Dashboard/register.php')($app);

$http = new \Lattice\Http\Router($app);
(require 'application/Pages/Dashboard/routes.php')($http);
$http->compile()->handle(\Lattice\Http\Request::fromGlobals())->send();
```

同じルートディレクトリでサーバーを起動します。

```sh
php -S 127.0.0.1:8080 http.php
```

ブラウザーで `http://127.0.0.1:8080/dashboard` を開きます。
リポジトリ内で試すときは `vendor/autoload.php` を `autoload.php` に変更してください。
この段階でHTMLページが表示されます。実際の内容は `BuildPage.php` と `template.php` で実装します。

生成するルートはGET/HEADに対応します。HTMLの表示値は `htmlspecialchars()` でエスケープします。
テンプレートのパスは生成したディレクトリ内に固定し、URL等の外部入力からは選びません。

## 名前の変換

| 指定名 | 生成する名前空間の末尾 | 機能Intent | ページIntent | 既定のページURL |
| --- | --- | --- | --- | --- |
| `UserProfile` | `UserProfile` | `user-profile` | `user-profile.view` | `/user-profile` |
| `user-profile` | `UserProfile` | `user-profile` | `user-profile.view` | `/user-profile` |
| `user.profile` | `User\Profile` | `user.profile` | `user.profile.view` | `/user/profile` |
| `Admin/Users` | `Admin\Users` | `admin.users` | `admin.users.view` | `/admin/users` |
| `ユーザー一覧` | `ユーザー一覧` | `ユーザー一覧` | `ユーザー一覧.view` | `/ユーザー一覧`（URLエンコードして登録） |

ドット・スラッシュ・バックスラッシュは階層、ハイフン・アンダースコア・空白は単語の区切りとして扱います。
階層の各名前は文字で始め、以降は文字と数字を使用できます。
日本語も指定できます。パストラバーサルとなる `..`、空の階層、数字で始まる名前は拒否します。

## オプション

| オプション | 対象 | 内容 |
| --- | --- | --- |
| `--directory=modules` | 共通 | 名前の階層を配置する親ディレクトリ。現在の作業ディレクトリが基準 |
| `--namespace="Company\Features"` | 共通 | 名前の階層を追加するベース名前空間 |
| `--dry-run` | 共通 | Intent・名前空間・出力予定ファイルを表示。ファイルやディレクトリは作らない |
| `--title="利用者一覧"` | ページ | 表示タイトル |
| `--path=/members` | ページ | 公開URL。プレースホルダー・クエリ・フラグメントは指定不可 |
| `--help` | 共通 | ヘルプを表示 |

`--directory modules` のように値を別の引数として渡す形式にも対応します。
ベース名前空間を省略すると機能は `App\Features`、ページは `App\Pages` になります。
出力先を省略すると機能は `application/Features`、ページは `application/Pages` になります。
これは生成時の既定値で、ランタイムがディレクトリ名を要求するものではありません。

```sh
php bin/lattice make:feature Billing.Invoice --directory=modules --namespace="Company\Features"
php bin/lattice make:page UserList --title="利用者一覧" --path=/members --dry-run
```

## 既存ファイルとエラー

生成先のディレクトリ・ファイルが既にあれば、上書きせず終了コード1を返します。
名前やオプションの不備は終了コード2、成功・ヘルプ・ドライランは0です。
書き込み前に生成するPHPを構文検証し、書き込み途中の失敗時には作成したファイルを片付けます。
既存の登録ファイル・Composer設定・ルートは自動変更しません。生成したregister.phpとroutes.phpを
利用側で読み込んでください。生成した各READMEにも、その生成先に合わせた実行例を出力します。
