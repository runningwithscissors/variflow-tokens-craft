<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model;

enum TokenType: string
{
    case Color = 'color';
    case Dimension = 'dimension';
    case FontFamily = 'fontFamily';
    case FontWeight = 'fontWeight';
    case Number = 'number';
    case Duration = 'duration';
    case Shadow = 'shadow';
    case Typography = 'typography';
    case CubicBezier = 'cubicBezier';
    case Transition = 'transition';
    case Unknown = 'unknown';

    /**
     * Map a DTCG $type string. Any type Variflow doesn't support maps to Unknown.
     */
    public static function fromDtcg(string $type): self
    {
        $case = self::tryFrom($type);

        return ($case === null || $case === self::Unknown) ? self::Unknown : $case;
    }
}
