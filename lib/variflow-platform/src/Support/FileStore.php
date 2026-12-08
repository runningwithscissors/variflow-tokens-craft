<?php

namespace BisonDigital\Variflow\Platform\Support;

interface FileStore
{
    public function read(string $path): ?string;

    public function exists(string $path): bool;

    /** @return array{mtime: int, size: int}|null */
    public function stat(string $path): ?array;

    /**
     * Write atomically (temp file + rename). Writing identical content to an existing file is a
     * no-op; different content throws, so a published file is never changed in place.
     */
    public function write(string $path, string $contents): void;

    /**
     * Write atomically, replacing whatever is there (1.3.0). Only for files Variflow owns and
     * edits, such as the assets file; build output goes through write().
     */
    public function replace(string $path, string $contents): void;

    public function delete(string $path): void;
}
