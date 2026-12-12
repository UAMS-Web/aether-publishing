<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Publishing\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Statamic\StaticCaching\Middleware\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps a private or unlocked password-protected entry out of Statamic's static cache.
 *
 * {@see ProtectEntry} gates the request in front of {@see Cache} and records what it
 * let through on the request. This middleware runs inside {@see Cache}, so the
 * `X-Statamic-Private` and `X-Statamic-Protected` headers it sets are on the response
 * before the cache decides whether to store the page (UAMS-Web/uams-statamic#1929).
 */
final class MarkProtectedEntryUncacheable
{
    /**
     * Add the cache-skip headers for the gates the entry passed.
     *
     * @param  Request  $request  The incoming frontend request
     * @param  Closure(Request): Response  $next  The rest of the pipeline
     * @return Response The response, with the matching headers when the entry is gated
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->attributes->get(ProtectEntry::PRIVATE_ATTRIBUTE) === true) {
            $response->headers->set('X-Statamic-Private', 'true');
        }

        if ($request->attributes->get(ProtectEntry::PROTECTED_ATTRIBUTE) === true) {
            $response->headers->set('X-Statamic-Protected', 'true');
        }

        return $response;
    }
}
