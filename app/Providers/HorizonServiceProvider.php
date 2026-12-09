<?php

namespace App\Providers;

use App\Http\Middleware\AuthorizeHorizonAccess;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    /**
     * Access is enforced by the AuthorizeHorizonAccess route middleware
     * (basic auth / IP allowlist), since this service has no users.
     *
     * @see AuthorizeHorizonAccess
     */
    protected function authorization(): void
    {
        Horizon::auth(fn (): bool => true);
    }
}
