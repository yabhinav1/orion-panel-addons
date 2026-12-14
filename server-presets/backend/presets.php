<?php

/*
 * The presets offered on Admin -> Servers -> Create (button "Presets" in the Resources box).
 * Change, add or remove entries here, then run on orion:
 *     sudo sh /srv/pterodactyl/server-presets-src/install-on-orion.sh
 *
 * cpu:     100 = one whole core. orion has 4 cores (400).
 * memory:  in MB. 1024 = 1 GB. orion can hand out about 20000 in total.
 * disk:    in MB. orion can hand out about 120000 in total.
 * ports:   how many ports the server may have in total, its main one included (2 = one extra
 *          that the owner can add himself on the Network page).
 * backups: how many backups the owner may keep (they are stored on orion's disk).
 * databases: how many MySQL databases the owner may make on the server's Databases page
 *          (they live in the members' database server on orion, /srv/member-databases).
 */

return [
    'small_bot' => ['label' => 'Small bot (Python / Node.js): half a core, 512 MB memory, 2 GB disk',
        'cpu' => 50, 'memory' => 512, 'disk' => 2048, 'ports' => 2, 'backups' => 1, 'databases' => 1],
    'bot' => ['label' => 'Bigger bot (music, many servers): 1 core, 1 GB memory, 5 GB disk',
        'cpu' => 100, 'memory' => 1024, 'disk' => 5120, 'ports' => 2, 'backups' => 1, 'databases' => 1],
    'java' => ['label' => 'Java bot or Lavalink: 1 core, 2 GB memory, 5 GB disk',
        'cpu' => 100, 'memory' => 2048, 'disk' => 5120, 'ports' => 2, 'backups' => 1, 'databases' => 1],
    'mc_small' => ['label' => 'Minecraft, a few friends: 2 cores, 4 GB memory, 10 GB disk',
        'cpu' => 200, 'memory' => 4096, 'disk' => 10240, 'ports' => 3, 'backups' => 2, 'databases' => 1],
    'mc' => ['label' => 'Minecraft with plugins or 10+ players: 3 cores, 6 GB memory, 20 GB disk',
        'cpu' => 300, 'memory' => 6144, 'disk' => 20480, 'ports' => 3, 'backups' => 2, 'databases' => 1],
    'mc_big' => ['label' => 'Minecraft, modded or big: 4 cores, 8 GB memory, 30 GB disk',
        'cpu' => 400, 'memory' => 8192, 'disk' => 30720, 'ports' => 3, 'backups' => 2, 'databases' => 1],
];
