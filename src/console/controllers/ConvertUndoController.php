<?php

namespace BisonDigital\Variflow\Craft\console\controllers;

use BisonDigital\Variflow\Craft\convert\CraftFieldTarget;
use BisonDigital\Variflow\Platform\Convert\ConvertOptions;
use BisonDigital\Variflow\Platform\Convert\ConvertRefused;

/**
 * Put a converted field's old type, settings and values back (EE's variflow:convert:undo). Cells
 * an editor has changed since are left alone and counted. Refused when admin changes are off.
 *
 *   php craft variflow/convert-undo <conversion id> [--dry-run]
 *
 * Exit codes: 0 undone or dry run · 1 refused · 2 a problem.
 */
class ConvertUndoController extends SiteController
{
    /** @var bool Show what would be restored, and change nothing. */
    public $dryRun = false;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['dryRun']);
    }

    public function optionAliases(): array
    {
        return array_merge(parent::optionAliases(), ['d' => 'dryRun']);
    }

    /** Undo a field conversion. */
    public function actionIndex(string $id = ''): int
    {
        if (preg_match('/^[1-9][0-9]*$/', $id) !== 1) {
            $this->error('Name the conversion to undo by its ID (php craft variflow/convert --list shows them).');

            return ConvertOptions::EXIT_PROBLEM;
        }
        $conversions = $this->plugin()->conversions;
        $service = $conversions->service();
        try {
            if ($this->dryRun) {
                $p = $service->undoPreview((int) $id);
                $this->info(sprintf('Dry run: undo would restore %d cell%s in %d entr%s%s, and put the old field type back.', $p['restore'], $p['restore'] === 1 ? '' : 's', $p['entries'], $p['entries'] === 1 ? 'y' : 'ies', $p['kept'] > 0 ? sprintf(', and leave %d edited since alone', $p['kept']) : ''));

                return ConvertOptions::EXIT_OK;
            }
            if (! $conversions->allowed()) {
                $this->error($conversions->refusedMessage());

                return ConvertOptions::EXIT_REFUSED;
            }
            $c = $service->undo((int) $id);
        } catch (ConvertRefused $e) {
            $this->error($e->getMessage());

            return ConvertOptions::exitFor($e);
        } catch (\Throwable $e) {
            $this->error(sprintf('Undo stopped: %s Run it again to finish.', $e->getMessage()));

            return ConvertOptions::EXIT_PROBLEM;
        }
        $this->info(sprintf(
            'Undid conversion #%d of "%s": %d cell%s restored in %d entr%s%s. The field is a %s field again.',
            $c->id,
            $c->target,
            $c->count('restored'),
            $c->count('restored') === 1 ? '' : 's',
            $c->count('restored_entries'),
            $c->count('restored_entries') === 1 ? 'y' : 'ies',
            $c->count('kept') > 0 ? sprintf('; %d edited since were left alone', $c->count('kept')) : '',
            CraftFieldTarget::TYPES[$c->fromType] ?? $c->fromType,
        ));

        return ConvertOptions::EXIT_OK;
    }
}
