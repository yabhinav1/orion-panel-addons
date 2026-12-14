<?php
// Faster Minecraft servers (2026-12-09, the owner asked). Three things, safe to run again:
//
// 1. Better Java settings ("Aikar's flags", what Paper itself recommends) in the start line of every
//    Minecraft type and every existing Minecraft server: shorter pauses when Java cleans up memory,
//    so fewer lag spikes. Tested on Java 8, 17, 21 and 25 (2026-12-09). Left out on purpose:
//    AlwaysPreTouch (with -Xms128M it does nothing useful) and G1RSetUpdatingPauseTimeMillis (gone
//    in new Java). Existing servers get it from their next start. Proxies are left alone.
//
// 2. Brand-new Paper, Purpur and Folia worlds build the land around spawn before anyone plays:
//    the install puts the free Chunky plugin (from Modrinth) in plugins/ and leaves a file
//    ".orion-pregen" with the radius (750 blocks). The burst helper on the machine
//    (hosting/burst/orion-burst.py, since 2.11) sees the first start finish and has the panel
//    type "chunky spawn / chunky radius 750 / chunky start" in the console. Chunky stays installed;
//    a member may use it or delete it.
//
// 3. Brand-new Fabric servers get two free speed mods from Modrinth: Lithium (game logic) and
//    FerriteCore (memory), for the exact Minecraft version the install picked. Skipped when
//    Modrinth has no build for that version yet, or when the mods are there already.
//
// 2 and 3 only when the server has NO world folder yet: an existing world (and a reinstall) is never
// changed. They are added at the END of the install script, after the server itself is in place.
// After a panel update or a re-run of more-types.php, run this again.
//
//   sudo docker cp faster-servers.php pterodactyl-panel-1:/tmp/ && sudo docker exec -u nginx pterodactyl-panel-1 php /tmp/faster-servers.php
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

$flags = '-XX:+UseG1GC -XX:+ParallelRefProcEnabled -XX:MaxGCPauseMillis=200 -XX:+UnlockExperimentalVMOptions'
    .' -XX:+DisableExplicitGC -XX:G1NewSizePercent=30 -XX:G1MaxNewSizePercent=40 -XX:G1HeapRegionSize=8M'
    .' -XX:G1ReservePercent=20 -XX:G1HeapWastePercent=5 -XX:G1MixedGCCountTarget=4'
    .' -XX:InitiatingHeapOccupancyPercent=15 -XX:G1MixedGCLiveThresholdPercent=90 -XX:SurvivorRatio=32'
    .' -XX:+PerfDisableSharedMem -XX:MaxTenuringThreshold=1 -Dusing.aikars.flags=https://mcflags.emc.gs -Daikars.new.flags=true';

/** The start line with the flags put right after the memory setting, or null when it cannot/should not. */
$withFlags = function (string $startup) use ($flags): ?string {
    if (str_contains($startup, 'aikars') || str_contains($startup, 'UseG1GC') || ! str_contains($startup, 'java ')) {
        return null;
    }
    $done = preg_replace('/(-XX:MaxRAMPercentage=[0-9.]+|-Xmx\{\{SERVER_MEMORY\}\}M)/', '$1 '.$flags, $startup, 1, $count);
    return $count === 1 ? $done : null;
};

