<?php

namespace BisonDigital\Variflow\Platform\Convert;

use BisonDigital\Variflow\Platform\Field\FieldSettings;

/**
 * variflow:convert's options, read and checked without EE, plus the exit code for each outcome.
 *
 *   --settings=<json file>  the Tokens settings, as the field stores them ({"variflow_mode": "token", …})
 *   --map=<json file>       {"#FBFAF7": "color.surface.default", "#ff0000": "", "var(--x)": "keep"}
 *                           a token name, "" for the field default, or "keep" (with --keep-raw)
 */
final class ConvertOptions
{
    public const EXIT_OK = 0;
    public const EXIT_REFUSED = 1;
    public const EXIT_PROBLEM = 2;

    /**
     * @param array<string, string>|null $map stored value => map to (KEEP_RAW for "keep")
     */
    public function __construct(
        public readonly ?string $target = null,
        public readonly ?FieldSettings $settings = null,
        public readonly ?array $map = null,
        public readonly bool $acceptMedium = false,
        public readonly bool $keepRaw = false,
        public readonly bool $dryRun = false,
        public readonly bool $json = false,
        public readonly ?int $resume = null,
        public readonly bool $list = false,
        public readonly ?int $stopAfter = null,
        public readonly ?int $batch = null,
    ) {
    }

    /**
     * @param array<string, mixed>     $options  option name (no dashes) => value; flags are true
     * @param callable(string): ?string $read    reads a file, null when it can't
     * @throws \InvalidArgumentException with a message for the person running it
     */
    public static function parse(?string $argument, array $options, callable $read): self
    {
        $flag = fn (string $name) => ! empty($options[$name]);
        // EE's CLI gives an absent option as false or "", and a value-less one as true.
        $text = fn (string $name) => is_string($options[$name] ?? null) && trim($options[$name]) !== '' ? trim($options[$name]) : null;
        $int = function (string $name) use ($text): ?int {
            $v = $text($name);
            if ($v === null) {
                return null;
            }
            if (preg_match('/^[1-9][0-9]*$/', $v) !== 1) {
                throw new \InvalidArgumentException(sprintf('--%s takes a number, not "%s".', $name, $v));
            }

            return (int) $v;
        };

        if ($flag('list')) {
            return new self(list: true, json: $flag('json'));
        }
        $resume = $int('resume');
        $stopAfter = $int('stop-after');
        $batch = $int('batch');
        if ($resume !== null) {
            return new self(resume: $resume, json: $flag('json'), stopAfter: $stopAfter, batch: $batch);
        }

        $target = trim((string) $argument);
        if ($target === '') {
            throw new \InvalidArgumentException('Name the field to convert: variflow:convert <field short name>, or <grid field>:<column name> for a Grid column.');
        }
        if (preg_match('/^[A-Za-z0-9_-]+(:[A-Za-z0-9_-]+)?$/', $target) !== 1) {
            throw new \InvalidArgumentException(sprintf('"%s" isn\'t a field short name (or <grid field>:<column name>).', $target));
        }

        $settings = null;
        if ($text('settings') !== null) {
            $data = self::json($read, (string) $text('settings'), '--settings');
            $settings = FieldSettings::fromArray($data);
        }

        $map = null;
        $keepRaw = $flag('keep-raw');
        if ($text('map') !== null) {
            $map = [];
            foreach (self::json($read, (string) $text('map'), '--map') as $value => $to) {
                if (! is_string($to)) {
                    throw new \InvalidArgumentException(sprintf('--map: "%s" must map to a token name, "" or "keep".', $value));
                }
                $to = trim($to);
                if ($to === 'keep') {
                    if (! $keepRaw) {
                        throw new \InvalidArgumentException(sprintf('--map keeps "%s" as it is; that needs --keep-raw.', $value));
                    }
                    $to = ConversionPlan::KEEP_RAW;
                }
                $map[trim((string) $value)] = $to;
            }
        }

        return new self($target, $settings, $map, $flag('accept-medium'), $keepRaw, $flag('dry-run'), $flag('json'), null, false, $stopAfter, $batch);
    }

    /** --map as the review's decisions (row key => map to). @return array<string, string> */
    public function decisions(): array
    {
        $out = [];
        foreach ($this->map ?? [] as $value => $to) {
            $out[ConversionPlan::rowKey((string) $value)] = $to;
        }

        return $out;
    }

    public static function exitFor(ConvertRefused $refused): int
    {
        return $refused->reason === ConvertRefused::OTHER ? self::EXIT_PROBLEM : self::EXIT_REFUSED;
    }

    /** @return array<string, mixed> */
    private static function json(callable $read, string $path, string $option): array
    {
        $text = $read($path);
        if ($text === null) {
            throw new \InvalidArgumentException(sprintf('%s: can\'t read %s.', $option, $path));
        }
        $data = json_decode($text, true);
        if (! is_array($data) || array_is_list($data) && $data !== []) {
            throw new \InvalidArgumentException(sprintf('%s: %s isn\'t a JSON object.', $option, $path));
        }

        return $data;
    }
}
