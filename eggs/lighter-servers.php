<?php
// Lighter Minecraft servers (2026-12-09, the owner asked). Two things, safe to run again:
//
// 1. Java may use 87% of the server's memory instead of 95% (MaxRAMPercentage), in every type and in
//    every existing server that has it. The engine now gives each server 15% extra memory on top of its
//    plan that members never see (agent overhead 1.15), so 87% of that is the full plan size for the
//    world, and the rest is room for Java itself. Before, Java took 95% of a box only 5% bigger than the
//    plan, so a busy server could be killed for running out of memory.
//
// 2. A brand-new world starts lighter: view-distance=8 and simulation-distance=6 in server.properties
//    (Minecraft's own default is 10 and 10), and on Paper, Purpur and Folia a small paper-world-defaults.yml
//    with lighter explosions, less mob crowding and smoother autosaves. Paper fills in everything else.
//    Only when the server has NO world yet and the setting is not there already: an existing world is
//    never changed, also not on a reinstall or a type change, and a member's own choice always wins.
//    Not for BungeeCord and Velocity (proxies). After a panel update or a re-run of more-types.php or
//    whitelist-off.php, run this again.
//
//   sudo docker cp lighter-servers.php pterodactyl-panel-1:/tmp/ && sudo docker exec -u nginx pterodactyl-panel-1 php /tmp/lighter-servers.php
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

// ---- 1. Java 95% -> 87%
foreach (DB::table('eggs')->where('startup', 'like', '%MaxRAMPercentage=95.0%')->get(['id', 'name', 'startup']) as $egg) {
    DB::table('eggs')->where('id', $egg->id)->update(['startup' => str_replace('MaxRAMPercentage=95.0', 'MaxRAMPercentage=87.0', $egg->startup), 'updated_at' => now()]);
    echo "type #{$egg->id} {$egg->name}: Java now uses 87%\n";
}
foreach (DB::table('servers')->where('startup', 'like', '%MaxRAMPercentage=95.0%')->get(['id', 'name', 'startup']) as $s) {
    DB::table('servers')->where('id', $s->id)->update(['startup' => str_replace('MaxRAMPercentage=95.0', 'MaxRAMPercentage=87.0', $s->startup), 'updated_at' => now()]);
    echo "server #{$s->id} {$s->name}: Java now uses 87% (from its next start)\n";
}

// ---- 2. lighter new worlds
$mark = '# Orion: a brand-new world starts lighter';
$paperYml = "_version: 31\\n"
    ."chunks:\\n  max-auto-save-chunks-per-tick: 8\\n"
    ."collisions:\\n  max-entity-collisions: 2\\n"
    ."environment:\\n  optimize-explosions: true\\n";
$block = function (bool $paper) use ($mark, $paperYml): string {
    $b = $mark."\n"
        ."# (view 8, simulation 6; on Paper also lighter explosions, crowding and autosaves). Only when there\n"
        ."# is no world yet and the setting is not there: an existing world and a member's own choice are\n"
        ."# never changed. From: eggs/lighter-servers.php\n"
        ."if [ ! -d /mnt/server/world ]; then\n"
        ."  mkdir -p /mnt/server && touch /mnt/server/server.properties\n"
        ."  grep -q '^view-distance=' /mnt/server/server.properties || printf '\\nview-distance=8\\n' >> /mnt/server/server.properties\n"
        ."  grep -q '^simulation-distance=' /mnt/server/server.properties || printf '\\nsimulation-distance=6\\n' >> /mnt/server/server.properties\n";
    if ($paper) {
        $b .= "  [ -f /mnt/server/config/paper-world-defaults.yml ] || { mkdir -p /mnt/server/config && printf '".$paperYml."' > /mnt/server/config/paper-world-defaults.yml; }\n";
    }
    return $b."fi\n";
};
$whitelistMark = '# Orion: a new server starts with the whitelist OFF and online mode ON';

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
    $add = $block((bool) preg_match('/paper|purpur|folia/i', (string) $egg->name));
    $at = strpos($script, $whitelistMark);
    if ($at !== false) {
        // right after the whitelist block (its last line writes server.properties)
        $end = strpos($script, "> /mnt/server/server.properties\n", $at);
        $cut = $end === false ? false : $end + strlen("> /mnt/server/server.properties\n");
    } elseif (str_starts_with($script, '#!')) {
        $cut = strpos($script, "\n");
        $cut = $cut === false ? false : $cut + 1;
    } else {
        $cut = 0;
    }
    $new = $cut === false ? $script."\n".$add : substr($script, 0, $cut).$add.substr($script, $cut);
    DB::table('eggs')->where('id', $egg->id)->update(['script_install' => $new, 'updated_at' => now()]);
    echo "type #{$egg->id} {$egg->name}: new worlds now start lighter\n";
}
