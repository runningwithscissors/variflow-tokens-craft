<?php

namespace BisonDigital\Variflow\Platform\Build;

use BisonDigital\Variflow\Core\Diff\Diff;
use BisonDigital\Variflow\Core\Validate\ValidationReport;

/** What a build, verify or rollback did. */
final class BuildResult
{
    public const PUBLISHED = 'published';
    public const UNCHANGED = 'unchanged';
    public const FAILED = 'failed';
    public const VERIFIED = 'verified';
    public const ROLLED_BACK = 'rolled_back';
    public const PROBLEM = 'problem';

    /** Exit codes for the CLI. */
    public const EXIT_OK = 0;
    public const EXIT_ERRORS = 1;
    public const EXIT_PROBLEM = 2;

    /**
     * @param list<string> $messages
     * @param list<string> $notes compile notes (skipped tokens)
     */
    public function __construct(
        public readonly string $status,
        public readonly string $site,
        public readonly ?BuildRecord $build = null,
        public readonly ?ValidationReport $report = null,
        public readonly ?Diff $diff = null,
        public readonly array $messages = [],
        public readonly ?string $cssUrl = null,
        public readonly array $notes = [],
        public readonly int $exitCode = self::EXIT_OK,
        // Framework map coverage: [{name, version, rules, applied, skipped: [{selector, missing, reason}]}].
        public readonly array $maps = [],
    ) {
    }

    /** @param list<array<string, mixed>> $maps */
    public function withMaps(array $maps): self
    {
        return $maps === [] ? $this : new self($this->status, $this->site, $this->build, $this->report, $this->diff, $this->messages, $this->cssUrl, $this->notes, $this->exitCode, $maps);
    }

    public static function problem(string $site, string $message, ?ValidationReport $report = null): self
    {
        return new self(self::PROBLEM, $site, null, $report, null, [$message], null, [], self::EXIT_PROBLEM);
    }

    public function ok(): bool
    {
        return $this->exitCode === self::EXIT_OK;
    }

    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'site' => $this->site,
            'exitCode' => $this->exitCode,
            'build' => $this->build?->toArray(),
            'cssUrl' => $this->cssUrl,
            'messages' => $this->messages,
            'notes' => $this->notes,
            'report' => $this->report?->toArray(),
            'diff' => $this->diff?->toArray(),
            'maps' => $this->maps,
        ];
    }
}
