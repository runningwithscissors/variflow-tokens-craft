<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import\Modes;

use BisonDigital\Variflow\Core\Import\Modes\Inference\InferenceOptions;

/** The developer's choices for a mode import. Names match without regard to case. */
final class ModeOptions
{
    /**
     * @param ?string               $default     the mode that becomes the base and defaultScheme
     * @param ?string               $schemesFrom the group whose modes become schemes
     * @param array<string, string> $use         other groups: group => the mode to use (default: its first)
     * @param InferenceOptions      $inference   which labels, tiers, contrast pairs and derive rules to infer (Phase 8g)
     * @param ?Extras               $extras      what the export can't carry, merged in before the review; its
     *                                           contrast pairs, when it has any, replace pair inference
     */
    public function __construct(
        public readonly ?string $default = null,
        public readonly ?string $schemesFrom = null,
        public readonly array $use = [],
        public readonly InferenceOptions $inference = new InferenceOptions(),
        public readonly ?Extras $extras = null,
    ) {
    }
}
