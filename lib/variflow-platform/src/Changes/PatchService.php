<?php

namespace BisonDigital\Variflow\Platform\Changes;

use BisonDigital\Variflow\Core\Exception\InvalidPatchRequest;
use BisonDigital\Variflow\Core\Exception\InvalidTokenFile;
use BisonDigital\Variflow\Core\Exception\UnsupportedSource;
use BisonDigital\Variflow\Core\Model\Origin;
use BisonDigital\Variflow\Core\Variflow;
use BisonDigital\Variflow\Platform\Site\SiteConfig;
use BisonDigital\Variflow\Platform\Support\FileStore;

/**
 * The patch the developer commits: built by the core against the file on disk that defines the
 * token (its Origin: the site file, or the shared base). The CP never writes it.
 *
 * Result: ok + file, origin, json (RFC 6902), lines (the unified diff as [tag, text]) and
 * warnings; or unsupported (a Tokens Studio source: rename there and export); or error.
 */
final class PatchService
{
    public function __construct(
        private readonly Variflow $core,
        private readonly FileStore $files,
    ) {
    }

    /**
     * @param string $kind RewriteItem::RENAME or RewriteItem::DEPRECATE
     * @param ?string $to  the new name, or the replacement (null = deprecated without one)
     * @return array<string, mixed>
     */
    public function patch(SiteConfig $site, string $kind, string $name, ?string $to): array
    {
        $siteJson = $this->files->read($site->tokensFile);
        $baseJson = $site->baseTokensFile === null ? null : $this->files->read($site->baseTokensFile);
        if ($siteJson === null || ($site->baseTokensFile !== null && $baseJson === null)) {
            return ['ok' => false, 'error' => 'The token file can\'t be read, so no patch can be made.'];
        }
        try {
            $set = $this->core->load($siteJson, $baseJson);
        } catch (InvalidTokenFile $e) {
            return ['ok' => false, 'error' => 'The token file doesn\'t load: ' . $e->getMessage()];
        }
        $token = $set->get($name);
        if ($token === null) {
            return ['ok' => false, 'error' => sprintf('%s isn\'t in the token file on disk any more. Rebuild, then try again.', $name)];
        }
        $base = $token->origin === Origin::Base && $site->baseTokensFile !== null;
        $file = $base ? $site->baseTokensFile : $site->tokensFile;
        $text = (string) ($base ? $baseJson : $siteJson);

        try {
            $patch = $kind === RewriteItem::RENAME
                ? $this->core->renamePatch($set, $text, $name, (string) $to)
                : $this->core->deprecatePatch($set, $text, $name, $to);
        } catch (UnsupportedSource $e) {
            return ['ok' => false, 'unsupported' => $e->getMessage()];
        } catch (InvalidPatchRequest $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }

        return [
            'ok' => true,
            'file' => $file,
            'origin' => $patch->targetFile,
            'json' => $patch->toJson(),
            'lines' => self::lines($patch->toText()),
            'warnings' => $patch->warnings,
        ];
    }

    /**
     * Diff lines without the file header: [tag, text], tag "+", "-", " " or "@" (a hunk break).
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function lines(string $unified): array
    {
        $out = [];
        foreach (explode("\n", rtrim($unified, "\n")) as $line) {
            if ($line === '' || str_starts_with($line, '--- ') || str_starts_with($line, '+++ ')) {
                continue;
            }
            $out[] = str_starts_with($line, '@@') ? ['@', '…'] : [$line[0], substr($line, 1)];
        }

        return $out;
    }
}
