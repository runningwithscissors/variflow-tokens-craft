<?php

namespace BisonDigital\Variflow\Platform\Import;

use BisonDigital\Variflow\Core\Import\Modes\Extras;
use BisonDigital\Variflow\Core\Import\Modes\Inference\InferenceOptions;
use BisonDigital\Variflow\Core\Import\Modes\ModeOptions;
use BisonDigital\Variflow\Core\Import\Modes\ModeReview;
use BisonDigital\Variflow\Core\Import\Modes\UnreadableExport;
use BisonDigital\Variflow\Core\Variflow;
use BisonDigital\Variflow\Platform\Support\Quiet;

/**
 * Import a design system (Phase 8f): a Figma or Tokens Studio export (or a DTCG resolver
 * document) becomes a draft token file whose schemes are the export's modes.
 *
 * Reads files from paths (variflow:import:tokens) or from uploads, a zip of a folder included
 * (the CP), with the CSS import's limits: 1 MB a file and 2 MB in all from the CP, .json only,
 * never the live token file. An optional Variflow extras file (Core\Import\Modes\Extras) adds what
 * the export can't carry. Writes nothing but the CP's saved draft (saveDraft); the command
 * writes its own.
 * EE-independent, so it's unit-tested.
 */
final class TokensImportService
{
    public const MAX_FILE_BYTES = ImportService::MAX_BYTES;
    public const MAX_TOTAL_BYTES = 2 * 1048576;
    public const MAX_FILES = 200;

    public function __construct(private readonly Variflow $core)
    {
    }

    /**
     * Files and folders named on the command line. A folder is read recursively; paths are kept
     * relative to the folder, or to the files' common folder, since Figma's collections are told
     * apart by folder. No size limit on the command line.
     *
     * @param list<string> $paths
     * @return array<string, string> relative path => JSON
     * @throws ImportRefused
     */
    public function readPaths(array $paths): array
    {
        if ($paths === []) {
            throw new ImportRefused('Name the exported files or folder to import.');
        }
        $found = [];
        foreach ($paths as $path) {
            $real = realpath($path);
            if ($real === false) {
                throw new ImportRefused(sprintf('%s doesn\'t exist.', $path));
            }
            if (is_dir($real)) {
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($real, \FilesystemIterator::SKIP_DOTS));
                $inFolder = [];
                foreach ($it as $file) {
                    $relative = substr($file->getPathname(), strlen($real) + 1);
                    if ($file->isFile() && self::wanted($relative)) {
                        $inFolder[$relative] = $file->getPathname();
                    }
                }
                if ($inFolder === []) {
                    throw new ImportRefused(sprintf('%s has no .json files.', $path));
                }
                ksort($inFolder);
                foreach ($inFolder as $relative => $full) {
                    $found[(count($paths) > 1 ? basename($real) . '/' : '') . $relative] = $full;
                }
                continue;
            }
            if (strtolower(pathinfo($real, PATHINFO_EXTENSION)) !== 'json') {
                throw new ImportRefused(sprintf('%s isn\'t a .json file.', $path));
            }
            $found[$real] = $real;
        }

        // Loose files: relative to their common folder.
        $loose = array_filter(array_keys($found), fn ($k) => str_starts_with($k, '/'));
        $common = $loose === [] ? '' : self::commonDir(array_values($loose));
        $files = [];
        foreach ($found as $key => $full) {
            $json = file_get_contents($full);
            if ($json === false) {
                throw new ImportRefused(sprintf('%s can\'t be read.', $full));
            }
            $files[str_starts_with($key, '/') ? substr($key, strlen($common)) : $key] = $json;
        }
        if (count($files) > self::MAX_FILES) {
            throw new ImportRefused(sprintf('That\'s %d files; an import takes up to %d.', count($files), self::MAX_FILES));
        }

