<?php

namespace BisonDigital\Variflow\Platform\Site;

/** variflow_settings: per-site key/value. */
interface SettingsStore
{
    public function get(int $siteId, string $key): ?string;

    public function set(int $siteId, string $key, string $value): void;
}
