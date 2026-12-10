<?php

declare(strict_types=1);

namespace Lattice\Console;

use Lattice\Application;

/** Development-only graph inspection; bootstraps are trusted local PHP. */
final class InspectCommand
{
    public function run(string $command, array $arguments): int
    {
        $options = ['bootstrap' => 'bootstrap.php', 'format' => 'text'];
        $allowed = match ($command) {
            'snapshot' => ['bootstrap', 'output'],
            'impact' => ['bootstrap', 'format', 'baseline', 'changed'],
            default => ['bootstrap', 'format'],
        };
        $seen = [];
        $changed = [];
        $intent = null;
        for ($i = 0; $i < count($arguments); ++$i) {
            $argument = $arguments[$i];
            if (!str_starts_with($argument, '--')) {
                if ($command !== 'inspect' || $intent !== null) { throw new \InvalidArgumentException('Only inspect accepts one Intent name.'); }
                $intent = $argument;
                continue;
            }
            [$key, $value] = array_pad(explode('=', substr($argument, 2), 2), 2, null);
            if (!in_array($key, $allowed, true) || (isset($seen[$key]) && $key !== 'changed')) { throw new \InvalidArgumentException('Unknown or duplicate option: --' . $key); }
            $value ??= $arguments[++$i] ?? null;
            if ($value === null || $value === '' || str_starts_with($value, '--') || str_contains($value, "\0")) { throw new \InvalidArgumentException('A value is required for --' . $key); }
            if ($key !== 'format' && str_contains($value, '://')) { throw new \InvalidArgumentException('Local file paths are required.'); }
            if ($key === 'changed') { $changed[] = $value; } else { $options[$key] = $value; }
            $seen[$key] = true;
        }
        $formats = $command === 'inspect' ? ['text', 'json', 'mermaid'] : ['text', 'json'];
        if (!in_array($options['format'], $formats, true)) { throw new \InvalidArgumentException('Unsupported inspection format.'); }
        if ($command === 'impact' && !isset($options['baseline']) && $changed === []) { throw new \InvalidArgumentException('impact needs --baseline or --changed.'); }
        $file = realpath($options['bootstrap']);
        if ($file === false || !is_file($file)) { throw new \RuntimeException('Application bootstrap not found.'); }
        $app = (static fn (string $path): mixed => require $path)($file);
        if (!$app instanceof Application) { throw new \RuntimeException('Bootstrap must return a Lattice\\Application instance.'); }
        $inspector = $app->inspect(null, [$file]);
        $report = $inspector->report();
        if ($inspector->hasErrors()) {
            echo $options['format'] === 'json' ? self::json($report) : self::text($report);
            return 1;
        }
        if ($intent !== null && !array_key_exists($intent, $report['intents'])) { throw new \InvalidArgumentException('Unknown Intent: ' . $intent); }
        if ($command === 'snapshot') {
            $json = self::json($inspector->snapshot());
            if (isset($options['output'])) {
                // Exclusive creation protects existing source, baselines and symlinks.
                $stream = @fopen($options['output'], 'xb');
                if ($stream === false) { throw new \RuntimeException('Snapshot output must be a new file in an existing directory.'); }
                try {
                    if (fwrite($stream, $json) !== strlen($json) || !fflush($stream)) { throw new \RuntimeException('Cannot write inspection snapshot.'); }
                } catch (\Throwable $error) { fclose($stream); unlink($options['output']); throw $error; }
                fclose($stream);
                echo 'Saved inspection snapshot: ' . $options['output'] . PHP_EOL;
            } else { echo $json; }
            return 0;
        }
        if ($command === 'impact') {
            $baseline = null;
            if (isset($options['baseline'])) {
                $json = @file_get_contents($options['baseline']);
                if ($json === false) { throw new \InvalidArgumentException('Cannot read inspection baseline.'); }
                try { $baseline = json_decode($json, true, 512, JSON_THROW_ON_ERROR); } catch (\JsonException) { throw new \InvalidArgumentException('Invalid inspection baseline JSON.'); }
                if (!is_array($baseline)) { throw new \InvalidArgumentException('Baseline must be a JSON object.'); }
            }
            $impact = $inspector->impact($baseline, $changed);
            if ($options['format'] === 'json') { echo self::json($impact); }
            else {
                echo 'Affected Intents: ' . count($impact['affected']) . PHP_EOL;
                foreach ($impact['affected'] as $name => $reasons) { echo '  ' . $name . ': ' . implode(', ', $reasons) . PHP_EOL; }
                foreach ($impact['unmatched'] as $path) { echo 'Unmatched file: ' . $path . PHP_EOL; }
            }
            return 0;
        }
        if ($options['format'] === 'mermaid') { echo $inspector->mermaid($intent); return 0; }
        if ($intent !== null) { $report['intents'] = [$intent => $report['intents'][$intent]]; }
        echo $options['format'] === 'json' ? self::json($report) : self::text($report);
        return 0;
    }

    private static function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
    }

    private static function text(array $report): string
    {
        $text = 'Intents: ' . count($report['intents']) . PHP_EOL;
        foreach ($report['intents'] as $name => $intent) {
            $text .= $name . ': ' . implode(', ', $intent['inputs']) . ' -> ' . $intent['output'] . PHP_EOL;
            foreach ($intent['steps'] as $i => $step) { $text .= '  ' . ($i + 1) . '. ' . $step['kind'] . ' ' . $step['id'] . PHP_EOL; }
        }
        foreach ($report['diagnostics'] as $diagnostic) { $text .= strtoupper($diagnostic['severity']) . ' ' . $diagnostic['code'] . ($diagnostic['intent'] === null ? '' : ' [' . $diagnostic['intent'] . ']') . ': ' . $diagnostic['message'] . PHP_EOL; }
        return $text;
    }
}
