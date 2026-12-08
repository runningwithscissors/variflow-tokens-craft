<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model;

enum Tier: string
{
    case Primitive = 'primitive';
    case Semantic = 'semantic';
    case Component = 'component';
}
