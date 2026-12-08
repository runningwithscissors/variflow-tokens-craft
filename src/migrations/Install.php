<?php

namespace BisonDigital\Variflow\Craft\migrations;

use craft\db\Migration;
use craft\db\Table;

/**
 * Build records and per-site settings (C1), and the usage index (C2). The build lock is Craft's
 * mutex, so it has no table. Rewrites and conversions come with C4.
 *
 * Columns match the EE add-on's variflow_builds, variflow_settings and variflow_usage, named in
 * Craft's style (id, siteId, dateCreated), and siteId is a foreign key to Craft's sites.
 */
class Install extends Migration
{
    public const TABLES = ['{{%variflow_builds}}', '{{%variflow_settings}}', '{{%variflow_usage}}', '{{%variflow_rewrites}}', '{{%variflow_rewrite_cells}}', '{{%variflow_conversions}}', '{{%variflow_conversion_cells}}'];

    public function safeUp(): bool
    {
        if (! $this->db->tableExists('{{%variflow_builds}}')) {
            $this->createTable('{{%variflow_builds}}', [
                'id' => $this->primaryKey(),
                'siteId' => $this->integer()->notNull(),
                'fileHash' => $this->string(64)->notNull(),
                'status' => $this->string(16)->notNull(),
                'cssFile' => $this->string(255),
                'manifestFile' => $this->string(255),
                'reportJson' => $this->mediumText(),
                'diffJson' => $this->mediumText(),
                'triggeredBy' => $this->string(16)->notNull(),
                'dateCreated' => $this->dateTime()->notNull(),
            ]);
            $this->createIndex(null, '{{%variflow_builds}}', ['siteId', 'status']);
            $this->addForeignKey(null, '{{%variflow_builds}}', ['siteId'], Table::SITES, ['id'], 'CASCADE');
        }

        if (! $this->db->tableExists('{{%variflow_settings}}')) {
            $this->createTable('{{%variflow_settings}}', [
                'siteId' => $this->integer()->notNull(),
                'settingKey' => $this->string(64)->notNull(),
                'settingValue' => $this->text()->notNull(),
                'PRIMARY KEY([[siteId]], [[settingKey]])',
            ]);
            $this->addForeignKey(null, '{{%variflow_settings}}', ['siteId'], Table::SITES, ['id'], 'CASCADE');
        }

        self::createUsage($this);
        self::createChanges($this);
        self::createConversions($this);

        return true;
    }

    /**
     * {{%variflow_conversions}} and {{%variflow_conversion_cells}} (Phase C4b): field conversions
     * and the backup of every value they change, so Undo puts back the old type, settings and
     * values. EE's columns in Craft's style; a cell is an element's field at a layout element UID.
     */
    public static function createConversions(Migration $m): void
    {
        if (! $m->db->tableExists('{{%variflow_conversions}}')) {
            $m->createTable('{{%variflow_conversions}}', [
                'id' => $m->primaryKey(),
                'siteId' => $m->integer()->notNull(),
                'fieldId' => $m->integer()->notNull(),
                'target' => $m->string(191)->notNull(),
                'targetLabel' => $m->string(255)->notNull()->defaultValue(''),
                'fromType' => $m->string(255)->notNull(),
                'fromSettings' => $m->mediumText(),
                'toSettings' => $m->mediumText(),
                'mapping' => $m->mediumText(),
                'valueHash' => $m->char(64)->notNull(),
                'status' => $m->string(16)->notNull(),
                'counts' => $m->text(),
                'userId' => $m->integer()->notNull()->defaultValue(0),
                'note' => $m->text(),
                'dateCreated' => $m->dateTime()->notNull(),
                'dateUpdated' => $m->dateTime()->notNull(),
                'dateFinished' => $m->dateTime(),
                'dateUndone' => $m->dateTime(),
            ]);
            $m->createIndex(null, '{{%variflow_conversions}}', ['fieldId', 'status']);
            $m->addForeignKey(null, '{{%variflow_conversions}}', ['siteId'], Table::SITES, ['id'], 'CASCADE');
        }
        if (! $m->db->tableExists('{{%variflow_conversion_cells}}')) {
            $m->createTable('{{%variflow_conversion_cells}}', [
                'id' => $m->bigPrimaryKey(),
                'conversionId' => $m->integer()->notNull(),
                'entryId' => $m->integer()->notNull(),
                'fieldId' => $m->integer()->notNull(),
                'layoutElementUid' => $m->char(36),
                'oldValue' => $m->mediumText(),
                'newValue' => $m->mediumText(),
                'done' => $m->tinyInteger()->notNull()->defaultValue(0),
            ]);
            $m->createIndex(null, '{{%variflow_conversion_cells}}', ['conversionId', 'done', 'entryId']);
            $m->addForeignKey(null, '{{%variflow_conversion_cells}}', ['conversionId'], '{{%variflow_conversions}}', ['id'], 'CASCADE');
        }
    }

