<?php

/*
 * Server Presets: runs once every time the panel starts handling a page. It adds a "Presets"
 * button to the "Resources" box of the admin form Admin -> Servers -> Create. Picking a preset
 * fills in CPU, memory, disk and the three limits; every field can still be changed by hand
 * afterwards. Nothing else in the panel is touched. The list of presets is in ../presets.php.
 */

use App\Helpers\StorageUnit;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;

if (! class_exists(Section::class) || ! class_exists(ActionGroup::class)) {
    return;
}

$anniePresets = require __DIR__.'/../presets.php';

Section::configureUsing(function (Section $section) use ($anniePresets): void {
    // Only the "Resources" box of the create form: recognised by its title.
    $heading = (fn () => $this->heading)->call($section);
    if (! is_string($heading) || $heading !== trans('admin/server.create.sections.resources')) {
        return;
    }

    $actions = [];
    foreach ($anniePresets as $key => $preset) {
        $actions[] = Action::make('preset_'.$key)
            ->label($preset['label'])
            ->action(function (Set $set) use ($preset): void {
                $set('cpu', $preset['cpu']);
                $set('memory', StorageUnit::fromMebibytes($preset['memory']));
                $set('disk', StorageUnit::fromMebibytes($preset['disk']));
                $set('swap', 0);
                $set('io', 500);
                $set('allocation_limit', $preset['ports']);
                $set('backup_limit', $preset['backups']);
                $set('database_limit', $preset['databases']);
            });
    }

    $section
        ->description('Not sure what to fill in? Use "Presets" on the right: it fills in this box and the limits above. CPU 100% is one core; this server has 4.')
        ->headerActions([
            ActionGroup::make($actions)->label('Presets')->icon('tabler-adjustments')->button(),
        ]);
});
