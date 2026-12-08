<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model;

/**
 * Token name rules and CSS custom property names. Phase 2's compiler uses cssName() too,
 * so the collision check and the compiled CSS can never disagree.
 */
final class Naming
{
    public const SEGMENT_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_-]*$/';

    public const PREFIX_PATTERN = '/^[a-z][a-z0-9-]*$/';

    public static function isValidSegment(string $segment): bool
    {
        return preg_match(self::SEGMENT_PATTERN, $segment) === 1;
    }

    public static function isValidName(string $name): bool
    {
        if ($name === '') {
            return false;
        }
        foreach (explode('.', $name) as $segment) {
            if (! self::isValidSegment($segment)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    public static function segments(string $name): array
    {
        return explode('.', $name);
    }

    /**
     * "--{prefix}-{segments joined by '-', lowercased}".
     *
     * @throws \InvalidArgumentException when the prefix isn't a valid CSS identifier start
     */
    public static function cssName(string $token, string $prefix): string
    {
        if (preg_match(self::PREFIX_PATTERN, $prefix) !== 1) {
            throw new \InvalidArgumentException(sprintf('CSS prefix "%s" must match %s.', $prefix, self::PREFIX_PATTERN));
        }

        return '--' . $prefix . '-' . strtolower(implode('-', self::segments($token)));
    }

    /** Typography part => CSS sub-variable suffix. A typography token has no variable of its own. */
    public const TYPOGRAPHY_SUFFIXES = [
        'fontFamily' => '-font-family',
        'fontSize' => '-font-size',
        'fontWeight' => '-font-weight',
        'lineHeight' => '-line-height',
        'letterSpacing' => '-letter-spacing',
    ];

    public static function typographyVar(string $cssName, string $part): string
    {
        return $cssName . (self::TYPOGRAPHY_SUFFIXES[$part] ?? throw new \InvalidArgumentException(sprintf('Unknown typography part "%s".', $part)));
    }

    /**
     * Human label from the last two segments: "color.action.primary" → "Action primary".
     */
    public static function label(string $token): string
    {
        $segments = self::segments($token);
        $words = implode(' ', array_slice($segments, -2));
        $words = strtolower(trim((string) preg_replace('/[\s_-]+/', ' ', $words)));

        return ucfirst($words);
    }
}
