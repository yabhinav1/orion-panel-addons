<?php

// Server Type Changer: the panel mounts these under /api/client/extensions/type-changer
// (signed-in users only). The work is in ../TypeChanger.php.

use App\Http\Middleware\Activity\ServerSubject;
use App\Http\Middleware\Api\Client\Server\AuthenticateServerAccess;
use App\Models\Server;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

require_once __DIR__.'/../TypeChanger.php';

// the admin's list of types that members may pick
Route::put('/settings', fn (Request $request) => AnnieTypeChanger::saveSettings($request));

Route::prefix('/servers/{server}')
    ->middleware([ServerSubject::class, AuthenticateServerAccess::class])
    ->group(function () {
        Route::get('/', fn (Request $request, Server $server) => AnnieTypeChanger::show($request, $server));
        Route::post('/change', fn (Request $request, Server $server) => AnnieTypeChanger::change($request, $server));
    });
