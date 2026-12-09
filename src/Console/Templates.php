<?php

declare(strict_types=1);

namespace Lattice\Console;

/** @internal Source templates use literal substitution; user text is PHP-quoted. */
final class Templates
{
    /** @return array<string, string> */
    public static function render(string $kind, string $namespace, string $intent, string $title, string $path, string $target): array
    {
        $feature = $kind === 'feature';
        $header = "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{namespace}};\n\n";
        if ($feature) {
            $files = [
                'Input.php' => $header . <<<'PHP'
final readonly class Input
{
    public function __construct(public string $value)
    {
    }
}
PHP,
                'Result.php' => $header . <<<'PHP'
final readonly class Result
{
    public function __construct(public string $value)
    {
    }
}
PHP,
                'Execute.php' => $header . <<<'PHP'
use Lattice\Attribute\Operation;

final class Execute
{
    #[Operation]
    public function execute(Input $input): Result
    {
        // この機能の処理を実装してください。
        return new Result($input->value);
    }
}
PHP,
                'register.php' => $header . <<<'PHP'
use Lattice\Application;

require_once __DIR__ . '/Input.php';
require_once __DIR__ . '/Result.php';
require_once __DIR__ . '/Execute.php';

return static function (Application $app): void {
    $app->register(Execute::class);
    $app->intent({{intent}})->input(Input::class)->result(Result::class);
};
PHP,
            ];
        } else {
            $files = [
                'PageData.php' => $header . <<<'PHP'
final readonly class PageData
{
    public function __construct(public string $title, public string $message)
    {
    }
}
PHP,
                'BuildPage.php' => $header . <<<'PHP'
use Lattice\Attribute\Operation;

final class BuildPage
{
    #[Operation]
    public function execute(): PageData
    {
        // このページに必要な情報を生成してください。
        return new PageData(
            title: {{title}},
            message: 'このページの処理を実装してください。',
        );
    }
}
PHP,
                'register.php' => $header . <<<'PHP'
use Lattice\Application;

require_once __DIR__ . '/PageData.php';
require_once __DIR__ . '/BuildPage.php';

return static function (Application $app): void {
    $app->register(BuildPage::class);
    $app->intent({{intent}})->result(PageData::class);
};
PHP,
                'routes.php' => $header . <<<'PHP'
use Lattice\Http\Response;
use Lattice\Http\Router;

return static function (Router $http): void {
    $http->get({{path}})
        ->intent({{intent}})
        ->output(static function (PageData $data): Response {
            ob_start();
            try {
                require __DIR__ . '/template.php';
                $html = ob_get_contents();
            } finally {
                ob_end_clean();
            }
            return new Response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
        });
};
PHP,
                'template.php' => <<<'PHP'
<?php

declare(strict_types=1);

/** @var \{{namespace}}\PageData $data */
$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="ja">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $escape($data->title) ?></title>
</head>
<body>
    <main>
        <h1><?= $escape($data->title) ?></h1>
        <p><?= $escape($data->message) ?></p>
    </main>
</body>
</html>
PHP,
            ];
        }
        $registrationPath = var_export(str_replace('\\', '/', $target) . '/register.php', true);
        $routesPath = var_export(str_replace('\\', '/', $target) . '/routes.php', true);
        $usage = <<<'MD'
# {{display}}

Namespace: `{{namespace}}` / Intent: `{{intentText}}`

`register.php` が返すクロージャーを、利用側のApplicationへ明示的に登録します。
クラスはregister.phpが読み込むため、生成先のPSR-4設定は必須ではありません。
Composerで利用する場合、プロジェクトルートのPHPファイルから以下のように呼び出せます。
リポジトリ内で試す場合は最初のrequireを `require 'autoload.php';` に変更してください。
パスはコマンドを実行したディレクトリを基準にしています。

```php
<?php

require 'vendor/autoload.php';

$app = new \Lattice\Application();
(require {{registrationPath}})($app);
MD;
        $usage .= $feature ? <<<'MD'

$app->compile();
$result = $app->run({{intent}}, new \{{namespace}}\Input('example'));
echo json_encode($result, JSON_THROW_ON_ERROR);
```

InputとResultの項目、Executeの処理を機能に合わせて変更してください。
MD : <<<'MD'

$http = new \Lattice\Http\Router($app);
(require {{routesPath}})($http);
$http->compile()->handle(\Lattice\Http\Request::fromGlobals())->send();
```

上記をプロジェクトルートの `http.php` として保存し、ルートで次を実行します。

```sh
php -S 127.0.0.1:8080 http.php
```

ブラウザーで `http://127.0.0.1:8080{{urlPath}}` を開きます。
BuildPageで情報を生成し、template.phpのHTMLを編集してください。
表示する値は必ずエスケープし、テンプレートのパスに外部入力を使用しないでください。
MD;
        $files['README.md'] = $usage;
        $tokens = [
            '{{namespace}}' => $namespace,
            '{{intent}}' => var_export($intent, true),
            '{{intentText}}' => $intent,
            '{{title}}' => var_export($title, true),
            '{{display}}' => str_replace(["\r", "\n"], ' ', $title),
            '{{path}}' => var_export($path, true),
            '{{urlPath}}' => $path,
            '{{registrationPath}}' => $registrationPath,
            '{{routesPath}}' => $routesPath,
        ];
        return array_map(static fn (string $source): string => strtr($source, $tokens) . "\n", $files);
    }
}
