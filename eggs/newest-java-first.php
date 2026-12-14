<?php
// The Minecraft server types that were added from pelican-eggs (Purpur, Fabric, NeoForge, Folia,
// Velocity, Purpur-Geyser-Floodgate) list their Java choices oldest first, so a new server of
// such a type (or one switched to it on the Server Type page) started on Java 8, and the newest
// Minecraft does not start on that ("compiled by a more recent version of the Java Runtime").
// This puts the newest Java first in every Minecraft type's list, as the panel's own types have
// it. Existing servers keep the Java they have; a member can still pick another in Startup.
// Safe to run again.
//
//   sudo docker cp newest-java-first.php pterodactyl-panel-1:/tmp/ && sudo docker exec -u nginx pterodactyl-panel-1 php /tmp/newest-java-first.php
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

$number = fn (string $label): int => preg_match('/(\d+)/', $label, $m) ? (int) $m[1] : 0;
foreach (DB::table('eggs')->where('nest_id', 1)->get(['id', 'name', 'docker_images']) as $egg) {
    $images = json_decode((string) $egg->docker_images, true);
    if (! is_array($images) || count($images) < 2) {
        continue;
    }
    $sorted = $images;
    uksort($sorted, fn ($a, $b) => $number((string) $b) <=> $number((string) $a));
    if (array_keys($sorted) === array_keys($images)) {
        echo "type #{$egg->id} {$egg->name}: already newest first (".array_key_first($images).")\n";
        continue;
    }
    DB::table('eggs')->where('id', $egg->id)->update(['docker_images' => json_encode($sorted), 'updated_at' => now()]);
    echo "type #{$egg->id} {$egg->name}: now starts with ".array_key_first($sorted)." (was ".array_key_first($images).")\n";
}
