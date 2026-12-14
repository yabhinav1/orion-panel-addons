<?php

// Orion Hosting: the panel mounts these under /api/client/extensions/orion-hosting
// (logged-in members only). They feed the "Create server" page. The work is in ../OrionHosting.php.

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

require_once __DIR__.'/../OrionHosting.php';
require_once __DIR__.'/../OrionHostingVps.php';
require_once __DIR__.'/../OrionHostingCloud.php';
require_once __DIR__.'/../OrionHostingDeals.php';
require_once __DIR__.'/../OrionHostingSleep.php';
require_once __DIR__.'/../OrionHostingShare.php';
require_once __DIR__.'/../OrionHostingCare.php';
require_once __DIR__.'/../OrionHostingTickets.php';
require_once __DIR__.'/../OrionHostingPages.php';
require_once __DIR__.'/../OrionHostingAdmin.php';
require_once __DIR__.'/../OrionHostingPay.php';
require_once __DIR__.'/../OrionHostingStore.php';
require_once __DIR__.'/../OrionHostingWatch.php';
require_once __DIR__.'/../OrionHostingProxy.php';
require_once __DIR__.'/../OrionHostingLogs.php';

Route::get('/', fn (Request $request) => OrionHosting::show($request));
Route::post('/', fn (Request $request) => OrionHosting::submit($request));
Route::post('/orders/{order}/cancel', fn (Request $request, int $order) => OrionHosting::cancel($request, $order))->whereNumber('order');
Route::post('/orders/{order}/razorpay', fn (Request $request, int $order) => OrionHostingPay::razorpay($request, $order))->whereNumber('order');
Route::post('/orders/{order}/razorpay/done', fn (Request $request, int $order) => OrionHostingPay::razorpayDone($request, $order))->whereNumber('order');
Route::post('/orders/{order}/crypto', fn (Request $request, int $order) => OrionHostingPay::crypto($request, $order))->whereNumber('order');
Route::post('/orders/{order}/paid', fn (Request $request, int $order) => OrionHosting::paid($request, $order))->whereNumber('order');
Route::post('/servers/{identifier}/renew', fn (Request $request, string $identifier) => OrionHosting::renew($request, $identifier))->where('identifier', '[a-z0-9]{8}');
Route::post('/servers/{identifier}/delete', fn (Request $request, string $identifier) => OrionHosting::destroy($request, $identifier))->where('identifier', '[a-z0-9]{8}');
Route::post('/servers/{identifier}/upgrade', fn (Request $request, string $identifier) => OrionHosting::upgrade($request, $identifier))->where('identifier', '[a-z0-9]{8}');
Route::post('/plans/{plan}/wait', fn (Request $request, int $plan) => OrionHosting::wait($request, $plan))->whereNumber('plan');
Route::get('/servers/{identifier}/details', fn (Request $request, string $identifier) => OrionHostingShare::details($request, $identifier))->where('identifier', '[a-z0-9]{8}');
Route::post('/servers/{identifier}/power', fn (Request $request, string $identifier) => OrionHostingShare::power($request, $identifier))->where('identifier', '[a-z0-9]{8}');
Route::post('/servers/{identifier}/share', fn (Request $request, string $identifier) => OrionHostingShare::add($request, $identifier))->where('identifier', '[a-z0-9]{8}');
Route::post('/servers/{identifier}/share/{user}/remove', fn (Request $request, string $identifier, int $user) => OrionHostingShare::remove($request, $identifier, $user))->where('identifier', '[a-z0-9]{8}')->whereNumber('user');
Route::post('/quote', fn (Request $request) => OrionHostingDeals::quoteFor($request));
Route::get('/servers/{identifier}/care', fn (Request $request, string $identifier) => OrionHostingCare::info($request, $identifier))->where('identifier', '[a-z0-9]{8}');
Route::post('/servers/{identifier}/care', fn (Request $request, string $identifier) => OrionHostingCare::set($request, $identifier))->where('identifier', '[a-z0-9]{8}');
Route::post('/servers/{identifier}/give', fn (Request $request, string $identifier) => OrionHostingCare::give($request, $identifier))->where('identifier', '[a-z0-9]{8}');
Route::post('/servers/{identifier}/give/cancel', fn (Request $request, string $identifier) => OrionHostingCare::giveCancel($request, $identifier))->where('identifier', '[a-z0-9]{8}');
Route::post('/gifts/{id}/accept', fn (Request $request, int $id) => OrionHostingCare::answer($request, $id, true))->whereNumber('id');
Route::post('/gifts/{id}/decline', fn (Request $request, int $id) => OrionHostingCare::answer($request, $id, false))->whereNumber('id');
Route::post('/tickets', fn (Request $request) => OrionHostingTickets::open($request));
Route::post('/tickets/{id}/reply', fn (Request $request, int $id) => OrionHostingTickets::reply($request, $id))->whereNumber('id');
Route::post('/tickets/{id}/close', fn (Request $request, int $id) => OrionHostingTickets::close($request, $id))->whereNumber('id');
Route::post('/servers/{identifier}/store/s3', fn (Request $request, string $identifier) => OrionHostingStore::saveS3($request, $identifier))->where('identifier', '[a-z0-9]{8}');
Route::post('/servers/{identifier}/store/set', fn (Request $request, string $identifier) => OrionHostingStore::set($request, $identifier))->where('identifier', '[a-z0-9]{8}');
Route::post('/servers/{identifier}/store/remove', fn (Request $request, string $identifier) => OrionHostingStore::remove($request, $identifier))->where('identifier', '[a-z0-9]{8}');
Route::get('/servers/{identifier}/proxy', fn (Request $request, string $identifier) => OrionHostingProxy::show($request, $identifier))->where('identifier', '[a-z0-9]{8}');
Route::post('/servers/{identifier}/proxy', fn (Request $request, string $identifier) => OrionHostingProxy::member($request, $identifier))->where('identifier', '[a-z0-9]{8}');
Route::post('/servers/{identifier}/store/now', fn (Request $request, string $identifier) => OrionHostingStore::now($request, $identifier))->where('identifier', '[a-z0-9]{8}');
Route::get('/servers/{identifier}/store/drive', fn (Request $request, string $identifier) => OrionHostingStore::driveStart($request, $identifier))->where('identifier', '[a-z0-9]{8}');
Route::post('/servers/{identifier}/log', fn (Request $request, string $identifier) => OrionHostingLogs::share($request, $identifier))->where('identifier', '[a-z0-9]{8}');
Route::post('/vps/{id}/renew', fn (Request $request, int $id) => OrionHostingVps::renew($request, $id))->whereNumber('id');
