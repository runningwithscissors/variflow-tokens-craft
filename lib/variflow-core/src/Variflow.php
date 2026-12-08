<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core;

use BisonDigital\Variflow\Core\Compile\CompileOptions;
use BisonDigital\Variflow\Core\Compile\CompileRefused;
use BisonDigital\Variflow\Core\Compile\CompileResult;
use BisonDigital\Variflow\Core\Compile\CssCompiler;
use BisonDigital\Variflow\Core\Change\JsonPatch;
use BisonDigital\Variflow\Core\Change\PatchBuilder;
use BisonDigital\Variflow\Core\Diff\Diff;
use BisonDigital\Variflow\Core\Diff\Differ;
use BisonDigital\Variflow\Core\Exception\InvalidPatchRequest;
use BisonDigital\Variflow\Core\Exception\InvalidTokenFile;
use BisonDigital\Variflow\Core\Exception\UnsupportedSource;
use BisonDigital\Variflow\Core\Import\CssImporter;
use BisonDigital\Variflow\Core\Import\ImportDraft;
use BisonDigital\Variflow\Core\Import\ModeImport;
use BisonDigital\Variflow\Core\Import\Modes\ExportFiles;
use BisonDigital\Variflow\Core\Import\Modes\ModeOptions;
use BisonDigital\Variflow\Core\Import\Modes\ModeReview;
use BisonDigital\Variflow\Core\Import\Modes\UnreadableExport;
use BisonDigital\Variflow\Core\Model\Origin;
use BisonDigital\Variflow\Core\Model\Reference;
use BisonDigital\Variflow\Core\Model\TokenSet;
use BisonDigital\Variflow\Core\Parser\DtcgParser;
use BisonDigital\Variflow\Core\Parser\Merger;
use BisonDigital\Variflow\Core\Resolve\ResolvedValue;
use BisonDigital\Variflow\Core\Resolve\Resolver;
use BisonDigital\Variflow\Core\Usage\UsageProvider;
use BisonDigital\Variflow\Core\Validate\ValidateOptions;
use BisonDigital\Variflow\Core\Validate\ValidationReport;
use BisonDigital\Variflow\Core\Validate\Validator;

/**
 * Public API of the core. Signatures are fixed in Phase 0; later phases fill them in.
 */
final class Variflow
{
    private DtcgParser $parser;
    private Merger $merger;
    private Resolver $resolver;
    private Validator $validator;

    public function __construct()
    {
        $this->parser = new DtcgParser();
        $this->merger = new Merger();
        $this->resolver = new Resolver();
        $this->validator = new Validator(null, $this->resolver);
    }

    /**
     * Parse a site token file, optionally merged over a base file and under an assets file.
     * Load-time issues are kept on the TokenSet and included in every validate() report.
     *
     * The assets file (1.4.0) is a token file holding only $extensions.variflow.assets and
     * schemes' asset swaps: what a control panel writes so editors never touch the token file.
     * Its assets replace the site's of the same name; see Merger::layerAssets().
     *
     * @throws InvalidTokenFile for invalid JSON or a root that isn't an object
     */
    public function load(string $json, ?string $baseJson = null, ?string $assetsJson = null): TokenSet
    {
        $set = $this->parser->parse($json, Origin::Site);
        if ($baseJson !== null) {
            $set = $this->merger->merge($this->parser->parse($baseJson, Origin::Base), $set);
        }
        if ($assetsJson === null) {
            return $set;
        }

        return $this->merger->layerAssets($set, $this->parser->parse($assetsJson, Origin::Assets));
    }

    public function validate(TokenSet $tokenSet, ?UsageProvider $usage = null, string $prefix = 'vf', ?ValidateOptions $options = null): ValidationReport
    {
        return $this->validator->validate($tokenSet, $usage, $prefix, $options);
    }

    /**
     * Compile to CSS and a manifest. Validates first.
     *
     * @throws CompileRefused when the set has validation errors
     */
    public function compile(TokenSet $tokenSet, CompileOptions $options = new CompileOptions()): CompileResult
    {
        return (new CssCompiler($this->resolver, $this->validator))->compile($tokenSet, $options);
    }

    /**
     * What changed between two token sets, with usage impact when a provider is given.
     */
    public function diff(TokenSet $from, TokenSet $to, ?UsageProvider $usage = null): Diff
    {
        return (new Differ($this->resolver))->diff($from, $to, $usage);
    }

    /**
     * Resolve a token or scheme reference. A string is parsed with Reference::parse().
     * Never throws on bad token data; returns an unresolved result with a reason instead.
     *
     * @throws \InvalidArgumentException when $reference is a malformed reference string
     */
    public function resolve(TokenSet $tokenSet, Reference|string $reference, ?string $scheme = null): ResolvedValue
    {
        $reference = is_string($reference) ? Reference::parse($reference) : $reference;

        return $this->resolver->resolve($tokenSet, $reference, $scheme);
    }

    /**
     * A patch that renames a token in the file that defines it, records the rename and
     * rewrites references in that file.
     *
     * @throws UnsupportedSource   for a set loaded from Tokens Studio
     * @throws InvalidPatchRequest when $from isn't defined in $fileJson or $to can't be used
     */
    public function renamePatch(TokenSet $set, string $fileJson, string $from, string $to): JsonPatch
    {
        return (new PatchBuilder())->rename($set, $fileJson, $from, $to);
    }

    /**
     * A patch that marks a token deprecated: "Use <replacement>." or true.
     *
     * @throws UnsupportedSource   for a set loaded from Tokens Studio
     * @throws InvalidPatchRequest when $name isn't defined in $fileJson or the replacement doesn't exist
     */
    public function deprecatePatch(TokenSet $set, string $fileJson, string $name, ?string $replacement = null): JsonPatch
    {
        return (new PatchBuilder())->deprecate($set, $fileJson, $name, $replacement);
    }

    /**
     * A draft token file from existing CSS custom properties.
     */
    public function importCss(string $css): ImportDraft
    {
        return (new CssImporter())->import($css);
    }

    /**
     * A draft token file from a design-token export with modes (Figma, Tokens Studio, a DTCG
     * resolver document): the default mode is the base, the other modes become schemes.
     *
     * @param array<string, string> $files relative path => JSON text
     * @param array<string, string> $modes file => "mode" or "group/mode", for DTCG files
     * @throws UnreadableExport when the files can't be read as an export
     */
    public function importTokens(array $files, ModeOptions $options = new ModeOptions(), array $modes = []): ModeReview
    {
        return (new ModeImport($this))->import((new ExportFiles())->read($files, $modes), $options);
    }
}
