<?php
// Makes "latest" on the two Paper server types mean the newest FINISHED Minecraft version whose
// newest Paper build is marked stable. As the types came, "latest" took the very newest entry in
// Paper's list, which can be a release candidate with alpha builds (26.4-rc-1 on 2026-12-07);
// plugins such as Geyser switch themselves off on those.
//
// It changes one line in each type's install script (in the panel's database). Safe to run
// again: a type that is already changed is left alone. Existing servers are not touched; a
// member can still pick any version on the Versions page or in Startup.
//
//   sudo docker cp stable-paper.php pterodactyl-panel-1:/tmp/ && sudo docker exec -u nginx pterodactyl-panel-1 php /tmp/stable-paper.php
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

$new = <<<'SH'
# Orion: "latest" is the newest FINISHED version whose newest build is marked stable, not a
# release candidate or an alpha build (plugins such as Geyser switch themselves off on those).
ORION_PROJECT=`curl --user-agent "${USER_AGENT}" -s https://fill.papermc.io/v3/projects/${PROJECT}`
LATEST_VERSION=""
for ORION_TRY in `echo "${ORION_PROJECT}" | jq -r '[.versions | to_entries[] | .value[] | select(contains("-") | not)] | .[0:6] | .[]'`; do
	ORION_CHANNEL=`curl --user-agent "${USER_AGENT}" -s https://fill.papermc.io/v3/projects/${PROJECT}/versions/${ORION_TRY}/builds/latest | jq -r '.channel // empty'`
	if [ "${ORION_CHANNEL}" = "STABLE" ] || [ "${ORION_CHANNEL}" = "RECOMMENDED" ]; then
		LATEST_VERSION=${ORION_TRY}
		break
	fi
done
if [ -z "${LATEST_VERSION}" ]; then
	LATEST_VERSION=`echo "${ORION_PROJECT}" | jq -r '.versions | to_entries | .[0].value[0]'`
fi
SH;

// the line each type came with
$old = [
    '/^[ \t]*LATEST_VERSION=`curl[^\n]*to_entries \| \.\[0\]\.value\[0\]\'`[ \t]*\r?$/m',
    '/^[ \t]*LATEST_VERSION=\$\(echo "\$\{PROJECT_RESPONSE\}" \| jq -r \\\r?\n[ \t]*\'\.versions \| to_entries\[0\]\.value\[0\]\'\)[ \t]*\r?$/m',
];
foreach (DB::table('eggs')->where('name', 'Paper')->get(['id', 'script_install']) as $egg) {
    $script = (string) $egg->script_install;
    if (str_contains($script, 'ORION_PROJECT')) {
        echo "type #{$egg->id} Paper: already changed\n";
        continue;
    }
    $done = 0;
    foreach ($old as $pattern) {
        $script = preg_replace_callback($pattern, fn () => $new, $script, 1, $count);
        $done += $count;
    }
    if ($done !== 1) {
        echo "type #{$egg->id} Paper: its install script looks different from what was expected, NOT changed\n";
        continue;
    }
    DB::table('eggs')->where('id', $egg->id)->update(['script_install' => $script, 'updated_at' => now()]);
    echo "type #{$egg->id} Paper: changed\n";
}
