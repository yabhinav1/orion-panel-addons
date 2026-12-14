<?php
// Repairs three server types that came broken in the panel's stock files, so they can be offered
// to members (found on 2026-12-08 by making a server of each):
//
//   Velocity    its install asked PaperMC's old download service, which is gone: the "jar" it saved
//               was an error message. Now it asks the current one (fill.papermc.io), newest
//               finished version, no snapshots.
//   Bungeecord  the engine wrote the query port into config.yml as text ('25567'), and BungeeCord
//               stops on that. The line is taken out of the type's settings; the address line stays.
//   Red         its install fetched a settings file from an address that no longer answers, and Red
//               then says "configure the bot instance". The install now writes that file itself.
//
// It changes these types in the panel's database. Safe to run again: a type that is already
// changed is left alone. Servers that exist are not touched (reinstall one to get the fix).
//
//   sudo docker cp more-types.php pterodactyl-panel-1:/tmp/ && sudo docker exec -u nginx pterodactyl-panel-1 php /tmp/more-types.php
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

// ---------------------------------------------------------------- Velocity
$velocity = <<<'SH'
#!/bin/ash
# Velocity Proxy Installation Script
# ORION_VELOCITY: uses PaperMC's current download service (the old one no longer exists).
#
# Server Files: /mnt/server
PROJECT=velocity
USER_AGENT="Pterodactyl (https://Pterodactyl.io)"
cd /mnt/server

if [ -n "${DL_PATH}" ]; then
    DOWNLOAD_URL=$(eval echo $(echo ${DL_PATH} | sed -e 's/{{/${/g' -e 's/}}/}/g'))
    echo "Using supplied download url: ${DOWNLOAD_URL}"
