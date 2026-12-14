<?php

// Server Type Changer for the Reviactyl panel.
//
// What a change does, in order:
//   1. checks that the person may reinstall this server and that the type is offered
//   2. stops the server if it is running
//   3. deletes the server's files, only if asked to
//   4. points the server at the new type (startup command, image, default settings)
//   5. asks the engine to run the new type's installer (the panel's normal reinstall)
// Memory, CPU, disk, ports and backups of the server stay as they are.

use App\Exceptions\DisplayException;
use App\Facades\Activity;
use App\Models\Egg;
use App\Models\Permission;
use App\Models\Server;
use App\Models\ServerVariable;
use App\Repositories\Agent\DaemonFileRepository;
use App\Repositories\Agent\DaemonPowerRepository;
use App\Repositories\Agent\DaemonServerRepository;
use App\Services\Servers\ReinstallServerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (! class_exists('AnnieTypeChanger')) {
    final class AnnieTypeChanger
    {
        // row in the panel's "settings" table: JSON list of type ids that members may NOT pick
        private const SETTING = 'ext:type-changer:hidden';

        /** @return array<int, int> */
        public static function hidden(): array
        {
            $raw = DB::table('settings')->where('key', self::SETTING)->value('value');
            $ids = json_decode((string) $raw, true);

            return is_array($ids) ? array_values(array_unique(array_map('intval', $ids))) : [];
        }

        private static function mayChange(Request $request, Server $server): bool
        {
            return (bool) $request->user()?->can(Permission::ACTION_SETTINGS_REINSTALL, $server);
        }

        /** @return array<string, mixed> */
        private static function describe(Egg $egg): array
        {
            return [
                'id' => $egg->id,
                'name' => $egg->name,
                'group' => $egg->nest?->name ?? 'Other',
                'group_id' => $egg->nest_id,
                'description' => Str::limit(trim((string) $egg->description), 240),
                'images' => collect($egg->docker_images ?? [])
                    ->map(fn ($image, $label) => ['label' => (string) $label, 'image' => (string) $image])
                    ->values()
                    ->all(),
            ];
        }

        /** @return array<string, mixed> */
        public static function show(Request $request, Server $server): array
        {
            if (! self::mayChange($request, $server)) {
                throw new DisplayException('You are not allowed to change the type of this server.');
            }

            $admin = (bool) $request->user()->root_admin;
            $hidden = self::hidden();
            $eggs = Egg::query()->with('nest')->orderBy('nest_id')->orderBy('name')->orderBy('id')->get();
            $usable = $eggs->filter(fn (Egg $egg) => count($egg->docker_images ?? []) > 0);

            return [
                'current' => $server->egg ? self::describe($server->egg->loadMissing('nest')) : null,
                'image' => $server->image,
                'types' => $usable
                    ->filter(fn (Egg $egg) => $admin || ! in_array($egg->id, $hidden, true))
                    ->map(fn (Egg $egg) => self::describe($egg) + ['hidden' => in_array($egg->id, $hidden, true)])
                    ->values()
                    ->all(),
                'is_admin' => $admin,
            ];
        }

        /** @return array<string, mixed> */
        public static function saveSettings(Request $request): array
        {
            if (! $request->user()?->root_admin) {
                throw new DisplayException('Only an administrator can change this list.');
            }

            $data = $request->validate([
                'hidden' => 'present|array',
                'hidden.*' => 'integer',
            ]);

            $known = Egg::query()->pluck('id')->all();
            $hidden = array_values(array_intersect(array_unique(array_map('intval', $data['hidden'])), $known));

            DB::table('settings')->updateOrInsert(['key' => self::SETTING], ['value' => json_encode($hidden)]);

            return ['hidden' => $hidden];
        }

        public static function change(Request $request, Server $server): JsonResponse
        {
            if (! self::mayChange($request, $server)) {
                throw new DisplayException('You are not allowed to change the type of this server.');
            }

            $data = $request->validate([
                'egg_id' => 'required|integer',
                'image' => 'nullable|string|max:191',
                'wipe' => 'sometimes|boolean',
            ]);

            /** @var Egg|null $egg */
            $egg = Egg::query()->with(['variables', 'nest'])->find((int) $data['egg_id']);
            $admin = (bool) $request->user()->root_admin;

            if (! $egg || (! $admin && in_array($egg->id, self::hidden(), true))) {
                throw new DisplayException('That server type is not available.');
            }

            if ($egg->id === $server->egg_id) {
                throw new DisplayException('The server already is this type.');
            }

            $images = array_values($egg->docker_images ?? []);
            if (count($images) === 0) {
                throw new DisplayException('That server type has no image to run on.');
            }

            $image = $data['image'] ?? $images[0];
            if (! in_array($image, $images, true)) {
                throw new DisplayException('That version does not belong to the chosen server type.');
            }

            $old = $server->egg?->name ?? ('#'.$server->egg_id);

            // 2. stop it
            $details = app(DaemonServerRepository::class)->setServer($server);
            $state = $details->getDetails()['state'] ?? 'offline';
            if ($state !== 'offline') {
                app(DaemonPowerRepository::class)->setServer($server)->send('kill');
                for ($i = 0; $i < 20 && $state !== 'offline'; $i++) {
                    usleep(500000);
                    $state = $details->getDetails()['state'] ?? 'offline';
                }
                if ($state !== 'offline') {
                    throw new DisplayException('The server did not stop. Stop it from the console and try again.');
                }
            }

            // 3. delete the files, if asked
            if ((bool) ($data['wipe'] ?? false)) {
                $files = app(DaemonFileRepository::class)->setServer($server);
                $names = array_values(array_filter(array_column($files->getDirectory('/'), 'name'), 'is_string'));
                if (count($names) > 0) {
                    $files->deleteFiles('/', $names);
                }
            }

            // 4. switch the type. This has to be saved BEFORE the engine is asked to reinstall,
            //    because the engine reads the server's settings back from the panel straight away.
            $before = [
                'egg_id' => $server->egg_id,
                'nest_id' => $server->nest_id,
                'startup' => $server->startup,
                'image' => $server->image,
                'skip_scripts' => $server->skip_scripts,
                // a failed reinstall leaves these two changed in memory; putting them back keeps
                // the server usable
                'status' => $server->status,
                'is_reinstalling' => false,
            ];
            $beforeRows = DB::table('server_variables')->where('server_id', $server->id)
                ->get(['server_id', 'variable_id', 'variable_value'])
                ->map(fn ($row) => (array) $row)->all();

            $after = [
                'egg_id' => $egg->id,
                'nest_id' => $egg->nest_id,
                'startup' => $egg->startup,
                'image' => $image,
                'skip_scripts' => false,
            ];
            $afterRows = $egg->variables->map(fn ($variable) => [
                'server_id' => $server->id,
                'variable_id' => $variable->id,
                'variable_value' => (string) ($variable->default_value ?? ''),
            ])->all();

            $apply = function (array $fields, array $rows) use ($server) {
                DB::transaction(function () use ($server, $fields, $rows) {
                    $server->forceFill($fields)->saveOrFail();
                    ServerVariable::query()->where('server_id', $server->id)->delete();
                    if (count($rows) > 0) {
                        ServerVariable::query()->insert($rows);
                    }
                });
            };

            $apply($after, $afterRows);

            // 5. run the new type's installer; if the engine refuses, put the old type back
            try {
                app(ReinstallServerService::class)->handle($server);
            } catch (\Throwable $exception) {
                $apply($before, $beforeRows);

                throw $exception;
            }

            Activity::event('server:reinstall')
                ->property(['type_changed' => true, 'old' => $old, 'new' => $egg->name])
                ->log();

            return new JsonResponse(['type' => self::describe($egg)], 202);
        }
    }
}
