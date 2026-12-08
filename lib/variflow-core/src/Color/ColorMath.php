<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Color;

use BisonDigital\Variflow\Core\Model\Value\Color;

/**
 * Colour conversion, CSS Color 5 color-mix(), WCAG luminance and contrast.
 *
 * Internally a colour is [r, g, b, alpha] in gamma-encoded sRGB (0–1, unclipped until output).
 * Supported spaces: srgb, srgb-linear, hsl, hwb, display-p3, oklab, oklch. Others return null.
 */
final class ColorMath
{
    public const SUPPORTED = ['srgb', 'srgb-linear', 'hsl', 'hwb', 'display-p3', 'oklab', 'oklch'];
    public const MIX_SPACES = ['oklch', 'oklab', 'srgb'];

    /** Chroma below this counts as achromatic: the hue is powerless. */
    private const ACHROMATIC = 1e-6;

    public static function supports(Color $color): bool
    {
        return in_array($color->colorSpace, self::SUPPORTED, true);
    }

    public static function black(): Color
    {
        return new Color('srgb', [0.0, 0.0, 0.0], 1.0, '#000000');
    }

    public static function white(): Color
    {
        return new Color('srgb', [1.0, 1.0, 1.0], 1.0, '#ffffff');
    }

    public static function transparent(): Color
    {
        return new Color('srgb', [0.0, 0.0, 0.0], 0.0);
    }

    /**
     * @return array{0: float, 1: float, 2: float, 3: float}|null gamma sRGB + alpha, unclipped
     */
    public static function toSrgba(Color $color): ?array
    {
        $c = array_map(fn ($v) => $v === 'none' ? 0.0 : (float) $v, $color->components);
        $rgb = match ($color->colorSpace) {
            'srgb' => $c,
            'srgb-linear' => array_map([self::class, 'gamma'], $c),
            'hsl' => self::hslToRgb($c[0], $c[1] / 100, $c[2] / 100),
            'hwb' => self::hwbToRgb($c[0], $c[1] / 100, $c[2] / 100),
            'display-p3' => array_map([self::class, 'gamma'], self::p3LinearToSrgbLinear(array_map([self::class, 'linear'], $c))),
            'oklab' => array_map([self::class, 'gamma'], self::oklabToLinear($c)),
            'oklch' => array_map([self::class, 'gamma'], self::oklabToLinear(self::lchToLab($c))),
            default => null,
        };

        return $rgb === null ? null : [$rgb[0], $rgb[1], $rgb[2], $color->alpha];
    }

    /**
     * An sRGB Color from [r, g, b, a], clipped to the sRGB gamut.
     *
     * @param array{0: float, 1: float, 2: float, 3: float} $rgba
     */
    public static function fromSrgba(array $rgba): Color
    {
        $rgb = array_map(fn ($v) => round(max(0.0, min(1.0, $v)), 6), array_slice($rgba, 0, 3));
        $alpha = round(max(0.0, min(1.0, $rgba[3])), 6);

        return new Color('srgb', $rgb, $alpha, self::hex($rgb));
    }

    /** "#rrggbb" for clipped sRGB components. @param list<float> $rgb */
    public static function hex(array $rgb): string
    {
        return '#' . implode('', array_map(fn ($v) => sprintf('%02x', (int) round(max(0.0, min(1.0, $v)) * 255)), $rgb));
    }

    /**
     * CSS Color 5 color-mix(in $space, $a, $b <amountOfB × 100>%), clipped to sRGB.
     * Premultiplied alpha; in oklch, shorter-arc hue and a powerless hue takes the other's.
     */
    public static function mix(Color $a, Color $b, float $amountOfB, string $space = 'oklch'): ?Color
    {
        if (! in_array($space, self::MIX_SPACES, true)) {
            return null;
        }
        $ca = self::toSpace($a, $space);
        $cb = self::toSpace($b, $space);
        if ($ca === null || $cb === null) {
            return null;
        }

        $p2 = max(0.0, min(1.0, $amountOfB));
        $p1 = 1 - $p2;
        $alpha = $ca['alpha'] * $p1 + $cb['alpha'] * $p2;

        if ($space === 'oklch') {
            [$h1, $h2] = self::hues($ca['c'][2], $cb['c'][2]);
            $l = self::premul($ca['c'][0], $cb['c'][0], $ca['alpha'], $cb['alpha'], $p1, $p2, $alpha);
            $c = self::premul($ca['c'][1], $cb['c'][1], $ca['alpha'], $cb['alpha'], $p1, $p2, $alpha);
            $h = $h1 === null ? 0.0 : fmod($h1 * $p1 + $h2 * $p2 + 360, 360);
            $rgb = array_map([self::class, 'gamma'], self::oklabToLinear(self::lchToLab([$l, $c, $h])));
        } else {
            $mixed = [];
            for ($i = 0; $i < 3; $i++) {
                $mixed[] = self::premul($ca['c'][$i], $cb['c'][$i], $ca['alpha'], $cb['alpha'], $p1, $p2, $alpha);
            }
            $rgb = $space === 'oklab' ? array_map([self::class, 'gamma'], self::oklabToLinear($mixed)) : $mixed;
        }

        return self::fromSrgba([$rgb[0], $rgb[1], $rgb[2], $alpha]);
    }

