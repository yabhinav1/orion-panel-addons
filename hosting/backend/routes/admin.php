<?php

// Orion Hosting: the panel mounts these under /admin/extensions/orion-hosting and lets only
// admins through. The work is in ../OrionHostingAdmin.php.

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

require_once __DIR__.'/../OrionHosting.php';
require_once __DIR__.'/../OrionHostingVps.php';
require_once __DIR__.'/../OrionHostingCloud.php';
require_once __DIR__.'/../OrionHostingPages.php';
require_once __DIR__.'/../OrionHostingAdmin.php';
require_once __DIR__.'/../OrionHostingDeals.php';
require_once __DIR__.'/../OrionHostingSleep.php';
require_once __DIR__.'/../OrionHostingShare.php';
require_once __DIR__.'/../OrionHostingAdminMore.php';
require_once __DIR__.'/../OrionHostingCare.php';
require_once __DIR__.'/../OrionHostingTickets.php';
require_once __DIR__.'/../OrionHostingPay.php';
require_once __DIR__.'/../OrionHostingStore.php';
require_once __DIR__.'/../OrionHostingWatch.php';
require_once __DIR__.'/../OrionHostingProxy.php';

Route::get('/', fn (Request $r) => OrionHostingAdmin::page($r));
Route::post('/plans', fn (Request $r) => OrionHostingAdmin::planSave($r));
Route::post('/plans/{id}', fn (Request $r, int $id) => OrionHostingAdmin::planSave($r, $id))->whereNumber('id');
Route::post('/plans/{id}/stock', fn (Request $r, int $id) => OrionHostingAdmin::planStock($r, $id))->whereNumber('id');
Route::post('/plans/{id}/delete', fn (Request $r, int $id) => OrionHostingAdmin::planDelete($r, $id))->whereNumber('id');
Route::post('/orders/{id}/approve', fn (Request $r, int $id) => OrionHostingAdmin::orderApprove($r, $id))->whereNumber('id');
Route::post('/orders/{id}/reject', fn (Request $r, int $id) => OrionHostingAdmin::orderReject($r, $id))->whereNumber('id');
Route::post('/give', fn (Request $r) => OrionHostingAdmin::give($r));
Route::post('/servers/{id}/paid', fn (Request $r, int $id) => OrionHostingAdmin::serverPaid($r, $id))->whereNumber('id');
Route::post('/servers/{id}/plan', fn (Request $r, int $id) => OrionHostingAdmin::serverPlan($r, $id))->whereNumber('id');
Route::post('/servers/{id}/suspend', fn (Request $r, int $id) => OrionHostingAdmin::serverSuspend($r, $id, true))->whereNumber('id');
Route::post('/servers/{id}/unsuspend', fn (Request $r, int $id) => OrionHostingAdmin::serverSuspend($r, $id, false))->whereNumber('id');
Route::post('/servers/{id}/sleep', fn (Request $r, int $id) => OrionHostingAdminMore::serverSleep($r, $id))->whereNumber('id');
Route::post('/servers/{id}/attach', fn (Request $r, int $id) => OrionHostingAdminMore::attach($r, $id))->whereNumber('id');
Route::post('/servers/{id}/detach', fn (Request $r, int $id) => OrionHostingAdminMore::detach($r, $id))->whereNumber('id');
Route::post('/coupons', fn (Request $r) => OrionHostingAdminMore::couponAdd($r));
Route::post('/coupons/{id}/toggle', fn (Request $r, int $id) => OrionHostingAdminMore::coupon($r, $id, 'toggle'))->whereNumber('id');
Route::post('/coupons/{id}/delete', fn (Request $r, int $id) => OrionHostingAdminMore::coupon($r, $id, 'delete'))->whereNumber('id');
Route::post('/notes', fn (Request $r) => OrionHostingAdmin::noteAdd($r));
Route::post('/notes/{id}/end', fn (Request $r, int $id) => OrionHostingAdmin::noteEnd($r, $id, false))->whereNumber('id');
Route::post('/notes/{id}/delete', fn (Request $r, int $id) => OrionHostingAdmin::noteEnd($r, $id, true))->whereNumber('id');
Route::post('/settings', fn (Request $r) => OrionHostingAdmin::settingsSave($r));
Route::post('/tickets/{id}/reply', fn (Request $r, int $id) => OrionHostingAdmin::run(fn () => OrionHostingTickets::staffReply($r, $id, $r->user()), 'tickets'))->whereNumber('id');
Route::post('/tickets/{id}/close', fn (Request $r, int $id) => OrionHostingAdmin::run(function () use ($id) { OrionHostingTickets::staffState($id, 'closed'); return 'Ticket closed.'; }, 'tickets'))->whereNumber('id');
Route::post('/tickets/{id}/reopen', fn (Request $r, int $id) => OrionHostingAdmin::run(function () use ($id) { OrionHostingTickets::staffState($id, 'open'); return 'Ticket open again.'; }, 'tickets'))->whereNumber('id');
Route::post('/vps/{id}/save', fn (Request $r, int $id) => OrionHostingAdmin::vps($r, $id, 'save'))->whereNumber('id');
Route::post('/vps/{id}/paid', fn (Request $r, int $id) => OrionHostingAdmin::vps($r, $id, 'paid'))->whereNumber('id');
Route::post('/vps/{id}/remake', fn (Request $r, int $id) => OrionHostingAdmin::vps($r, $id, 'remake'))->whereNumber('id');
Route::post('/vps/{id}/remove', fn (Request $r, int $id) => OrionHostingAdmin::vps($r, $id, 'remove'))->whereNumber('id');
