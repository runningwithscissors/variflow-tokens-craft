<?php

namespace BisonDigital\Variflow\Craft\services;

use BisonDigital\Variflow\Craft\convert\CraftConvertWriter;
use BisonDigital\Variflow\Craft\convert\CraftFieldCatalog;
use BisonDigital\Variflow\Craft\convert\CraftTypeSwitcher;
use BisonDigital\Variflow\Craft\Plugin;
use BisonDigital\Variflow\Craft\stores\DbConversionStore;
use BisonDigital\Variflow\Platform\Convert\ConversionRunner;
use BisonDigital\Variflow\Platform\Convert\ConvertService;
use BisonDigital\Variflow\Platform\Support\SystemClock;
use BisonDigital\Variflow\Platform\Usage\UsageWriter;
use craft\base\Component;

/**
 * Conversions ($plugin->conversions, Phase C4b): the platform's ConvertService over Craft's
 * fields, content and tables. Converting and undoing switch a field's type, a project config
 * change, so both are refused when admin changes are off; reviews and dry runs always work.
 */
class Conversions extends Component
{
    /** Cells the CP converts in one request; more go to the command line. */
    public const CP_LIMIT = 300;

    private ?ConvertService $service = null;

    public function service(): ConvertService
    {
        if ($this->service === null) {
            $usage = Plugin::getInstance()->usage;
            $writer = new CraftConvertWriter();
            $store = new DbConversionStore();
            $runner = new ConversionRunner($writer, $store, new CraftTypeSwitcher(), new UsageWriter($usage->store(), new SystemClock(), $usage->sources()), new SystemClock());
            // About 30 ms a cell through the element API (5,000 cells: 159 s), so the CP runs up to
            // CP_LIMIT inline (~10 s) and shows the command for anything bigger.
            $this->service = new ConvertService(new CraftFieldCatalog(), $writer, $store, $runner, 'variflow/convert', self::CP_LIMIT);
        }

        return $this->service;
    }

    /** Whether converting (and undoing) is allowed here: admin changes on. */
    public function allowed(): bool
    {
        return CraftTypeSwitcher::allowed();
    }

    public function refusedMessage(): string
    {
        return CraftTypeSwitcher::REFUSED;
    }
}
