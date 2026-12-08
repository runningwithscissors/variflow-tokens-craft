<?php

namespace BisonDigital\Variflow\Platform\Site;

/** The starter token file an init command writes: small, valid, and shaped like a real token file. */
final class StarterTokens
{
    /** $command: the CMS's init command, named in the file's description (EE: variflow:init; Craft: variflow/init). */
    public static function json(string $command = 'variflow:init'): string
    {
        $c = fn (string $hex) => ['$value' => $hex];
        $a = fn (string $ref) => ['$value' => '{' . $ref . '}'];
        $px = fn (int|float $v) => ['$value' => ['value' => $v, 'unit' => 'px']];
        $doc = [
            '$description' => 'Starter tokens from ' . $command . '. Replace these with your own.',
            'color' => [
                '$type' => 'color',
                'neutral' => ['0' => $c('#ffffff'), '100' => $c('#f2f2f0'), '600' => $c('#5c5f5a'), '900' => $c('#1d201c')],
                'brand' => ['300' => $c('#8db8a8'), '600' => $c('#2f5d50')],
                'surface' => ['default' => $a('color.neutral.0'), 'raised' => $a('color.neutral.100')],
                'text' => ['default' => $a('color.neutral.900'), 'muted' => $a('color.neutral.600')],
                'action' => ['primary' => $a('color.brand.600'), 'on-primary' => $a('color.neutral.0')],
            ],
            'space' => ['$type' => 'dimension', 'sm' => $px(8), 'md' => $px(16), 'lg' => $px(24)],
            'radius' => ['$type' => 'dimension', 'control' => $px(6)],
            'font' => ['family' => ['$type' => 'fontFamily', 'body' => ['$value' => ['system-ui', 'sans-serif']]]],
            '$extensions' => ['variflow' => [
                'defaultScheme' => 'light',
                'schemes' => [
                    'light' => ['label' => 'Light', 'overrides' => (object) []],
                    'dark' => ['label' => 'Dark', 'overrides' => [
                        'color.surface.default' => '{color.neutral.900}',
                        'color.surface.raised' => '{color.neutral.600}',
                        'color.text.default' => '{color.neutral.0}',
                        'color.text.muted' => '{color.neutral.100}',
                        'color.action.primary' => '{color.brand.300}',
                        'color.action.on-primary' => '{color.neutral.900}',
                    ]],
                ],
                'contrastPairs' => [
                    ['fg' => 'color.text.default', 'bg' => 'color.surface.default', 'rule' => 'text'],
                    ['fg' => 'color.action.on-primary', 'bg' => 'color.action.primary', 'rule' => 'text'],
                ],
            ]],
        ];

        return json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }
}
