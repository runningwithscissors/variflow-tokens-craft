<?php

namespace BisonDigital\Variflow\Platform\Changes;

/**
 * Where Tokens pickers keep their settings, and the log Undo restores them from.
 *
 *   field  exp_channel_fields.field_settings of `variflow` fields (Fluid's too), via ChannelField
 *   grid   exp_grid_columns.col_settings of `variflow` columns (Grid in Fluid too), JSON
 *   bloqs  exp_blocks_atomdefinition.settings of `variflow` atoms, JSON, only when Bloqs is here
 *
 * Only `variflow_explicit` and `variflow_default` are ever written (PickerSetting::KEYS).
 */
interface PickerSettings
{
    /** @return list<PickerSetting> every Tokens picker on the site, in any mode */
    public function all(int $siteId): array;

    /**
     * Write $new's explicit list and default where the picker's settings still hold $expect's
     * (PickerSetting::holds). False when they don't, or the picker is gone.
     *
     * @param array<string, mixed> $expect
     * @param array<string, mixed> $new
     */
    public function write(string $store, int $id, array $expect, array $new): bool;

    /**
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     */
    public function log(int $rewriteId, int $siteId, PickerSetting $picker, array $old, array $new): void;

    /**
     * Settings a rewrite changed that haven't been undone.
     *
     * @return list<array{logId: int, store: string, id: int, label: string, old: array<string, mixed>, new: array<string, mixed>}>
     */
    public function logged(int $rewriteId): array;

    public function markUndone(int $logId): void;

    /**
     * How many settings of each rewrite haven't been undone.
     *
     * @param list<int> $rewriteIds
     * @return array<int, int>
     */
    public function openCounts(array $rewriteIds): array;
}
