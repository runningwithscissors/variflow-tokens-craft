<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Compile;

use BisonDigital\Variflow\Core\Validate\ValidationReport;

final class CompileResult
{
    public readonly string $cssFileName;
    public readonly string $manifestFileName;
    /** "tokens.<hash>.layout.css", or null when the set has no grid (1.3.0). */
    public readonly ?string $layoutFileName;
    /** "tokens.<hash>.motion.css", or null when the set has no motion presets (1.5.0). */
    public readonly ?string $motionFileName;
    /** "tokens.<hash>.motion.js", beside the motion stylesheet (1.5.0). */
    public readonly ?string $motionScriptFileName;

    /**
     * @param list<string> $notes     tokens skipped and why; the component variants (1.3.0); whether the layout presets are the defaults
     * @param string|null  $layoutCss the layout stylesheet, when the set has a grid (1.3.0)
     * @param string|null  $motionCss the motion stylesheet, when the set has motion presets (1.5.0)
     * @param string|null  $motionJs  the motion script that goes with it (1.5.0)
     */
    public function __construct(
        public readonly string $css,
        public readonly string $manifestJson,
        public readonly string $hash,
        public readonly array $notes,
        public readonly ValidationReport $report,
        public readonly ?string $layoutCss = null,
        public readonly ?string $motionCss = null,
        public readonly ?string $motionJs = null,
    ) {
        $this->cssFileName = 'tokens.' . $hash . '.css';
        $this->manifestFileName = 'tokens.' . $hash . '.json';
        $this->layoutFileName = $layoutCss === null ? null : self::layoutFile($hash);
        $this->motionFileName = $motionCss === null ? null : self::motionFile($hash);
        $this->motionScriptFileName = $motionCss === null ? null : self::motionScriptFile($hash);
    }

    /** The motion stylesheet's file name for a build hash (1.5.0). */
    public static function motionFile(string $hash): string
    {
        return 'tokens.' . $hash . '.motion.css';
    }

    /** The motion script's file name for a build hash (1.5.0). */
    public static function motionScriptFile(string $hash): string
    {
        return 'tokens.' . $hash . '.motion.js';
    }

    /** The layout stylesheet's file name for a build hash. */
    public static function layoutFile(string $hash): string
    {
        return 'tokens.' . $hash . '.layout.css';
    }

    /** @return array<string, mixed> */
    public function manifest(): array
    {
        return json_decode($this->manifestJson, true, 512, JSON_THROW_ON_ERROR);
    }
}
