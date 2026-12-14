<?php

namespace Atwx\NginxCache;

use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\Extension;
use SilverStripe\Versioned\Versioned;

/**
 * Refreshes the nginx cache when live content changes.
 *
 * Versioned records (pages, elements, files, links) refresh when they are published, unpublished
 * or archived; draft saves do not touch the live site. Records without Versioned refresh on write
 * and delete, but only the classes in NginxCache.purge_on_write.
 *
 * What is refreshed depends on NginxCache.publish_scope: "all" refreshes every page, "page" only
 * the published page's URLs. Either way the record's extensions can name more URLs (refreshed
 * first) through updateNginxCacheUrls(array &$urls); with scope "page", a record that names no URL
 * at all (an element, a file, SiteConfig) refreshes everything.
 *
 * @extends Extension<\SilverStripe\ORM\DataObject>
 */
class PurgeExtension extends Extension
{
    protected function onAfterPublish(): void
    {
        $this->refresh();
    }

    protected function onAfterUnpublish(): void
    {
        $this->refresh();
    }

    protected function onAfterArchive(): void
    {
        $this->refresh();
    }

    protected function onAfterWrite(): void
    {
        $this->refreshIfListed();
    }

    protected function onAfterDelete(): void
    {
        $this->refreshIfListed();
    }

    private function refreshIfListed(): void
    {
        $owner = $this->getOwner();
        if ($owner->hasExtension(Versioned::class)) {
            return;
        }
        foreach ((array) NginxCache::config()->get('purge_on_write') as $class) {
            if ($owner instanceof $class) {
                $this->refresh();
                return;
            }
        }
    }

    private function refresh(): void
    {
        if (!NginxCache::isEnabled()) {
            return;
        }
        $cache = NginxCache::singleton();
        $owner = $this->getOwner();
        $pageScope = NginxCache::config()->get('publish_scope') === 'page';

        $urls = $pageScope && $owner instanceof SiteTree ? $cache->urlsForPage($owner) : [];
        $owner->extend('updateNginxCacheUrls', $urls);

        $cache->refresh(...$urls);
        if (!$pageScope || !$urls) {
            $cache->refreshAll();
        }
    }
}
