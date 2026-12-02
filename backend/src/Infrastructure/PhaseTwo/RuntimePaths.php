<?php

declare(strict_types=1);

namespace MetPoker\Infrastructure\PhaseTwo;

final class RuntimePaths
{
    public static function outsidePublic(string $path): string
    {
        if ($path === '' || str_contains($path, "\0") || is_link($path)) {
            throw new \RuntimeException('A private filesystem path is required.');
        }
        $parent = realpath(dirname($path));
        $name = basename($path);
        if ($parent === false || $name === '' || $name === '.' || $name === '..'
            || (DIRECTORY_SEPARATOR === '\\' && (str_contains($name, ':') || rtrim($name, ' .') !== $name))) {
            throw new \RuntimeException('The private file directory or filename is invalid.');
        }
        $resolved = $parent . DIRECTORY_SEPARATOR . $name;
        $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'public';
        $public = str_replace('\\', '/', realpath($root) ?: $root);
        $candidate = str_replace('\\', '/', realpath($resolved) ?: $resolved);
        if (DIRECTORY_SEPARATOR === '\\') {
            $public = strtolower($public);
            $candidate = strtolower($candidate);
        }
        if ($candidate === $public || str_starts_with($candidate, $public . '/')) {
            throw new \RuntimeException('Runtime files must be outside the web root.');
        }
        return $resolved;
    }
}
