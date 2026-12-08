<?php

namespace Pterodactyl\Http\Middleware;

use Illuminate\Http\Request;

/** Test stub: the panel's 2FA requirement. Passes everyone here; only its presence on the routes is tested. */
class RequireTwoFactorAuthentication
{
    public function handle(Request $request, \Closure $next): mixed
    {
        return $next($request);
    }
}
