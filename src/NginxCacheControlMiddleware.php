<?php

namespace Atwx\NginxCache;

use SilverStripe\Control\HTTPResponse;
use SilverStripe\Control\Middleware\HTTPCacheControlMiddleware;

/**
 * Lets nginx's fastcgi cache store a response only when Silverstripe itself says it is public.
 *
 * Replaces HTTPCacheControlMiddleware through the Injector. Once the framework has settled the
 * cache state (forms with a security token, Security pages and flush disable the cache, session
 * data makes it private, errors and redirects are never cached), a response that is still public
 * gets "X-Accel-Expires: <NGINX_CACHE_TTL>". nginx caches nothing without that header (the vhost
 * sets no fastcgi_cache_valid), hides it from the client, and never stores responses with
 * Set-Cookie. After the TTL nginx serves the cached copy while it refreshes it in the background.
 */
class NginxCacheControlMiddleware extends HTTPCacheControlMiddleware
{
    public function generateHeadersFor(HTTPResponse $response)
    {
        $headers = parent::generateHeadersFor($response);
        $ttl = NginxCache::ttl();
        if ($ttl > 0
            && $this->getState() === HTTPCacheControlMiddleware::STATE_PUBLIC
            && $response->getStatusCode() === 200
            && !$this->hasOwnRestriction($response)
        ) {
            $headers['X-Accel-Expires'] = (string) $ttl;
        }
        return $headers;
    }

    /**
     * A controller that sets its own Cache-Control (e.g. "private, no-store" on a password-protected
     * page) keeps it: applyToResponse() does not overwrite that header, and nginx must not cache
     * the response either, since X-Accel-Expires would take priority over it.
     */
    private function hasOwnRestriction(HTTPResponse $response): bool
    {
        $own = (string) $response->getHeader('Cache-Control');
        return $own !== '' && preg_match('/\b(private|no-store|no-cache)\b|max-age=0\b/i', $own) === 1;
    }
}
