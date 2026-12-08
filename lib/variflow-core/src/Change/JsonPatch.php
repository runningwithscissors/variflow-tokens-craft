<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Change;

/**
 * An RFC 6902 patch against one token file, plus the patched text.
 */
final class JsonPatch
{
    /**
     * @param list<array{op: string, path: string, value?: mixed}> $operations
     * @param string                                                $targetFile base | site
     * @param list<string>                                          $warnings
     * @param bool                                                  $reformatted true when splicing failed and the file was re-encoded
     */
    public function __construct(
        public readonly array $operations,
        public readonly string $targetFile,
        public readonly array $warnings,
        private readonly string $sourceJson,
        private readonly string $patchedJson,
        public readonly bool $reformatted,
    ) {
    }

    /** The patched file. Given the file the patch was built from, returns the prepared result. */
    public function apply(string $json): string
    {
        if ($json === $this->sourceJson) {
            return $this->patchedJson;
        }

        return (new JsonSplicer())->apply($json, $this->operations)['json'];
    }

    /** Unified-diff text of the change, for the CP's "Copy patch" box. */
    public function toText(): string
    {
        return TextDiff::unified($this->sourceJson, $this->patchedJson, $this->targetFile === 'base' ? 'tokens.base.json' : 'tokens.json');
    }

    /** RFC 6902 JSON. */
    public function toJson(): string
    {
        return (string) json_encode($this->operations, JSON_PRETTY_PRINT | JsonPrinter::FLAGS);
    }
}
