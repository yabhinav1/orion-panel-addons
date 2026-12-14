<?php

// Second Address: Reviactyl builds every link and loads every page file from ONE address, the
// APP_URL in /srv/pterodactyl/.env. Opened under any other name, the page stays on a loading
// circle. This runs at the start of every page request: when the panel was opened under one of
// the names listed here, it uses that name for this request instead.
//
// Only names in this list are ever used (a made-up name in a request is ignored). The web
// server (Caddy on orion) must also send the name to the panel, and DNS must point it at orion.

$extraNames = [
    'panel.annie.monster',
];

if (app()->runningInConsole()) {
    return;
}

$host = strtolower((string) request()->getHost());
if (! in_array($host, $extraNames, true)) {
    return;
}

$root = 'https://'.$host;
config(['app.url' => $root, 'app.asset_url' => $root]);
\Illuminate\Support\Facades\URL::forceRootUrl($root);
\Illuminate\Support\Facades\URL::useAssetOrigin($root);
