<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\App;
use App\Core\Middleware;
use App\Core\Request;
use App\Core\Response;
use App\Exceptions\TokenMismatchException;
use Closure;

/**
 * Rejects state-changing requests without a valid per-session CSRF token.
 * The only exceptions are the routes named in EXCEPT: machine-to-machine endpoints that carry no session and are
 * authenticated by their own signature (marketplace webhooks verify an HMAC over the raw body).
 */
final class VerifyCsrfToken implements Middleware
{
    public const EXCEPT = ['integrations.webhooks.receive'];

    public function handle(Request $request, Closure $next, ?string $parameter = null): Response
    {
        if (in_array($request->attributes['route'] ?? null, self::EXCEPT, true)) {
            return $next($request);
        }
        if (in_array($request->method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $sent = $request->post['_csrf'] ?? $request->header('X-CSRF-Token');
            $expected = App::session()->token();
            if (!is_string($sent) || $expected === '' || !hash_equals($expected, $sent)) {
                throw new TokenMismatchException();
            }
        }
        return $next($request);
    }
}
