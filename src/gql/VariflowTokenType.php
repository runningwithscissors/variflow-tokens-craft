<?php

namespace BisonDigital\Variflow\Craft\gql;

use BisonDigital\Variflow\Craft\fields\TokenValue;
use craft\gql\GqlEntityRegistry;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;

/**
 * A Variflow Token field's value in GraphQL (Phase C5): the same output as in Twig, read from the
 * live build when queried.
 *
 *   myField { stored name label css value class handle state }
 *   myField { css(part: "font-size") value(part: "font-size") }   # a typography token's part
 */
final class VariflowTokenType
{
    public const NAME = 'VariflowToken';

    public static function get(): ObjectType
    {
        return GqlEntityRegistry::getOrCreate(self::NAME, static fn () => new ObjectType([
            'name' => self::NAME,
            'description' => 'A Variflow Tokens reference and its output in the live build.',
            'fields' => static fn () => [
                'stored' => ['type' => Type::string(), 'description' => 'The stored reference ("color.surface.raised", "scheme:dark", "button:outline"); empty when the field default applies.', 'resolve' => static fn (TokenValue $v) => $v->stored],
                'name' => ['type' => Type::string(), 'description' => 'The reference that applies (the stored one, or the field default).', 'resolve' => static fn (TokenValue $v) => $v->getName()],
                'label' => ['type' => Type::string(), 'description' => 'Its label.', 'resolve' => static fn (TokenValue $v) => $v->getLabel()],
                'css' => [
                    'type' => Type::string(),
                    'description' => 'The default output: var(--…), data-vf-scheme="…", or the variant value.',
                    'args' => ['part' => ['type' => Type::string(), 'description' => 'For typography tokens: font-size, font-family, font-weight, line-height or letter-spacing.']],
                    'resolve' => static fn (TokenValue $v, array $args) => (string) $v->render(isset($args['part']) ? ['part' => $args['part']] : []),
                ],
                'value' => [
                    'type' => Type::string(),
                    'description' => 'The resolved value (#ffffff, 1rem…).',
                    'args' => ['part' => ['type' => Type::string()]],
                    'resolve' => static fn (TokenValue $v, array $args) => (string) $v->getValue(isset($args['part']) ? ['part' => $args['part']] : []),
                ],
                'class' => ['type' => Type::string(), 'description' => 'Scheme fields: the scheme class (vf-scheme-dark).', 'resolve' => static fn (TokenValue $v) => $v->getClass()],
                'handle' => ['type' => Type::string(), 'description' => 'Scheme and variant fields: the scheme or variant name.', 'resolve' => static fn (TokenValue $v) => $v->getHandle()],
                'state' => ['type' => Type::string(), 'description' => 'default, selected, deprecated or unresolved.', 'resolve' => static fn (TokenValue $v) => $v->getState()],
            ],
        ]));
    }
}
