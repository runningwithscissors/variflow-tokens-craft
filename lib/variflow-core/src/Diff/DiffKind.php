<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Diff;

/** Entry kinds, in the order entries are listed. */
enum DiffKind: string
{
    case Removed = 'removed';
    case Renamed = 'renamed';
    case Added = 'added';
    case Changed = 'changed';
    case AliasTarget = 'aliasTarget';
    case Deprecated = 'deprecated';
    case Undeprecated = 'undeprecated';
    case SchemeAdded = 'schemeAdded';
    case SchemeRemoved = 'schemeRemoved';
    case SchemeChanged = 'schemeChanged';

    public function rank(): int
    {
        return array_search($this, self::cases(), true);
    }

    public function isScheme(): bool
    {
        return in_array($this, [self::SchemeAdded, self::SchemeRemoved, self::SchemeChanged], true);
    }
}
