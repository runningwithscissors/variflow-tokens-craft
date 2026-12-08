<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Compile;

/**
 * Compiles the applied rules of framework map plans into rules for the variflow.maps layer.
 * {token} values become var(); {token|rgb} becomes the token's rgb helper variable; literal
 * strings pass through. Rules keep their map order; declarations are sorted by name.
 */
final class MapCompiler
{
    /**
     * @param list<MapPlan>            $plans
     * @param callable(string): string $var token name => var() expression
     * @param callable(string): string $rgb token name => var() of its "r, g, b" helper
     * @return list<array{comment: string, selector: string, declarations: array<string, string>, layered: bool}>
     */
    public function compile(array $plans, callable $var, callable $rgb): array
    {
        $rules = [];
        foreach ($plans as $plan) {
            foreach ($plan->applied as $rule) {
                $declarations = [];
                foreach ($rule['set'] as $property => $value) {
                    $declarations[$property] = FrameworkMap::compileValue($value, $var, $rgb);
                }
                ksort($declarations, SORT_STRING);
                $rules[] = [
                    'comment' => trim($plan->map->name . ' ' . $plan->map->version),
                    'selector' => $rule['selector'],
                    'declarations' => $declarations,
                    'layered' => $plan->map->layered,
                ];
            }
        }

        return $rules;
    }
}
