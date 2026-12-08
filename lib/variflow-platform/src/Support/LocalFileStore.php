<?php

namespace BisonDigital\Variflow\Platform\Support;

final class LocalFileStore implements FileStore
{
    public function read(string $path): ?string
    {
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }
        $contents = file_get_contents($path);

        return $contents === false ? null : $contents;
    }

    public function exists(string $path): bool
    {
        return is_file($path);
    }

    public function stat(string $path): ?array
    {
        clearstatcache(true, $path);

        return is_file($path) ? ['mtime' => (int) filemtime($path), 'size' => (int) filesize($path)] : null;
    }

    public function write(string $path, string $contents): void
    {
        if (is_file($path)) {
            if (hash_file('sha256', $path) === hash('sha256', $contents)) {
                return;
            }
            throw new \RuntimeException("Refusing to overwrite {$path} with different content.");
        }
        $this->put($path, $contents);
    }

    public function replace(string $path, string $contents): void
    {
        if (is_file($path) && ! is_writable($path) && ! is_writable(dirname($path))) {
            throw new \RuntimeException("Can't write {$path}. It isn't writable by the user running PHP.");
        }
        $this->put($path, $contents);
    }

    private function put(string $path, string $contents): void
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! Quiet::run(fn () => mkdir($dir, 0775, true)) && ! is_dir($dir)) {
            throw new \RuntimeException("Can't create the folder {$dir}.");
        }
        // Checked first, and the writes silenced: a failure becomes this exception (the build
        // records it), never a PHP warning. EE's CLI error handler prints even silenced ones.
        if (! is_writable($dir)) {
            $user = function_exists('posix_geteuid') && function_exists('posix_getpwuid') ? ' (' . (posix_getpwuid(posix_geteuid())['name'] ?? '?') . ')' : '';
            throw new \RuntimeException("Can't write {$path}. The folder isn't writable by the user running PHP{$user}.");
        }
        $tmp = $dir . '/.' . basename($path) . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (Quiet::run(fn () => file_put_contents($tmp, $contents)) === false || ! Quiet::run(fn () => rename($tmp, $path))) {
            Quiet::run(fn () => is_file($tmp) && unlink($tmp));
            throw new \RuntimeException("Can't write {$path}.");
        }
        Quiet::run(fn () => chmod($path, 0664));
    }

    public function delete(string $path): void
    {
        if (is_file($path)) {
            Quiet::run(fn () => unlink($path));
        }
    }
}
