<?php

namespace Atwx\NginxCache;

use Psr\Log\LoggerInterface;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\Director;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Versioned\Versioned;
use TractorCow\Fluent\Extension\FluentExtension;
use TractorCow\Fluent\Model\Locale;
use TractorCow\Fluent\State\FluentState;

/**
 * Tells the server which cached URLs to refresh.
 *
 * The cache belongs to nginx and the refresh runs as root (nginx-cache-purge@<site>.service, script
 * server/nginx-cache-purge); the app only appends lines to the trigger file NGINX_CACHE_PURGE_FILE,
 * which a systemd path unit watches:
 *
 *   https://host/path   refresh this URL in place (fetched past the cache, the new response
 *                       replaces the old one; dropped when it is no longer cacheable, e.g. a 404)
 *   all                 refresh every URL of the sitemap in place, drop all other entries
 *   deploy <release>    after a deploy: wait until <release> is live, empty the cache, warm the sitemap
 *
 * Lines are collected during the request and written once at its end, so publishing a page with
 * all its elements and files triggers one run.
 */
class NginxCache
{
    use Configurable;
    use Injectable;

    /**
     * What a publish refreshes: "all" (every page; fine for sites with a few hundred URLs) or
     * "page" (the published page in all its locales, plus what updateNginxCacheUrls adds).
     */
    private static string $publish_scope = 'all';

    /**
     * Classes without Versioned whose changes are visible on the site (subclasses included):
     * writing or deleting one refreshes like a publish. Other unversioned writes (Member,
     * LoginAttempt, ...) leave the cache alone.
     */
    private static array $purge_on_write = [
        \SilverStripe\SiteConfig\SiteConfig::class,
    ];

    /** @var array<string, true> lines in order of arrival */
    private array $lines = [];

    private bool $shutdownRegistered = false;

    public static function ttl(): int
    {
        return (int) Environment::getEnv('NGINX_CACHE_TTL');
    }

    public static function triggerFile(): string
    {
        return (string) Environment::getEnv('NGINX_CACHE_PURGE_FILE');
    }

    public static function isEnabled(): bool
    {
        return static::triggerFile() !== '';
    }

    /**
     * Refresh these URLs (absolute, or relative to the site's base URL) first.
     */
    public function refresh(string ...$urls): static
    {
        foreach ($urls as $url) {
            $url = trim($url);
            if ($url === '' || preg_match('/\s/', $url)) {
                continue;
            }
            $this->add(Director::absoluteURL($url) ?: $url);
        }
        return $this;
    }

    public function refreshAll(): static
    {
        return $this->add('all');
    }

    /**
     * After a code deploy: cached pages point to the old build's assets, so the cache is emptied
     * once $releaseDir is the live release.
     */
    public function deploy(string $releaseDir): static
    {
        return $this->add('deploy ' . (realpath($releaseDir) ?: $releaseDir));
    }

    /**
     * The URLs of a page in every locale it has (Fluent), live version first, else draft (an
     * unpublished page: its old URL must go from the cache).
     *
     * @return string[]
     */
    public function urlsForPage(SiteTree $page): array
    {
        $urls = [$page->AbsoluteLink()];
        if (class_exists(Locale::class) && $page->hasExtension(FluentExtension::class)) {
            foreach (Locale::getCached() as $locale) {
                FluentState::singleton()->withState(function (FluentState $state) use ($locale, $page, &$urls) {
                    $state->setLocale($locale->Locale);
                    foreach ([Versioned::LIVE, Versioned::DRAFT] as $stage) {
                        $localised = Versioned::get_by_stage($page->ClassName, $stage)->byID($page->ID);
                        if ($localised) {
                            $urls[] = $localised->AbsoluteLink();
                            return;
                        }
                    }
                });
            }
        }
        return array_values(array_unique($urls));
    }

    /** @return string[] */
    public function pending(): array
    {
        return array_keys($this->lines);
    }

    /**
     * Appends the collected lines to the trigger file (under a lock: the server takes the file's
     * content under the same lock). Called at the end of the request.
     */
    public function write(): void
    {
        $file = static::triggerFile();
        if ($file === '' || !$this->lines) {
            return;
        }
        $content = implode("\n", array_keys($this->lines)) . "\n";
        $this->lines = [];
        if (@file_put_contents($file, $content, FILE_APPEND | LOCK_EX) === false) {
            Injector::inst()->get(LoggerInterface::class)->warning('nginx cache: cannot write ' . $file);
        }
    }

    private function add(string $line): static
    {
        if (!static::isEnabled()) {
            return $this;
        }
        $this->lines[$line] = true;
        if (!$this->shutdownRegistered) {
            $this->shutdownRegistered = true;
            register_shutdown_function(fn () => $this->write());
        }
        return $this;
    }
}