    /**
     * {{%variflow_rewrites}} (renames, deprecations and remaps, EE's variflow_rewrites) and
     * {{%variflow_rewrite_cells}} (values a change wrote outside Craft's own content, which Craft's
     * revisions don't hold; Undo restores them). Field settings aren't rewritten in Craft (they
     * live in project config), so EE's variflow_rewrite_settings has no counterpart.
     */
    public static function createChanges(Migration $m): void
    {
        if (! $m->db->tableExists('{{%variflow_rewrites}}')) {
            $m->createTable('{{%variflow_rewrites}}', [
                'id' => $m->primaryKey(),
                'siteId' => $m->integer()->notNull(),
                'kind' => $m->string(16)->notNull()->defaultValue('rename'),
                'fromRef' => $m->string(191)->notNull(),
                'toRef' => $m->string(191)->notNull()->defaultValue(''),
                'status' => $m->string(16)->notNull(),
                'rewriteData' => $m->boolean()->notNull()->defaultValue(false),
                'patchJson' => $m->mediumText(),
                'requestedBy' => $m->integer()->notNull()->defaultValue(0),
                'entriesAffected' => $m->integer()->notNull()->defaultValue(0),
                'referencesAffected' => $m->integer()->notNull()->defaultValue(0),
                'note' => $m->text(),
                'dateCreated' => $m->dateTime()->notNull(),
                'runAt' => $m->dateTime(),
            ]);
            $m->createIndex(null, '{{%variflow_rewrites}}', ['siteId', 'status']);
            $m->addForeignKey(null, '{{%variflow_rewrites}}', ['siteId'], Table::SITES, ['id'], 'CASCADE');
        }
        if (! $m->db->tableExists('{{%variflow_rewrite_cells}}')) {
            $m->createTable('{{%variflow_rewrite_cells}}', [
                'id' => $m->primaryKey(),
                'rewriteId' => $m->integer()->notNull(),
                'siteId' => $m->integer()->notNull(),
                'source' => $m->string(32)->notNull(),
                'itemId' => $m->string(191)->notNull()->defaultValue(''),
                'entryId' => $m->integer()->notNull()->defaultValue(0),
                'fieldId' => $m->integer()->notNull()->defaultValue(0),
                'fromRef' => $m->string(191)->notNull(),
                'toRef' => $m->string(191)->notNull()->defaultValue(''),
                'dateChanged' => $m->dateTime()->notNull(),
                'dateUndone' => $m->dateTime(),
            ]);
            $m->createIndex(null, '{{%variflow_rewrite_cells}}', ['rewriteId']);
            $m->addForeignKey(null, '{{%variflow_rewrite_cells}}', ['rewriteId'], '{{%variflow_rewrites}}', ['id'], 'CASCADE');
        }
    }

    /**
     * {{%variflow_usage}}: one row per stored reference (EE's variflow_usage). Craft's own content
     * is source "entries": entryId is the element (a nested Matrix entry is its own element),
     * ownerId its top-level owner, layoutElementUid the field's place in the layout (the content
     * JSON's key). Other sources use itemId. No foreign key on entryId: Craft can hard-delete
     * nested entries without events, and the entries source prunes those rows.
     */
    public static function createUsage(Migration $m): void
    {
        if ($m->db->tableExists('{{%variflow_usage}}')) {
            return;
        }
        $m->createTable('{{%variflow_usage}}', [
            'id' => $m->primaryKey(),
            'siteId' => $m->integer()->notNull(),
            'source' => $m->string(32)->notNull()->defaultValue('entries'),
            'reference' => $m->string(191)->notNull(),
            'description' => $m->string(255),
            'editUrl' => $m->string(255),
            'entryId' => $m->integer()->notNull()->defaultValue(0),
            'ownerId' => $m->integer(),
            'fieldId' => $m->integer()->notNull()->defaultValue(0),
            'layoutElementUid' => $m->char(36),
            'itemId' => $m->string(191),
            'dateUpdated' => $m->dateTime()->notNull(),
        ]);
        $m->createIndex(null, '{{%variflow_usage}}', ['siteId', 'reference']);
        $m->createIndex(null, '{{%variflow_usage}}', ['entryId']);
        $m->createIndex(null, '{{%variflow_usage}}', ['ownerId']);
        $m->createIndex(null, '{{%variflow_usage}}', ['source', 'itemId']);
        $m->addForeignKey(null, '{{%variflow_usage}}', ['siteId'], Table::SITES, ['id'], 'CASCADE');
    }

    public function safeDown(): bool
    {
        // The output folder is left alone: its CSS may still be linked from cached pages.
        foreach (array_reverse(self::TABLES) as $table) {
            $this->dropTableIfExists($table);
        }

        return true;
    }
}
