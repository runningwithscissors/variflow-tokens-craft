<?php

namespace BisonDigital\Variflow\Craft\stores;

use BisonDigital\Variflow\Platform\Site\SettingsStore;
use Craft;
use craft\db\Query;

/** {{%variflow_settings}}: per-site key/value, as the EE add-on's variflow_settings. */
final class DbSettingsStore implements SettingsStore
{
    public const TABLE = '{{%variflow_settings}}';

    public function get(int $siteId, string $key): ?string
    {
        $value = (new Query())->select('settingValue')->from(self::TABLE)->where(['siteId' => $siteId, 'settingKey' => $key])->scalar();

        return $value === false || $value === null ? null : (string) $value;
    }

    public function set(int $siteId, string $key, string $value): void
    {
        Craft::$app->getDb()->createCommand()->upsert(self::TABLE, ['siteId' => $siteId, 'settingKey' => $key, 'settingValue' => $value], ['settingValue' => $value], [], false)->execute();
    }

    /**
     * The CP settings for one site, keyed without the "cp_" prefix (none are written until C3).
     *
     * @param list<string> $keys
     * @return array<string, string>
     */
    public function cpSettings(int $siteId, array $keys): array
    {
        try {
            $rows = (new Query())->select(['settingKey', 'settingValue'])->from(self::TABLE)
                ->where(['siteId' => $siteId, 'settingKey' => array_map(fn ($k) => 'cp_' . $k, $keys)])
                ->pairs();
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $key => $value) {
            $out[substr((string) $key, 3)] = (string) $value;
        }

        return $out;
    }
}
