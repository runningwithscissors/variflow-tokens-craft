<?php

namespace BisonDigital\Variflow\Craft\models;

use craft\base\Model;

/**
 * The plugin's settings, set in config/variflow.php (Craft merges that file over these). Every
 * value may be an environment variable ("$VARIFLOW_PREFIX") or start with an alias
 * ("@config/tokens/site.tokens.json"). Null means "use the default".
 *
 * The keys match the ExpressionEngine add-on's settings without the "variflow_" prefix, in
 * camelCase: variflow_tokens_file is tokensFile here.
 */
class Settings extends Model
{
    /** The site's token file. Default: @config/tokens/site.tokens.json */
    public ?string $tokensFile = null;

    /** An optional shared base file, merged under the site's token file. */
    public ?string $baseTokensFile = null;

    /** The CSS custom property prefix: --vf-color-… Default: vf */
    public ?string $prefix = null;

    /** Where builds are written; each site gets a folder named after its handle. Default: @webroot/variflow-tokens */
    public ?string $outputDir = null;

    /** The URL of outputDir. Default: @web/variflow-tokens, where @web is the web root on each site's domain. */
    public ?string $outputUrl = null;

    /** @var list<string>|null Framework maps: built-in names ("bootstrap-5.3") or paths to .json map files. */
    public ?array $maps = null;

    /** Rebuild on CP requests when the token file changed. Null: on in dev mode, off otherwise. */
    public bool|string|null $autoBuild = null;

    /** Contrast pair failures are errors rather than warnings. */
    public bool|string|null $contrastStrict = null;

    /** How many earlier builds keep their files for rollback. Default: 5 */
    public int|string|null $keepBuilds = null;

    /** Reduced motion for the motion presets (1.5.0): soften, off or none. Null: the token file's reducedMotion (soften by default). */
    public ?string $reducedMotion = null;

    /**
     * Tailwind CSS v4: a .css file each build writes the tokens to as a theme, for your stylesheet
     * to import after Tailwind ("@root/src/css/variflow.css"; "{site}" is the site's handle). Null: none.
     */
    public ?string $tailwindFile = null;

    /** "keep" (the default) adds tokens beside Tailwind's own values; "replace" leaves only tokens where they exist. */
    public ?string $tailwindDefaults = null;

    /** @var array<string, array<string, mixed>> Per-site overrides, keyed by site handle, with the same keys. */
    public array $sites = [];

    /**
     * The settings as the resolver reads them: only those that are set, so the rest fall back to
     * the defaults and are reported as such.
     *
     * @return array<string, mixed>
     */
    public function configured(): array
    {
        $out = [];
        foreach (['tokensFile', 'baseTokensFile', 'prefix', 'outputDir', 'outputUrl', 'maps', 'autoBuild', 'contrastStrict', 'keepBuilds', 'reducedMotion', 'tailwindFile', 'tailwindDefaults', 'sites'] as $key) {
            $value = $this->$key;
            if ($value !== null && $value !== '' && $value !== []) {
                $out[$key] = $value;
            }
        }

        return $out;
    }
}