    /**
     * OKLCH components for display: [L 0–1, C, H in degrees or null when achromatic, alpha].
     *
     * @return array{0: float, 1: float, 2: float|null, 3: float}|null
     */
    public static function toOklch(Color $color): ?array
    {
        $c = self::toSpace($color, 'oklch');

        return $c === null ? null : [$c['c'][0], $c['c'][1], $c['c'][2], $c['alpha']];
    }

    /**
     * How far apart two colours look: the Euclidean distance in OKLab, × 100 (so 1 is about the
     * smallest difference anyone notices side by side). A translucent colour is composited over
     * white first, as an editor sees it on a page. Null when either colour space isn't supported.
     */
    public static function deltaEOk(Color $a, Color $b): ?float
    {
        $labA = self::opaqueOklab($a);
        $labB = self::opaqueOklab($b);
        if ($labA === null || $labB === null) {
            return null;
        }

        return sqrt(($labA[0] - $labB[0]) ** 2 + ($labA[1] - $labB[1]) ** 2 + ($labA[2] - $labB[2]) ** 2) * 100;
    }

    /** @return array{0: float, 1: float, 2: float}|null */
    private static function opaqueOklab(Color $color): ?array
    {
        $rgba = self::toSrgba($color);
        if ($rgba === null) {
            return null;
        }
        if ($rgba[3] < 1) {
            $rgba = self::compositeOver($rgba, [1.0, 1.0, 1.0, 1.0]);
        }

        return self::linearToOklab(array_map([self::class, 'linear'], array_slice($rgba, 0, 3)));
    }

