<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model;

final class ContrastPair
{
    public const RULE_TEXT = 'text';
    public const RULE_UI = 'ui';

    public function __construct(
        public readonly string $fg,
        public readonly string $bg,
        public readonly string $rule,
        public readonly Origin $origin,
        public readonly string $pointer,
        public readonly ?int $line = null,
    ) {
    }

    public function key(): string
    {
        return $this->fg . '|' . $this->bg . '|' . $this->rule;
    }
}
