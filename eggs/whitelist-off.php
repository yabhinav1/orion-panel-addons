<?php
// New Minecraft servers start with the whitelist OFF and online mode ON (2026-12-08, the owner asked).
// Minecraft 26.x writes "white-list=true" into a brand-new server by itself, with nobody on the list,
// so nobody could join a new server until its owner found the setting. This puts a few lines at the
// top of every Minecraft type's install script: when the server has NO server.properties yet, one is
// written with white-list=false, enforce-whitelist=false and online-mode=true; Minecraft fills in the
// rest on its first start. A server that already has the file is never changed, also not on a
// reinstall or a type change, so a member who turns the whitelist on keeps it on.
// Not for BungeeCord and Velocity (proxies, no server.properties). Safe to run again.
// After a panel update or a re-run of more-types.php, run this again.
//
//   sudo docker cp whitelist-off.php pterodactyl-panel-1:/tmp/ && sudo docker exec -u nginx pterodactyl-panel-1 php /tmp/whitelist-off.php
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

$mark = '# Orion: a new server starts with the whitelist OFF and online mode ON';
$block = $mark."\n"
    ."# (Minecraft 26.x turns the whitelist on by itself). Only when there is no server.properties yet:\n"
    ."# a member's own choice is never changed, also not on a reinstall. From: eggs/whitelist-off.php\n"
    ."mkdir -p /mnt/server && [ -f /mnt/server/server.properties ] || printf 'white-list=false\\nenforce-whitelist=false\\nonline-mode=true\\n' > /mnt/server/server.properties\n";

foreach (DB::table('eggs')->where('nest_id', 1)->orderBy('id')->get(['id', 'name', 'script_install', 'copy_script_from']) as $egg) {
    if (preg_match('/bungee|velocity|waterfall/i', (string) $egg->name)) {
        echo "type #{$egg->id} {$egg->name}: a proxy, left alone\n";
        continue;
    }
    if ($egg->copy_script_from) {
        echo "type #{$egg->id} {$egg->name}: uses the script of type #{$egg->copy_script_from}\n";
        continue;
    }
    $script = str_replace("\r\n", "\n", (string) $egg->script_install);
    if (str_contains($script, $mark)) {
        echo "type #{$egg->id} {$egg->name}: already done\n";
        continue;
    }
    // after the first line when it is the #! line, else at the very top
    if (str_starts_with($script, '#!')) {
        $cut = strpos($script, "\n");
        $new = $cut === false ? $script."\n".$block : substr($script, 0, $cut + 1).$block.substr($script, $cut + 1);
    } else {
        $new = $block.$script;
    }
    DB::table('eggs')->where('id', $egg->id)->update(['script_install' => $new, 'updated_at' => now()]);
    echo "type #{$egg->id} {$egg->name}: new servers now start with the whitelist off\n";
}
