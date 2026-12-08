<?php

namespace BisonDigital\Variflow\Craft\migrations;

use craft\db\Migration;

/** 0.4.0 (Phase C4b): field conversions, for sites on 0.3.0. */
class m261126_160000_conversions extends Migration
{
    public function safeUp(): bool
    {
        Install::createConversions($this);

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists('{{%variflow_conversion_cells}}');
        $this->dropTableIfExists('{{%variflow_conversions}}');

        return true;
    }
}
