<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Import\Modes;

use BisonDigital\Variflow\Core\Parser\TokensStudioNormaliser;

/**
 * Tokens Studio exports: a single file (sets as top-level keys, $themes, $metadata) or a folder
 * (one file per set, "$themes.json" and "$metadata.json" beside them).
 *
 * Each theme is a mode; a theme's "group" is its mode group (themes without one share the group
 * "Theme"). A theme's tokens are its "enabled" and "source" sets in $metadata.tokenSetOrder.
 * Source sets are only there for references in Tokens Studio, but a Variflow file needs the
 * targets, so they're read too. Without $themes, sets merge in order and the last one wins.
 */
final class TokensStudioReader
{
    public const DEFAULT_GROUP = 'Theme';

    public function __construct(private readonly TokensStudioNormaliser $normaliser = new TokensStudioNormaliser())
    {
    }

    /** @param list<string> $files */
    public function single(\stdClass $root, array $files): ModeCatalog
    {
        $themes = $root->{'$themes'} ?? null;
        if (! is_array($themes) || $themes === []) {
            // No themes: exactly what loading the file as a token file does.
            $normalised = $this->normaliser->normalise($root);
            $notes = array_values(array_filter(
                array_map(fn ($n) => $n['message'], $normalised->notes),
                fn ($m) => ! str_contains($m, '$themes'),
            ));

            return new ModeCatalog(ModeCatalog::FORMAT_TOKENS_STUDIO, ['tokens' => $normalised->root], ['tokens'], [], $files, $notes);
        }
        $sets = [];
        foreach (get_object_vars($root) as $name => $node) {
            if (! str_starts_with((string) $name, '$') && $node instanceof \stdClass) {
                $sets[(string) $name] = $node;
            }
        }

        return $this->catalog($sets, $themes, $root->{'$metadata'} ?? null, $files);
    }

    /**
     * @param array<string, \stdClass> $sets set name (path without .json) => set
     * @param list<string>             $files
     */
    public function folder(array $sets, mixed $themes, mixed $metadata, array $files): ModeCatalog
    {
        if (! is_array($themes) || $themes === []) {
            $order = $this->order($sets, $metadata);
            $layers = [];
            foreach ($order as $name) {
                $layers[$name] = $this->normaliser->convertSet($sets[$name]);
            }

            return new ModeCatalog(ModeCatalog::FORMAT_TOKENS_STUDIO, $layers, array_keys($layers), [], $files);
        }

        return $this->catalog($sets, $themes, $metadata, $files);
    }

    /**
     * @param array<string, \stdClass> $sets
     * @param list<mixed>              $themes
     * @param list<string>             $files
     */
    private function catalog(array $sets, array $themes, mixed $metadata, array $files): ModeCatalog
    {
        $notes = [];
        $layers = [];
        foreach ($this->order($sets, $metadata) as $name) {
            $layers[$name] = $this->normaliser->convertSet($sets[$name]);
        }

        $groups = [];
        $used = [];
        foreach ($themes as $i => $theme) {
            if (! $theme instanceof \stdClass || ! is_string($theme->name ?? null) || trim($theme->name) === '') {
                $notes[] = sprintf('Theme %d has no name, so it was left out.', $i + 1);
                continue;
            }
            $group = is_string($theme->group ?? null) && trim($theme->group) !== '' ? trim($theme->group) : self::DEFAULT_GROUP;
            $mode = trim($theme->name);
            if (isset($groups[$group][$mode])) {
                $notes[] = sprintf('Theme "%s" appears twice in group "%s"; the second was left out.', $mode, $group);
                continue;
            }
            $selected = $theme->selectedTokenSets ?? null;
            $chosen = [];
            if ($selected instanceof \stdClass) {
                foreach (get_object_vars($selected) as $set => $status) {
                    if (in_array($status, ['enabled', 'source'], true)) {
                        if (isset($layers[(string) $set])) {
                            $chosen[] = (string) $set;
                            $used[(string) $set] = true;
                        } else {
                            $notes[] = sprintf('Theme "%s" uses the token set "%s", which isn\'t in the export.', $mode, $set);
                        }
                    }
                }
            }
            $groups[$group][$mode] = $chosen;
        }
        foreach (array_keys($layers) as $name) {
            if (! isset($used[$name])) {
                $notes[] = sprintf('The token set "%s" isn\'t used by any theme, so it was left out.', $name);
            }
        }
        if ($groups === []) {
            throw new UnreadableExport('The Tokens Studio themes ($themes) have no usable theme.');
        }

        return new ModeCatalog(ModeCatalog::FORMAT_TOKENS_STUDIO, $layers, [], $groups, $files, $notes);
    }

    /**
     * Set names in $metadata.tokenSetOrder, then any others in the order given.
     *
     * @param array<string, \stdClass> $sets
     * @return list<string>
     */
    private function order(array $sets, mixed $metadata): array
    {
        $order = [];
        $listed = $metadata instanceof \stdClass && is_array($metadata->tokenSetOrder ?? null) ? $metadata->tokenSetOrder : [];
        foreach ($listed as $name) {
            if (is_string($name) && isset($sets[$name]) && ! in_array($name, $order, true)) {
                $order[] = $name;
            }
        }
        foreach (array_keys($sets) as $name) {
            if (! in_array((string) $name, $order, true)) {
                $order[] = (string) $name;
            }
        }

        return $order;
    }
}