        return $files;
    }

    /**
     * Uploaded files: .json, or .zip of a folder. Same limits as the CSS import's (1 MB a file),
     * and 2 MB in all after unzipping.
     *
     * @param list<array{name: string, tmp_name: string, size: int, error: int}> $uploads
     * @return array<string, string> relative path => JSON
     * @throws ImportRefused
     */
    public function readUploads(array $uploads): array
    {
        $files = [];
        foreach ($uploads as $upload) {
            if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE || ($upload['name'] ?? '') === '') {
                continue;
            }
            $name = basename(str_replace('\\', '/', (string) $upload['name']));
            if ($upload['error'] !== UPLOAD_ERR_OK) {
                throw new ImportRefused(in_array($upload['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                    ? sprintf('%s is larger than this server accepts. Import it with variflow:import:tokens instead.', $name)
                    : sprintf('%s didn\'t upload. Try again.', $name));
            }
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if ($ext === 'zip') {
                foreach ($this->unzip($upload['tmp_name'], $name) as $path => $json) {
                    $files[$path] = $json;
                }
                continue;
            }
            if ($ext !== 'json') {
                throw new ImportRefused(sprintf('%s isn\'t a .json or .zip file.', $name));
            }
            if ((int) $upload['size'] > self::MAX_FILE_BYTES || (int) filesize($upload['tmp_name']) > self::MAX_FILE_BYTES) {
                throw new ImportRefused(sprintf('%s is larger than 1 MB. Import it with variflow:import:tokens instead.', $name));
            }
            $json = file_get_contents($upload['tmp_name']);
            if ($json === false) {
                throw new ImportRefused(sprintf('%s can\'t be read.', $name));
            }
            if (isset($files[$name])) {
                throw new ImportRefused(sprintf('Two files are called %s. Zip the folder instead, so each keeps its place.', $name));
            }
            $files[$name] = $json;
        }

        return $this->check($files);
    }

    /**
     * Files carried between CP steps, checked again as if just uploaded.
     *
     * @param array<string, string> $files
     * @return array<string, string>
     * @throws ImportRefused
     */
    public function check(array $files): array
    {
        if ($files === []) {
            throw new ImportRefused('Choose the exported .json files, or a .zip of the export folder.');
        }
        if (count($files) > self::MAX_FILES) {
            throw new ImportRefused(sprintf('That\'s %d files; an import takes up to %d.', count($files), self::MAX_FILES));
        }
        $total = 0;
        foreach ($files as $path => $json) {
            if (! is_string($path) || ! is_string($json) || ! self::safePath($path) || ! str_ends_with(strtolower($path), '.json')) {
                throw new ImportRefused('Only .json files can be imported.');
            }
            if (strlen($json) > self::MAX_FILE_BYTES) {
                throw new ImportRefused(sprintf('%s is larger than 1 MB. Import it with variflow:import:tokens instead.', $path));
            }
            if (trim($json) === '') {
                throw new ImportRefused(sprintf('%s is empty.', $path));
            }
            $total += strlen($json);
        }
        if ($total > self::MAX_TOTAL_BYTES) {
            throw new ImportRefused('The files add up to more than 2 MB. Import them with variflow:import:tokens instead.');
        }

        return $files;
    }

    /**
     * The extras file named on the command line (--extras), read as a Variflow extras file.
     *
     * @throws ImportRefused
     */
    public function readExtrasPath(string $path): Extras
    {
        $real = realpath($path);
        if ($real === false || ! is_file($real)) {
            throw new ImportRefused(sprintf('%s doesn\'t exist.', $path));
        }
        $json = file_get_contents($real);
        if ($json === false) {
            throw new ImportRefused(sprintf('%s can\'t be read.', $path));
        }

        return $this->extras(basename($real), $json);
    }

    /**
     * The CP's optional extras upload: one .json file, 1 MB at most. Null when none was chosen.
     *
     * @param ?array{name: string, tmp_name: string, size: int, error: int} $upload
     * @return ?array{0: string, 1: string} file name, JSON
     * @throws ImportRefused
     */
    public function readExtrasUpload(?array $upload): ?array
    {
        if ($upload === null || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE || ($upload['name'] ?? '') === '') {
            return null;
        }
        $name = basename(str_replace('\\', '/', (string) $upload['name']));
        if ($upload['error'] !== UPLOAD_ERR_OK) {
            throw new ImportRefused(sprintf('%s didn\'t upload. Try again.', $name));
        }
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'json') {
            throw new ImportRefused(sprintf('%s isn\'t a .json file. The extras file is one .json file.', $name));
        }
        if ((int) $upload['size'] > self::MAX_FILE_BYTES || (int) filesize($upload['tmp_name']) > self::MAX_FILE_BYTES) {
            throw new ImportRefused(sprintf('%s is larger than 1 MB.', $name));
        }
        $json = file_get_contents($upload['tmp_name']);
        if ($json === false) {
            throw new ImportRefused(sprintf('%s can\'t be read.', $name));
        }
        $this->extras($name, $json);

        return [$name, $json];
    }

    /**
     * An extras file's JSON, checked.
     *
     * @throws ImportRefused
     */
    public function extras(string $name, string $json): Extras
    {
        if (strlen($json) > self::MAX_FILE_BYTES) {
            throw new ImportRefused(sprintf('%s is larger than 1 MB.', $name));
        }
        try {
            return Extras::fromJson($json, $name);
        } catch (UnreadableExport $e) {
            throw new ImportRefused($e->getMessage());
        }
    }

    /** The extras file packed for the CP's next step; '' for none. */
    public static function packExtras(?array $extras): string
    {
        return $extras === null ? '' : self::pack([$extras[0] => $extras[1]]);
    }

    /**
     * @return ?array{0: string, 1: string}
     * @throws ImportRefused
     */
    public function unpackExtras(string $packed): ?array
    {
        if (trim($packed) === '') {
            return null;
        }
        $files = $this->unpack($packed);
        $name = (string) array_key_first($files);
        $this->extras($name, $files[$name]);

        return [$name, $files[$name]];
    }

    /**
     * Saves the CP's draft as the command line does: never over the live token file, never over a
     * draft unless asked, and into the token file's folder, created (0775, with its parents) when
     * it doesn't exist yet.
     *
     * @return ?string null when saved, else why not: live, exists, folder or write
     */
    public static function saveDraft(string $json, string $path, string $tokensFile, bool $overwrite): ?string
    {
        if (realpath($path) !== false && realpath($path) === realpath($tokensFile)) {
            return 'live';
        }
        if (is_file($path) && ! $overwrite) {
            return 'exists';
        }
        if (! self::folder(dirname($path))) {
            return 'folder';
        }
        if (Quiet::run(fn () => file_put_contents($path, $json)) === false) {
            return 'write';
        }

        return null;
    }

    /**
     * "Use as the token file": renames a saved draft to the token file, for a site that has none
     * yet. Never replaces a token file, whoever asks; the CP's button and variflow:import:tokens
     * --use-as-token-file both come here. Renamed, not copied, so there's one file.
     *
     * @return ?string null when done, else why not: exists (there's a token file), missing (no
     *                 draft) or write
     */
    public static function useAsTokenFile(string $draft, string $tokensFile): ?string
    {
        if (file_exists($tokensFile) || is_link($tokensFile)) {
            return 'exists';
        }
        if (! is_file($draft)) {
            return 'missing';
        }
        // link() fails if a token file appeared since the check above, so nothing is replaced;
        // where hard links aren't allowed, rename() after one more check.
        if (Quiet::run(fn () => link($draft, $tokensFile))) {
            Quiet::run(fn () => unlink($draft));

            return null;
        }
        if (file_exists($tokensFile)) {
            return 'exists';
        }

        return Quiet::run(fn () => rename($draft, $tokensFile)) ? null : 'write';
    }

    /** Makes a draft's folder the way variflow:import:tokens does: 0775, parents included. */
    public static function folder(string $dir): bool
    {
        return is_dir($dir) || Quiet::run(fn () => mkdir($dir, 0775, true)) || is_dir($dir);
    }

    /**
     * @param array<string, string> $files
     * @param array<string, string> $modes file => "mode" or "group/mode"
     * @throws ImportRefused
     */
    public function review(array $files, ModeOptions $options, array $modes = []): ModeReview
    {
        try {
            return $this->core->importTokens($files, $options, $modes);
        } catch (UnreadableExport $e) {
            throw new ImportRefused($e->getMessage());
        }
    }

    /**
     * The review, with the CP choosing what the export leaves open (the first mode group, a mode
     * called Light or Default, else the first) so there's always a preview to change.
     *
     * @throws ImportRefused
     * @param array<string, string> $files
     * @param array{schemes_from: string, default: string, use: array<string, string>} $choices
     * @return array{0: ModeReview, 1: array{schemes_from: string, default: string, use: array<string, string>}}
     */
    public function settle(array $files, array $choices, InferenceOptions $inference = new InferenceOptions(), ?Extras $extras = null): array
    {
        for ($round = 0; $round < 4; $round++) {
            $review = $this->review($files, new ModeOptions($choices['default'] ?: null, $choices['schemes_from'] ?: null, $choices['use'], $inference, $extras));
            if ($review->ok()) {
                $choices['schemes_from'] = (string) $review->schemesFrom;
                $choices['default'] = (string) $review->default;
                foreach ($review->groups as $g) {
                    if ($g['role'] === 'fixed') {
                        $choices['use'][$g['name']] = (string) $g['using'];
                    }
                }

                return [$review, $choices];
            }
            $multi = array_values(array_filter($review->groups, fn ($g) => count($g['modes']) > 1));
            if ($review->question === 'schemes-from') {
                $choices['schemes_from'] = $multi[0]['name'] ?? '';
                $choices['use'] = [];
            } elseif ($review->question === 'default') {
                $group = array_values(array_filter($review->groups, fn ($g) => $g['name'] === $review->schemesFrom))[0] ?? ($multi[0] ?? null);
                $modes = $group['modes'] ?? [];
                $preferred = array_values(array_filter($modes, fn ($m) => preg_match('/^(light|default|base)\b/i', $m) === 1));
                $choices['default'] = $preferred[0] ?? ($modes[0] ?? '');
            } else {
                $choices['use'] = [];
            }
        }

        return [$review, $choices];
    }

    /**
     * The CP's inference choices: a switch per kind (y/n, EE's toggle) and a y/n per proposal,
     * keyed by InferenceOptions::key(). A kind that isn't posted is on; a proposal that isn't, ticked.
     *
     * @param mixed $kinds     kind => y|n
     * @param mixed $decisions key => y|n
     */
    public static function inferenceOptions(mixed $kinds, mixed $decisions): InferenceOptions
    {
        $kinds = is_array($kinds) ? $kinds : [];
        $on = fn (string $kind) => ! isset($kinds[$kind]) || ! in_array(strtolower((string) $kinds[$kind]), ['n', 'no', '0', 'off'], true);
        $reject = [];
        foreach (is_array($decisions) ? $decisions : [] as $key => $value) {
            if (is_string($key) && preg_match('/^k[0-9a-f]{12}$/', $key) === 1 && $value !== 'y') {
                $reject[] = $key;
            }
        }

        return new InferenceOptions($on(InferenceOptions::LABEL), $on(InferenceOptions::TIER), $on(InferenceOptions::PAIR), $on(InferenceOptions::DERIVE), $reject);
    }

    /** Files packed for the CP's next step (a hidden field): nothing about an import is stored. */
    public static function pack(array $files): string
    {
        $json = (string) json_encode($files, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return base64_encode(function_exists('gzdeflate') ? 'z' . gzdeflate($json, 6) : 'j' . $json);
    }

    /**
     * @return array<string, string>
     * @throws ImportRefused
     */
    public function unpack(string $packed): array
    {
        $raw = base64_decode($packed, true);
        if ($raw === false || $raw === '') {
            throw new ImportRefused('Choose the exported .json files, or a .zip of the export folder.');
        }
        $json = $raw[0] === 'z' && function_exists('gzinflate') ? @gzinflate(substr($raw, 1), self::MAX_TOTAL_BYTES + 65536) : substr($raw, 1);
        $files = is_string($json) ? json_decode($json, true) : null;
        if (! is_array($files)) {
            throw new ImportRefused('The upload couldn\'t be read back. Choose the files again.');
        }

        return $this->check($files);
    }

    /** @return array<string, string> */
    private function unzip(string $tmp, string $name): array
    {
        if (! class_exists(\ZipArchive::class)) {
            throw new ImportRefused('This server\'s PHP can\'t open zip files. Upload the .json files themselves, or use variflow:import:tokens.');
        }
        if ((int) filesize($tmp) > self::MAX_TOTAL_BYTES) {
            throw new ImportRefused(sprintf('%s is larger than 2 MB. Import the folder with variflow:import:tokens instead.', $name));
        }
        $zip = new \ZipArchive();
        if ($zip->open($tmp) !== true) {
            throw new ImportRefused(sprintf('%s isn\'t a zip file that can be opened.', $name));
        }
        $files = [];
        $total = 0;
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $path = is_array($stat) ? str_replace('\\', '/', (string) $stat['name']) : '';
                if ($path === '' || str_ends_with($path, '/')) {
                    continue;
                }
                if (! self::safePath($path)) {
                    throw new ImportRefused(sprintf('%s has a file outside its folder (%s).', $name, $path));
                }
                if (! self::wanted($path)) {
                    continue;
                }
                if (count($files) >= self::MAX_FILES) {
                    throw new ImportRefused(sprintf('%s holds more than %d .json files.', $name, self::MAX_FILES));
                }
                if ((int) $stat['size'] > self::MAX_FILE_BYTES) {
                    throw new ImportRefused(sprintf('%s in %s is larger than 1 MB. Import it with variflow:import:tokens instead.', $path, $name));
                }
                $total += (int) $stat['size'];
                if ($total > self::MAX_TOTAL_BYTES) {
                    throw new ImportRefused(sprintf('%s unzips to more than 2 MB. Import the folder with variflow:import:tokens instead.', $name));
                }
                $json = $zip->getFromIndex($i, self::MAX_FILE_BYTES + 1);
                if (! is_string($json) || strlen($json) > self::MAX_FILE_BYTES) {
                    throw new ImportRefused(sprintf('%s in %s can\'t be read.', $path, $name));
                }
                $files[$path] = $json;
            }
        } finally {
            $zip->close();
        }
        if ($files === []) {
            throw new ImportRefused(sprintf('%s has no .json files.', $name));
        }

        return $files;
    }

    /** A .json file that isn't hidden or macOS zip clutter. */
    private static function wanted(string $relative): bool
    {
        if (! str_ends_with(strtolower($relative), '.json')) {
            return false;
        }
        foreach (explode('/', str_replace('\\', '/', $relative)) as $part) {
            if ($part === '__MACOSX' || (str_starts_with($part, '.') && $part !== '.')) {
                return false;
            }
        }

        return true;
    }

    private static function safePath(string $path): bool
    {
        if ($path === '' || str_contains($path, "\0") || str_starts_with($path, '/') || preg_match('~^[A-Za-z]:~', $path) === 1) {
            return false;
        }

        return ! in_array('..', explode('/', str_replace('\\', '/', $path)), true);
    }

    /** @param list<string> $paths absolute file paths */
    private static function commonDir(array $paths): string
    {
        $dirs = array_map(fn ($p) => explode('/', dirname($p)), $paths);
        $common = array_shift($dirs);
        foreach ($dirs as $dir) {
            $n = 0;
            while ($n < count($common) && $n < count($dir) && $common[$n] === $dir[$n]) {
                $n++;
            }
            $common = array_slice($common, 0, $n);
        }

        return rtrim(implode('/', $common), '/') . '/';
    }
}
