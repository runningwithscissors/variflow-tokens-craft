<?php

namespace BisonDigital\Variflow\Craft\twig;

/**
 * vfText()'s formatting, without Twig: EE's language strings are trusted HTML with sprintf
 * placeholders; each argument is escaped unless it's already markup (Twig's Markup, or any
 * Stringable the caller marks with $isMarkup).
 */
final class TextFormat
{
    /**
     * @param list<mixed>                 $args
     * @param \Closure(mixed): bool|null  $isMarkup default: an instance of Twig\Markup
     */
    public static function format(string $text, array $args, ?\Closure $isMarkup = null): string
    {
        if ($args === []) {
            return $text;
        }
        $isMarkup ??= static fn (mixed $a): bool => $a instanceof \Twig\Markup;
        $safe = array_map(static fn ($a) => $isMarkup($a) ? (string) $a : (is_int($a) || is_float($a) ? $a : htmlspecialchars((string) $a, ENT_QUOTES)), $args);
        try {
            return vsprintf($text, $safe);
        } catch (\ValueError|\ArgumentCountError) {
            return $text;
        }
    }
}
