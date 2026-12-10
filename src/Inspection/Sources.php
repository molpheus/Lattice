<?php

declare(strict_types=1);

namespace Lattice\Inspection;

/** @internal Source files, never resource state or closure captures. */
final class Sources
{
    private string $root;
    private array $cache = [];

    public function __construct(string $root)
    {
        $resolved = realpath($root);
        if ($resolved === false || !is_dir($resolved)) { throw new \InvalidArgumentException('Inspection root must be an existing directory.'); }
        $this->root = rtrim(str_replace('\\', '/', $resolved), '/');
    }

    public function path(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        if (!str_starts_with($path, '/') && !preg_match('~^[a-zA-Z]:/~', $path)) { $path = $this->root . '/' . $path; }
        $resolved = realpath($path);
        if ($resolved !== false) { $path = str_replace('\\', '/', $resolved); }
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '.' || $part === '') { continue; }
            if ($part === '..' && $parts !== [] && end($parts) !== '..') { array_pop($parts); }
            else { $parts[] = $part; }
        }
        $prefix = str_starts_with($path, '//') ? '//' : (str_starts_with($path, '/') ? '/' : '');
        $path = $prefix . implode('/', $parts);
        $root = $this->root;
        $inside = PHP_OS_FAMILY === 'Windows' ? str_starts_with(strtolower($path), strtolower($root) . '/') : str_starts_with($path, $root . '/');
        return $inside ? substr($path, strlen($root) + 1) : $path;
    }

    public function file(string $file): array
    {
        $resolved = realpath($file);
        $hash = $resolved === false ? false : @hash_file('sha256', $resolved);
        if ($hash === false) { throw new \RuntimeException('Cannot read inspection source: ' . $file); }
        return [$this->path($resolved) => $hash];
    }

    public function type(string $type): array
    {
        if (isset($this->cache[$type])) { return $this->cache[$type]; }
        $files = [];
        $seen = [];
        $collect = function (\ReflectionClass $class) use (&$collect, &$files, &$seen): void {
            if (isset($seen[$class->name])) { return; }
            $seen[$class->name] = true;
            $file = $class->getFileName();
            if ($file !== false) { $files += $this->file($file); }
            $parent = $class->getParentClass();
            foreach ([...($parent === false ? [] : [$parent]), ...$class->getTraits(), ...$class->getInterfaces()] as $related) { $collect($related); }
        };
        $collect(new \ReflectionClass($type));
        ksort($files, SORT_STRING);
        return $this->cache[$type] = $files;
    }
}
