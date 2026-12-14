<?php

// Orion Subdomains: when a server is deleted, its name is taken out of the domain again.
// Every 5 minutes: the TCPShield router's list, and the switch to direct names when TCPShield fails.

require_once __DIR__.'/../OrionSubdomains.php';

\Illuminate\Support\Facades\Event::listen(\App\Events\Server\Deleting::class, function ($event): void {
    try {
        OrionSubdomains::forget($event->server);
    } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::warning('orion-subdomains: could not remove the name of a deleted server: '.$e->getMessage());
    }
});

$orionSubdomainJobs = function (\Illuminate\Console\Scheduling\Schedule $schedule): void {
    $schedule->call(function (): void {
        OrionSubdomains::check();
    })->name('orion-subdomains-check')->everyFiveMinutes()->withoutOverlapping(10);
};
if (app()->resolved(\Illuminate\Console\Scheduling\Schedule::class)) {
    $orionSubdomainJobs(app(\Illuminate\Console\Scheduling\Schedule::class));
} else {
    app()->afterResolving(\Illuminate\Console\Scheduling\Schedule::class, $orionSubdomainJobs);
}
