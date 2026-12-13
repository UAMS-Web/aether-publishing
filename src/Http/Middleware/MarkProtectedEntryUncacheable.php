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
     * Request attribute set when the page showed something only some visitors may see.
     */
    public const string PER_VISITOR_ATTRIBUTE = 'uams.publishing.per_visitor';

    /**
     * Keep the page being rendered out of the static cache, because what it shows depends on who asked.
     *
     * The gate marks an entry's own page. This covers every other page that offers a
     * editors-only or restricted entry to someone who may read it, such as a listing or a
     * menu: the cache keys on the URL alone and would serve that page to everyone.
     */
    public static function varyByVisitor(): void
    {
        request()->attributes->set(self::PER_VISITOR_ATTRIBUTE, true);
    }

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

        if ($request->attributes->get(self::PER_VISITOR_ATTRIBUTE) === true) {
            $response->headers->set('X-Statamic-Uncacheable', 'true');
        }

        return $response;
    }
}
