<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Validate;

/**
 * An ordered list of issues. Order is deterministic: severity (errors first), then file
 * (base, site, none), then pointer, code and message.
 */
final class ValidationReport
{
    public const SCHEMA_VERSION = 1;

    /** @var list<Issue> */
    public readonly array $issues;

    /** @param list<Issue> $issues */
    public function __construct(array $issues = [])
    {
        usort($issues, [self::class, 'compare']);
        $this->issues = array_values($issues);
    }

    public function merge(self $other): self
    {
        return new self([...$this->issues, ...$other->issues]);
    }

    public function hasErrors(): bool
    {
        foreach ($this->issues as $issue) {
            if ($issue->isError()) {
                return true;
            }
        }

        return false;
    }

    /** @return list<Issue> */
    public function errors(): array
    {
        return array_values(array_filter($this->issues, fn (Issue $i) => $i->isError()));
    }

    /** @return list<Issue> */
    public function warnings(): array
    {
        return array_values(array_filter($this->issues, fn (Issue $i) => ! $i->isError()));
    }

    /** @return list<string> issue codes in report order */
    public function codes(): array
    {
        return array_map(fn (Issue $i) => $i->code, $this->issues);
    }

    /**
     * Stable shape for adapters to store as JSON.
     *
     * @return array{schemaVersion: int, summary: array{errors: int, warnings: int}, issues: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return [
            'schemaVersion' => self::SCHEMA_VERSION,
            'summary' => ['errors' => count($this->errors()), 'warnings' => count($this->warnings())],
            'issues' => array_map(fn (Issue $i) => $i->toArray(), $this->issues),
        ];
    }

    private static function compare(Issue $a, Issue $b): int
    {
        return [$a->severity->rank(), self::fileRank($a), $a->pointer, $a->code, $a->message]
            <=> [$b->severity->rank(), self::fileRank($b), $b->pointer, $b->code, $b->message];
    }

    private static function fileRank(Issue $issue): int
    {
        return match ($issue->file?->value) {
            'base' => 0,
            'site' => 1,
            default => 2,
        };
    }
}
