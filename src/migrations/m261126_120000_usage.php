<?php

namespace BisonDigital\Variflow\Craft\migrations;

use craft\db\Migration;

/** 0.2.0 (Phase C2): the usage index, for sites that installed 0.1.0. */
class m261126_120000_usage extends Migration
{
    public function safeUp(): bool
    {
        Install::createUsage($this);

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists('{{%variflow_usage}}');

        return true;
    }
}
