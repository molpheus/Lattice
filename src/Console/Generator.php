<?php

declare(strict_types=1);

namespace Lattice\Console;

final class Generator
{
    /**
     * @param array<string, string|bool> $options
     * @return array{namespace: string, intent: string, files: list<string>}
     */
    public function generate(string $kind, string $name, array $options = []): array
    {
        if (!in_array($kind, ['feature', 'page'], true)) {
            throw new \InvalidArgumentException('Template kind must be feature or page.');
        }
        $parts = $this->nameParts($name);
        $baseNamespace = $options['namespace'] ?? ($kind === 'page' ? 'App\\Pages' : 'App\\Features');
        if (!is_string($baseNamespace) || !preg_match('/^[\p{L}_][\p{L}\p{N}_]*(?:\\\\[\p{L}_][\p{L}\p{N}_]*)*$/uD', $baseNamespace)) {
            throw new \InvalidArgumentException('Namespace must contain valid PHP identifiers separated by backslashes.');
        }
        $directory = $options['directory'] ?? ($kind === 'page' ? 'application/Pages' : 'application/Features');
        if (!is_string($directory) || $directory === '' || str_contains($directory, "\0")) {
            throw new \InvalidArgumentException('An output directory is required.');
        }
        $namespace = $baseNamespace . '\\' . implode('\\', $parts);
        $slugs = array_map($this->slug(...), $parts);
        $intent = implode('.', $slugs) . ($kind === 'page' ? '.view' : '');
        $target = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $parts);
        $title = $options['title'] ?? preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', ' ', $parts[count($parts) - 1]);
        if (!is_string($title) || !preg_match('//u', $title)) {
            throw new \InvalidArgumentException('Page title must be valid UTF-8.');
        }
        $path = $options['path'] ?? '/' . implode('/', array_map('rawurlencode', $slugs));
        if (!is_string($path) || !str_starts_with($path, '/') || strpbrk($path, "?#{}\\\r\n\0") !== false) {
            throw new \InvalidArgumentException('Page path must start with / and contain no query, fragment or placeholders.');
        }
        $pathParts = explode('/', $path);
        foreach ($pathParts as &$segment) {
            $segment = rawurldecode($segment);
            if (in_array($segment, ['.', '..'], true)) {
                throw new \InvalidArgumentException('Page path must not contain dot segments.');
            }
            $segment = rawurlencode($segment);
        }
        $path = implode('/', $pathParts);
        $files = Templates::render($kind, $namespace, $intent, $title, $path, $target);
        foreach ($files as $file => $contents) {
            if (str_ends_with($file, '.php')) {
                try {
                    token_get_all($contents, TOKEN_PARSE);
                } catch (\ParseError $error) {
                    throw new \InvalidArgumentException('Name or namespace cannot be used in PHP: ' . $error->getMessage());
                }
            }
        }
        if (file_exists($target) || is_link($target)) {
            throw new \RuntimeException("Target already exists; no files were written: {$target}");
        }
        if (!($options['dry-run'] ?? false)) {
            $this->write($target, $files);
        }
        return ['namespace' => $namespace, 'intent' => $intent, 'files' => array_map(static fn (string $file): string => $target . DIRECTORY_SEPARATOR . $file, array_keys($files))];
    }

    /** @return non-empty-list<string> */
    private function nameParts(string $name): array
    {
        if ($name === '' || strlen($name) > 180 || !preg_match('//u', $name)) {
            throw new \InvalidArgumentException('Name must be valid UTF-8 and 1..180 bytes long.');
        }
        $parts = preg_split('~[./\\\\]~u', $name);
        foreach ($parts as &$part) {
            if (!preg_match('/^[\p{L}][\p{L}\p{N}]*(?:[-_ ][\p{L}][\p{L}\p{N}]*)*$/uD', $part)) {
                throw new \InvalidArgumentException('Use letter-led names, with dots or slashes for nesting and hyphens, underscores or spaces between words.');
            }
            $part = implode('', array_map('ucfirst', preg_split('/[-_ ]/u', $part)));
        }
        return $parts;
    }

    private function slug(string $part): string
    {
        $part = preg_replace('/([A-Z]+)([A-Z][a-z])/', '$1-$2', $part);
        return strtolower(preg_replace('/([a-z0-9])([A-Z])/', '$1-$2', $part));
    }

    /** @param array<string, string> $files */
    private function write(string $target, array $files): void
    {
        $parent = dirname($target);
        if (!is_dir($parent) && !@mkdir($parent, 0777, true) && !is_dir($parent)) {
            throw new \RuntimeException("Cannot create output directory: {$parent}");
        }
        // Exclusive directory creation prevents overwriting another generator's files.
        if (!@mkdir($target)) {
            throw new \RuntimeException("Cannot create new target directory: {$target}");
        }
        $created = [];
        try {
            foreach ($files as $file => $contents) {
                $path = $target . DIRECTORY_SEPARATOR . $file;
                $handle = @fopen($path, 'x');
                if ($handle === false) {
                    throw new \RuntimeException("Cannot create file: {$path}");
                }
                $created[] = $path;
                try {
                    if (fwrite($handle, $contents) !== strlen($contents)) {
                        throw new \RuntimeException("Cannot write complete file: {$path}");
                    }
                } finally {
                    fclose($handle);
                }
            }
        } catch (\Throwable $error) {
            foreach (array_reverse($created) as $path) {
                @unlink($path);
            }
            @rmdir($target);
            throw $error;
        }
    }
}
