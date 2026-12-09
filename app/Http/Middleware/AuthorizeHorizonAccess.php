<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the Horizon dashboard with basic auth from env and/or an IP
 * allowlist. When both are configured both must pass; when neither is
 * configured the dashboard stays closed.
 */
class AuthorizeHorizonAccess
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $username = config('watcher.horizon.username');
        $password = config('watcher.horizon.password');

        /** @var list<string> $allowedIps */
        $allowedIps = config()->array('watcher.horizon.allowed_ips');

        $basicAuthConfigured = is_string($username) && $username !== '' && is_string($password) && $password !== '';

        if (! $basicAuthConfigured && $allowedIps === []) {
            abort(403);
        }

        if ($allowedIps !== [] && ! IpUtils::checkIp((string) $request->ip(), $allowedIps)) {
            abort(403);
        }

        if ($basicAuthConfigured && ! (
            hash_equals($username, (string) $request->getUser())
            && hash_equals($password, (string) $request->getPassword())
        )) {
            return response('Unauthorized.', 401, ['WWW-Authenticate' => 'Basic realm="Horizon"']);
        }

        return $next($request);
    }
}
