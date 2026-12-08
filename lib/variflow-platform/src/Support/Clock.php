<?php

namespace BisonDigital\Variflow\Platform\Support;

interface Clock
{
    public function now(): \DateTimeImmutable;
}