$eggs = DB::table('eggs')->where('nest_id', 1)->orderBy('id')->get(['id', 'name', 'startup', 'script_install', 'copy_script_from']);
$mcEggs = [];
foreach ($eggs as $egg) {
    if (preg_match('/bungee|velocity|waterfall/i', (string) $egg->name)) {
        echo "type #{$egg->id} {$egg->name}: a proxy, left alone\n";
        continue;
    }
    $mcEggs[] = (int) $egg->id;

    // ---- 1. Java settings
    $new = $withFlags((string) $egg->startup);
    if ($new !== null) {
        DB::table('eggs')->where('id', $egg->id)->update(['startup' => $new, 'updated_at' => now()]);
        echo "type #{$egg->id} {$egg->name}: better Java settings\n";
    } else {
        echo "type #{$egg->id} {$egg->name}: Java settings already there (or no java line)\n";
    }

    // ---- 2. and 3. at the end of the install script
    $kind = preg_match('/paper|purpur|folia/i', (string) $egg->name) ? 'chunky' : (preg_match('/fabric/i', (string) $egg->name) ? 'fabric' : null);
    if ($kind === null || $egg->copy_script_from) {
        continue;
    }
    $mark = '# Orion: speed-ups for a brand-new world';
    $script = str_replace("\r\n", "\n", (string) $egg->script_install);
    if (str_contains($script, $mark)) {
        echo "type #{$egg->id} {$egg->name}: new-world speed-ups already there\n";
        continue;
    }
    $block = "\n".$mark."\n"
        ."# Only when there is no world yet; an existing world is never changed. From: eggs/faster-servers.php\n"
        ."if [ ! -d /mnt/server/world ] && command -v curl >/dev/null 2>&1 && command -v jq >/dev/null 2>&1; then\n";
    if ($kind === 'chunky') {
        $loader = preg_match('/folia/i', (string) $egg->name) ? 'folia' : 'paper';
        $block .= "  # Chunky builds the land around spawn after the first start (the burst helper starts it)\n"
            ."  if ! ls /mnt/server/plugins/ 2>/dev/null | grep -qi '^chunky.*\\.jar\$'; then\n"
            ."    ORION_URL=\$(curl -s --max-time 20 -A orion-hosting 'https://api.modrinth.com/v2/project/chunky/version?loaders=%5B%22".$loader."%22%5D' | jq -r '[.[] | select(.version_type==\"release\")][0].files[0].url // empty' 2>/dev/null)\n"
            ."    if [ -n \"\$ORION_URL\" ] && mkdir -p /mnt/server/plugins && curl -s -L --max-time 120 -A orion-hosting -o /mnt/server/plugins/Chunky.jar \"\$ORION_URL\" && [ -s /mnt/server/plugins/Chunky.jar ]; then\n"
            ."      echo 750 > /mnt/server/.orion-pregen\n"
            ."      echo 'Orion: Chunky added, the land around spawn is built after the first start'\n"
            ."    else\n"
            ."      rm -f /mnt/server/plugins/Chunky.jar\n"
            ."    fi\n"
            ."  fi\n";
    } else {
        $block .= "  # Lithium and FerriteCore for this exact Minecraft version, when Modrinth has them\n"
            ."  mkdir -p /mnt/server/mods\n"
            ."  for ORION_MOD in lithium ferrite-core; do\n"
            ."    ORION_NAME=\$(echo \"\$ORION_MOD\" | tr -d '-')\n"
            ."    ls /mnt/server/mods/ 2>/dev/null | grep -qi \"^\$ORION_NAME\" && continue\n"
            ."    ORION_JSON=\$(curl -s --max-time 20 -A orion-hosting \"https://api.modrinth.com/v2/project/\$ORION_MOD/version?loaders=%5B%22fabric%22%5D&game_versions=%5B%22\${MC_VERSION}%22%5D\")\n"
            ."    ORION_URL=\$(echo \"\$ORION_JSON\" | jq -r '.[0].files[0].url // empty' 2>/dev/null)\n"
            ."    ORION_FILE=\$(echo \"\$ORION_JSON\" | jq -r '.[0].files[0].filename // empty' 2>/dev/null | tr -cd 'A-Za-z0-9._+-')\n"
            ."    if [ -n \"\$ORION_URL\" ] && [ -n \"\$ORION_FILE\" ]; then\n"
            ."      curl -s -L --max-time 120 -A orion-hosting -o \"/mnt/server/mods/\$ORION_FILE\" \"\$ORION_URL\" && echo \"Orion: added \$ORION_FILE\" || rm -f \"/mnt/server/mods/\$ORION_FILE\"\n"
            ."    else\n"
            ."      echo \"Orion: no \$ORION_MOD for Minecraft \${MC_VERSION} yet, skipped\"\n"
            ."    fi\n"
            ."  done\n";
    }
    $block .= "fi\n";
    DB::table('eggs')->where('id', $egg->id)->update(['script_install' => rtrim($script, "\n")."\n".$block, 'updated_at' => now()]);
    echo "type #{$egg->id} {$egg->name}: new worlds get ".($kind === 'chunky' ? 'Chunky (land built after the first start)' : 'Lithium + FerriteCore')."\n";
}

// ---- 1. for existing Minecraft servers (from their next start)
foreach (DB::table('servers')->whereIn('egg_id', $mcEggs)->get(['id', 'name', 'startup']) as $s) {
    $new = $withFlags((string) $s->startup);
    if ($new === null) {
        echo "server #{$s->id} {$s->name}: left as it is\n";
        continue;
    }
    DB::table('servers')->where('id', $s->id)->update(['startup' => $new, 'updated_at' => now()]);
    echo "server #{$s->id} {$s->name}: better Java settings (from its next start)\n";
}
