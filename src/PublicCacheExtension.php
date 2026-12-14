<?php

namespace Atwx\NginxCache;

use SilverStripe\Control\Middleware\HTTPCacheControlMiddleware;
use SilverStripe\Core\Extension;

/**
 * Marks front-end pages as publicly cacheable. Not forced: anything on the page that must not be
 * shared (a form with a security token, session data, an error or redirect) still downgrades the
 * state to private or disabled, see NginxCacheControlMiddleware.
 *
 * @extends Extension<\SilverStripe\CMS\Controllers\ContentController>
 */
class PublicCacheExtension extends Extension
{
    protected function onAfterInit(): void
    {
        if (NginxCache::ttl() <= 0) {
            return;
        }
        $request = $this->getOwner()->getRequest();
        if (!$request->isGET() && !$request->isHEAD()) {
            return;
        }
        HTTPCacheControlMiddleware::singleton()->publicCache();
    }
}
