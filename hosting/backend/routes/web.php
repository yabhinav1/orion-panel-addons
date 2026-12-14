<?php

// Orion Hosting: the panel mounts these under /extensions/orion-hosting with its normal page
// handling (logged-in session, no login required).
//
//   POST /pay/nowpayments   the address NOWPayments calls about crypto payments; the add-on's door
//                           (OrionHostingGate.php) answers it before the page-form check, so this
//                           route only makes the address exist. Anything that reaches it here was
//                           not a POST from NOWPayments.
//   GET  /drive/callback    Google sends a member back here after they let us add backups to their
//                           Drive (OrionHostingStore.php)

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

require_once __DIR__.'/../OrionHosting.php';
require_once __DIR__.'/../OrionHostingSleep.php';
require_once __DIR__.'/../OrionHostingShare.php';
require_once __DIR__.'/../OrionHostingCare.php';
require_once __DIR__.'/../OrionHostingStore.php';
require_once __DIR__.'/../OrionHostingWatch.php';
require_once __DIR__.'/../OrionHostingProxy.php';

Route::post('/pay/nowpayments', fn () => abort(404));
Route::get('/drive/callback', fn (Request $request) => OrionHostingStore::driveBack($request));
