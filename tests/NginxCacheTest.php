<?php

namespace Atwx\NginxCache\Tests;

use Atwx\NginxCache\DeployTask;
use Atwx\NginxCache\NginxCache;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\Director;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\Security\Member;
use SilverStripe\SiteConfig\SiteConfig;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class NginxCacheTest extends SapphireTest
{
    protected $usesDatabase = true;

    private string $trigger;

    private array $env = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->trigger = tempnam(sys_get_temp_dir(), 'nginx-cache-test');
        foreach (['NGINX_CACHE_TTL' => '300', 'NGINX_CACHE_PURGE_FILE' => $this->trigger] as $name => $value) {
            $this->env[$name] = Environment::getEnv($name);
            Environment::setEnv($name, $value);
        }
        Injector::inst()->registerService(new NginxCache(), NginxCache::class);
    }

    protected function tearDown(): void
    {
        NginxCache::singleton()->write();
        @unlink($this->trigger);
        foreach ($this->env as $name => $value) {
            Environment::setEnv($name, $value);
        }
        parent::tearDown();
    }

    public function testLinesAreUniqueAbsoluteAndAppended(): void
    {
        file_put_contents($this->trigger, "earlier\n");
        NginxCache::singleton()->refresh('/a', 'https://example.org/b', '/a', '', 'with space')->refreshAll();

        $this->assertSame(
            [Director::absoluteURL('/a'), 'https://example.org/b', 'all'],
            NginxCache::singleton()->pending()
        );
        NginxCache::singleton()->write();
        $this->assertSame(
            "earlier\n" . Director::absoluteURL('/a') . "\nhttps://example.org/b\nall\n",
            file_get_contents($this->trigger)
        );
        $this->assertSame([], NginxCache::singleton()->pending());
    }

    public function testNothingQueuedWithoutTriggerFile(): void
    {
        Environment::setEnv('NGINX_CACHE_PURGE_FILE', '');
        NginxCache::singleton()->refreshAll();
        $this->assertSame([], NginxCache::singleton()->pending());
    }

    public function testDeployLineNamesTheRelease(): void
    {
        NginxCache::singleton()->deploy(Director::baseFolder());
        $this->assertSame(['deploy ' . realpath(Director::baseFolder())], NginxCache::singleton()->pending());
    }

    public function testDeployTaskWritesTheDeployLine(): void
    {
        $output = new BufferedOutput();
        $result = DeployTask::create()->run(new ArrayInput([]), new PolyOutput(PolyOutput::FORMAT_ANSI, wrappedOutput: $output));

        $this->assertSame(Command::SUCCESS, $result);
        $this->assertSame('deploy ' . realpath(Director::baseFolder()) . "\n", file_get_contents($this->trigger));
    }

    public function testPublishRefreshesEverythingByDefault(): void
    {
        $page = SiteTree::create(['Title' => 'Cache test', 'URLSegment' => 'cache-test']);
        $page->write();
        $page->publishSingle();

        $this->assertSame(['all'], NginxCache::singleton()->pending());
    }

    public function testPublishScopePageRefreshesThePageOnly(): void
    {
        NginxCache::config()->set('publish_scope', 'page');
        $page = SiteTree::create(['Title' => 'Cache test', 'URLSegment' => 'cache-test']);
        $page->write();
        $page->publishSingle();

        $pending = NginxCache::singleton()->pending();
        $this->assertContains($page->AbsoluteLink(), $pending);
        $this->assertNotContains('all', $pending);
    }

    public function testUnversionedWritesRefreshOnlyListedClasses(): void
    {
        Member::create(['Email' => 'cache-test@example.org'])->write();
        $this->assertSame([], NginxCache::singleton()->pending());

        $config = SiteConfig::current_site_config();
        $config->Title = 'Changed';
        $config->write();
        $this->assertSame(['all'], NginxCache::singleton()->pending());
    }
}
