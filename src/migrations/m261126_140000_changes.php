<?php

namespace BisonDigital\Variflow\Craft\migrations;

use craft\db\Migration;

/** 0.3.0 (Phase C4a): renames, deprecations and remaps, for sites on 0.2.0. */
class m261126_140000_changes extends Migration
{
    public function safeUp(): bool
    {
        Install::createChanges($this);

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists('{{%variflow_rewrite_cells}}');
        $this->dropTableIfExists('{{%variflow_rewrites}}');

        return true;
    }
}
