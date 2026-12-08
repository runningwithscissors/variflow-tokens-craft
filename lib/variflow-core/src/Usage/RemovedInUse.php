<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Usage;

use BisonDigital\Variflow\Core\Model\Reference;
use BisonDigital\Variflow\Core\Model\TokenSet;

/**
 * References that content still uses but the token set no longer provides: a token that
 * neither exists nor resolves through renames, a scheme that doesn't exist, a component
 * variant ("button:outline", 1.3.0) whose group or variant is gone, or a motion preset
 * ("motion:rise", 1.5.0) the file no longer has.
 *
 * The one rule behind the validator's removed_in_use and the differ's blocking list, so the two
 * can never disagree.
 */
final class RemovedInUse
{
    /**
     * @return list<array{reference: string, count: int}> sorted by reference
     */
    public static function find(TokenSet $set, UsageProvider $usage): array
    {
        $counts = $usage->directCounts();
        ksort($counts, SORT_STRING);
        $out = [];
        foreach ($counts as $reference => $count) {
            if (! is_int($count) || $count < 1) {
                continue;
            }
            try {
                $ref = Reference::parse((string) $reference);
            } catch (\InvalidArgumentException) {
                continue; // malformed strings aren't the token file's fault
            }
            $missing = match (true) {
                $ref->isScheme => $set->scheme($ref->name) === null,
                $ref->isVariant => $set->variant($ref->name) === null,
                $ref->isMotion => ! $set->hasMotionPreset($ref->name),
                default => ! $set->resolvesToToken($ref->name),
            };
            if ($missing) {
                $out[] = ['reference' => $ref->toString(), 'count' => $count];
            }
        }

        return $out;
    }
}