else
    LIST=$(curl --user-agent "${USER_AGENT}" -s https://fill.papermc.io/v3/projects/${PROJECT})
    # the newest finished version: no -SNAPSHOT
    LATEST_VERSION=$(echo "${LIST}" | jq -r '[.versions | to_entries[] | .value[] | select(contains("-") | not)] | .[0]')
    if [ -z "${VELOCITY_VERSION}" ] || [ "${VELOCITY_VERSION}" = "latest" ]; then
        VELOCITY_VERSION=${LATEST_VERSION}
    elif [ "$(echo "${LIST}" | jq -r --arg V "${VELOCITY_VERSION}" '[.versions[][] | select(. == $V)] | length')" = "0" ]; then
        echo "Version ${VELOCITY_VERSION} was not found. Using ${LATEST_VERSION}"
        VELOCITY_VERSION=${LATEST_VERSION}
    fi
    if [ -z "${BUILD_NUMBER}" ]; then
        BUILD_NUMBER=latest
    fi
    DOWNLOAD_URL=$(curl --user-agent "${USER_AGENT}" -s https://fill.papermc.io/v3/projects/${PROJECT}/versions/${VELOCITY_VERSION}/builds/${BUILD_NUMBER} | jq -r '.downloads."server:default".url // empty')
    if [ -z "${DOWNLOAD_URL}" ]; then
        echo "Build ${BUILD_NUMBER} was not found. Using the latest build of ${VELOCITY_VERSION}"
        DOWNLOAD_URL=$(curl --user-agent "${USER_AGENT}" -s https://fill.papermc.io/v3/projects/${PROJECT}/versions/${VELOCITY_VERSION}/builds/latest | jq -r '.downloads."server:default".url // empty')
    fi
    echo "Velocity version: ${VELOCITY_VERSION}"
fi

if [ -z "${DOWNLOAD_URL}" ]; then
    echo "Could not find a Velocity download. Nothing was installed."
    exit 1
fi

if [ -f ${SERVER_JARFILE} ]; then
    mv ${SERVER_JARFILE} ${SERVER_JARFILE}.old
fi
echo "Running curl -o ${SERVER_JARFILE} ${DOWNLOAD_URL}"
curl --user-agent "${USER_AGENT}" -L -o ${SERVER_JARFILE} "${DOWNLOAD_URL}"

if [ -f velocity.toml ]; then
    echo "velocity config file exists"
else
    echo "downloading velocity config file."
    curl https://raw.githubusercontent.com/parkervcp/eggs/master/game_eggs/minecraft/proxy/java/velocity/velocity.toml -o velocity.toml
fi

if [ -f forwarding.secret ]; then
    echo "velocity forwarding secret file already exists"
else
    echo "creating forwarding secret file"
    date +%s | sha256sum | base64 | head -c 12 > forwarding.secret
fi

echo "install complete"
SH;

foreach (DB::table('eggs')->where('name', 'Velocity')->get(['id', 'script_install']) as $egg) {
    if (str_contains((string) $egg->script_install, 'ORION_VELOCITY')) {
        echo "type #{$egg->id} Velocity: already changed\n";
    } elseif (! str_contains((string) $egg->script_install, 'api.papermc.io/v2')) {
        echo "type #{$egg->id} Velocity: its install script looks different from what was expected, NOT changed\n";
    } else {
        DB::table('eggs')->where('id', $egg->id)->update(['script_install' => $velocity, 'updated_at' => now()]);
        echo "type #{$egg->id} Velocity: changed\n";
    }
}

// ---------------------------------------------------------------- Bungeecord
foreach (DB::table('eggs')->where('name', 'Bungeecord')->get(['id', 'config_files']) as $egg) {
    $files = json_decode((string) $egg->config_files, true);
    if (! is_array($files) || ! isset($files['config.yml']['find'])) {
        echo "type #{$egg->id} Bungeecord: its settings look different from what was expected, NOT changed\n";
    } elseif (! array_key_exists('listeners[0].query_port', $files['config.yml']['find'])) {
        echo "type #{$egg->id} Bungeecord: already changed\n";
    } else {
        unset($files['config.yml']['find']['listeners[0].query_port']);
        DB::table('eggs')->where('id', $egg->id)->update(['config_files' => json_encode($files, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), 'updated_at' => now()]);
        echo "type #{$egg->id} Bungeecord: changed\n";
    }
}

// ---------------------------------------------------------------- Red
$redNew = <<<'SH'
## ensure the config is in place if it doesn't exist
## ORION_RED: written here; the address this used to be fetched from no longer answers.
if [ ! -s /mnt/server/.config/Red-DiscordBot/config.json ]; then
    cat > /mnt/server/.config/Red-DiscordBot/config.json <<'ORIONEOF'
{
    "pelican": {
        "DATA_PATH": "/home/container/.local/share/Red-DiscordBot/data/pelican",
        "COG_PATH_APPEND": "cogs",
        "CORE_PATH_APPEND": "core",
        "STORAGE_TYPE": "JSON",
        "STORAGE_DETAILS": {}
    }
}
ORIONEOF
    chown container /mnt/server/.config/Red-DiscordBot/config.json
fi
SH;

foreach (DB::table('eggs')->where('name', 'Red')->get(['id', 'script_install', 'startup']) as $egg) {
    $script = (string) $egg->script_install;
    if (str_contains($script, 'ORION_RED')) {
        echo "type #{$egg->id} Red: already changed\n";
        continue;
    }
    if (! str_contains((string) $egg->startup, 'redbot pelican')) {
        echo "type #{$egg->id} Red: its start line looks different from what was expected, NOT changed\n";
        continue;
    }
    $changed = preg_replace_callback(
        '/^## ensure the config is in place if it doesn\'t exist\r?\nif \[ ! -f [^\n]*config\.json \]; then\r?\n[^\n]*curl [^\n]*config\.json[^\n]*\r?\nfi[ \t]*\r?$/m',
        fn () => $redNew, $script, 1, $count);
    if ($count !== 1) {
        echo "type #{$egg->id} Red: its install script looks different from what was expected, NOT changed\n";
        continue;
    }
    DB::table('eggs')->where('id', $egg->id)->update(['script_install' => $changed, 'updated_at' => now()]);
    echo "type #{$egg->id} Red: changed\n";
}
