<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Model;

/**
 * Which file a token or setting came from. Assets is the add-on's assets file (1.4.0): the
 * file the control panel's Assets page writes, layered over the site file, holding assets only.
 */
enum Origin: string
{
    case Base = 'base';
    case Site = 'site';
    case Assets = 'assets';
}
