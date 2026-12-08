<?php

namespace BisonDigital\Variflow\Craft\twig;

use Craft;
use Twig\Extension\AbstractExtension;
use Twig\Markup;
use Twig\TwigFunction;

/**
 * Twig helpers for the CP pages only (registered on CP requests). The strings come from the EE
 * add-on's language file (tools/craft-lang.php), which is trusted HTML with sprintf placeholders,
 * as EE's lang() uses them.
 *
 *   {{ vfText('variflow_cp_build_n', build.id) }}
 */
final class CpExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('vfText', [self::class, 'text'], ['is_safe' => ['html']]),
            // Arguments that are HTML: vfCode('a.b') is <code>a.b</code>; vfHtml() trusts its string.
            new TwigFunction('vfCode', static fn (mixed $text): Markup => new Markup('<code>' . htmlspecialchars((string) $text, ENT_QUOTES) . '</code>', 'UTF-8')),
            new TwigFunction('vfHtml', static fn (mixed $html): Markup => new Markup((string) $html, 'UTF-8')),
        ];
    }

    /** A CP string, formatted. Each argument is escaped unless it's already Markup. */
    public static function text(string $key, mixed ...$args): string
    {
        return TextFormat::format(Craft::t('variflow', $key), $args);
    }
}