    /** WCAG 2.x relative luminance of an opaque, clipped sRGB colour. @param array{0: float, 1: float, 2: float} $rgb */
    public static function luminance(array $rgb): float
    {
        [$r, $g, $b] = array_map(fn ($v) => self::linear(max(0.0, min(1.0, $v))), array_slice($rgb, 0, 3));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    /** WCAG 2.x contrast ratio of two opaque colours, unrounded. */
    public static function contrastRatio(array $fg, array $bg): float
    {
        $l1 = self::luminance($fg);
        $l2 = self::luminance($bg);
        [$hi, $lo] = $l1 >= $l2 ? [$l1, $l2] : [$l2, $l1];

        return ($hi + 0.05) / ($lo + 0.05);
    }

    /**
     * Composite $fg over an opaque-or-not $bg (source-over).
     *
     * @param array{0: float, 1: float, 2: float, 3: float} $fg
     * @param array{0: float, 1: float, 2: float, 3: float} $bg
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    public static function compositeOver(array $fg, array $bg): array
    {
        $a = $fg[3] + $bg[3] * (1 - $fg[3]);
        if ($a <= 0) {
            return [0.0, 0.0, 0.0, 0.0];
        }
        $out = [];
        for ($i = 0; $i < 3; $i++) {
            $out[] = ($fg[$i] * $fg[3] + $bg[$i] * $bg[3] * (1 - $fg[3])) / $a;
        }
        $out[] = $a;

        return $out;
    }

    // -- conversions -----------------------------------------------------------------------

    /**
     * Components in the interpolation space, plus alpha. A null hue means missing/powerless.
     *
     * @return array{c: array{0: float, 1: float, 2: float|null}, alpha: float}|null
     */
    private static function toSpace(Color $color, string $space): ?array
    {
        if ($space === 'oklch' && $color->colorSpace === 'oklch') {
            $c = $color->components;
            $chroma = $c[1] === 'none' ? 0.0 : (float) $c[1];
            $hue = ($c[2] === 'none' || $chroma < self::ACHROMATIC) ? null : (float) $c[2];

            return ['c' => [$c[0] === 'none' ? 0.0 : (float) $c[0], $chroma, $hue], 'alpha' => $color->alpha];
        }

        $rgba = self::toSrgba($color);
        if ($rgba === null) {
            return null;
        }
        if ($space === 'srgb') {
            return ['c' => [$rgba[0], $rgba[1], $rgba[2]], 'alpha' => $rgba[3]];
        }
        $lab = self::linearToOklab(array_map([self::class, 'linear'], array_slice($rgba, 0, 3)));
        if ($space === 'oklab') {
            return ['c' => $lab, 'alpha' => $rgba[3]];
        }
        $chroma = sqrt($lab[1] ** 2 + $lab[2] ** 2);
        $hue = $chroma < self::ACHROMATIC ? null : fmod(rad2deg(atan2($lab[2], $lab[1])) + 360, 360);

        return ['c' => [$lab[0], $chroma, $hue], 'alpha' => $rgba[3]];
    }

    /** @return array{0: float|null, 1: float|null} hues fixed up for shorter-arc interpolation */
    private static function hues(?float $h1, ?float $h2): array
    {
        if ($h1 === null && $h2 === null) {
            return [null, null];
        }
        $h1 ??= $h2;
        $h2 ??= $h1;
        $diff = $h2 - $h1;
        if ($diff > 180) {
            $h1 += 360;
        } elseif ($diff < -180) {
            $h2 += 360;
        }

        return [$h1, $h2];
    }

    private static function premul(float $v1, float $v2, float $a1, float $a2, float $p1, float $p2, float $alpha): float
    {
        if ($alpha <= 0) {
            return $v1 * $p1 + $v2 * $p2;
        }

        return ($v1 * $a1 * $p1 + $v2 * $a2 * $p2) / $alpha;
    }

    private static function linear(float $c): float
    {
        $abs = abs($c);
        $v = $abs <= 0.04045 ? $abs / 12.92 : (($abs + 0.055) / 1.055) ** 2.4;

        return $c < 0 ? -$v : $v;
    }

    private static function gamma(float $c): float
    {
        $abs = abs($c);
        $v = $abs <= 0.0031308 ? $abs * 12.92 : 1.055 * $abs ** (1 / 2.4) - 0.055;

        return $c < 0 ? -$v : $v;
    }

    /** @return list<float> */
    private static function hslToRgb(float $h, float $s, float $l): array
    {
        $h = fmod(fmod($h, 360) + 360, 360);
        $f = function (int $n) use ($h, $s, $l): float {
            $k = fmod($n + $h / 30, 12);
            $a = $s * min($l, 1 - $l);

            return $l - $a * max(-1, min($k - 3, 9 - $k, 1));
        };

        return [$f(0), $f(8), $f(4)];
    }

    /** @return list<float> */
    private static function hwbToRgb(float $h, float $w, float $b): array
    {
        if ($w + $b >= 1) {
            $gray = $w / ($w + $b);

            return [$gray, $gray, $gray];
        }
        $rgb = self::hslToRgb($h, 1, 0.5);

        return array_map(fn ($c) => $c * (1 - $w - $b) + $w, $rgb);
    }

    /** @param list<float> $c @return list<float> */
    private static function p3LinearToSrgbLinear(array $c): array
    {
        $x = 0.4865709486482162 * $c[0] + 0.26566769316909306 * $c[1] + 0.1982172852343625 * $c[2];
        $y = 0.2289745640697488 * $c[0] + 0.6917385218365064 * $c[1] + 0.079286914093745 * $c[2];
        $z = 0.0 * $c[0] + 0.04511338185890264 * $c[1] + 1.043944368900976 * $c[2];

        return [
            3.2409699419045226 * $x - 1.537383177570094 * $y - 0.4986107602930034 * $z,
            -0.9692436362808796 * $x + 1.8759675015077202 * $y + 0.04155505740717559 * $z,
            0.05563007969699366 * $x - 0.20397695888897652 * $y + 1.0569715142428786 * $z,
        ];
    }

    /** @param list<float> $rgb linear sRGB @return array{0: float, 1: float, 2: float} */
    private static function linearToOklab(array $rgb): array
    {
        [$r, $g, $b] = $rgb;
        $l = self::cbrt(0.4122214708 * $r + 0.5363325363 * $g + 0.0514459929 * $b);
        $m = self::cbrt(0.2119034982 * $r + 0.6806995451 * $g + 0.1073969566 * $b);
        $s = self::cbrt(0.0883024619 * $r + 0.2817188376 * $g + 0.6299787005 * $b);

        return [
            0.2104542553 * $l + 0.7936177850 * $m - 0.0040720468 * $s,
            1.9779984951 * $l - 2.4285922050 * $m + 0.4505937099 * $s,
            0.0259040371 * $l + 0.7827717662 * $m - 0.8086757660 * $s,
        ];
    }

    /** @param list<float> $lab @return list<float> linear sRGB */
    private static function oklabToLinear(array $lab): array
    {
        [$L, $a, $b] = $lab;
        $l = ($L + 0.3963377774 * $a + 0.2158037573 * $b) ** 3;
        $m = ($L - 0.1055613458 * $a - 0.0638541728 * $b) ** 3;
        $s = ($L - 0.0894841775 * $a - 1.2914855480 * $b) ** 3;

        return [
            4.0767416621 * $l - 3.3077115913 * $m + 0.2309699292 * $s,
            -1.2684380046 * $l + 2.6097574011 * $m - 0.3413193965 * $s,
            -0.0041960863 * $l - 0.7034186147 * $m + 1.7076147010 * $s,
        ];
    }

    /** @param list<float> $lch @return list<float> */
    private static function lchToLab(array $lch): array
    {
        $h = deg2rad($lch[2]);

        return [$lch[0], $lch[1] * cos($h), $lch[1] * sin($h)];
    }

    private static function cbrt(float $v): float
    {
        return $v < 0 ? -((-$v) ** (1 / 3)) : $v ** (1 / 3);
    }
}
