<?php

// Orion Avatar Fix. A member can pick an animated avatar on the Account page. Its picture
// address then ends in "...&animationVariant=medium". A server's Users page adds "?s=400" to
// the end of every picture address (a size, meant for another picture service), which turns
// that ending into "medium?s=400". The picture service refuses that, and the page shows a
// broken picture.
//
// The repair: in the answers the panel gives to that Users page, such an address gets a
// harmless extra piece at the end ("&v=1"). The page's "?s=400" then lands on that piece and
// the picture loads, the same picture as everywhere else. Nothing else is changed.
//
// If a later version of the panel repairs this itself, this add-on can simply be removed:
//   sudo docker compose exec panel php artisan extensions:remove orion-avatar-fix

if (app()->runningInConsole()) {
    return;
}

\Illuminate\Support\Facades\Event::listen(
    \Illuminate\Foundation\Http\Events\RequestHandled::class,
    function ($event): void {
        try {
            if (! $event->request->is('api/client/servers/*/users*')) {
                return;
            }
            $response = $event->response;
            if (! $response instanceof \Illuminate\Http\JsonResponse) {
                return;
            }
            $data = $response->getData(true);
            if (! is_array($data)) {
                return;
            }
            $changed = false;
            array_walk_recursive($data, function (&$value, $key) use (&$changed): void {
                if ($key === 'image' && is_string($value)
                    && str_contains($value, 'api.dicebear.com')
                    && str_contains($value, 'animationVariant=')
                    && ! str_ends_with($value, '&v=1')) {
                    $value .= '&v=1';
                    $changed = true;
                }
            });
            if ($changed) {
                $response->setData($data);
            }
        } catch (\Throwable $e) {
            // Never let a cosmetic repair break the page.
        }
    }
);
