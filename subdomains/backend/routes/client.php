<?php

// Orion Subdomains: the panel mounts these under /api/client/extensions/orion-subdomains
// (signed-in users only). The work is in ../OrionSubdomains.php.

use App\Http\Middleware\Activity\ServerSubject;
use App\Http\Middleware\Api\Client\Server\AuthenticateServerAccess;
use App\Models\Server;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

require_once __DIR__.'/../OrionSubdomains.php';

Route::prefix('/servers/{server}')
    ->middleware([ServerSubject::class, AuthenticateServerAccess::class])
    ->group(function () {
        Route::get('/', fn (Request $request, Server $server) => OrionSubdomains::show($request, $server));
        Route::post('/', fn (Request $request, Server $server) => OrionSubdomains::save($request, $server));
        Route::delete('/', fn (Request $request, Server $server) => OrionSubdomains::remove($request, $server));
        Route::post('/bedrock/install', fn (Request $request, Server $server) => OrionSubdomains::bedrockInstall($request, $server));
        Route::post('/bedrock/port', fn (Request $request, Server $server) => OrionSubdomains::bedrockPort($request, $server));
    });
