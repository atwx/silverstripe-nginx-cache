<?php

namespace Atwx\NginxCache;

use SilverStripe\Control\Director;
use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Run at the end of the deploy script: vendor/bin/sake tasks:nginx-cache-deploy
 *
 * Cached pages reference the old build's assets, so the server empties the cache once this
 * release is live (with zero-downtime deploys the switch comes after the script) and warms it
 * from the sitemap. Extensions can add URLs to warm first through updateNginxCacheDeployUrls().
 */
class DeployTask extends BuildTask
{
    protected static string $commandName = 'nginx-cache-deploy';

    protected string $title = 'nginx cache: empty after deploy';

    protected static string $description = 'Queues emptying the nginx page cache once this release is live';

    private static array $permissions_for_browser_execution = [
        'ADMIN',
    ];

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        if (!NginxCache::isEnabled()) {
            $output->writeln('NGINX_CACHE_PURGE_FILE is not set, nothing to do');
            return Command::SUCCESS;
        }
        $urls = [];
        $this->extend('updateNginxCacheDeployUrls', $urls);
        $cache = NginxCache::singleton()->deploy(Director::baseFolder())->refresh(...$urls);
        $lines = $cache->pending();
        $cache->write();
        $output->writeln('Queued: ' . implode(', ', $lines));
        return Command::SUCCESS;
    }
}
