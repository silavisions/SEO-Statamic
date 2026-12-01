<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

use Illuminate\Support\Facades\File;
use SilaSeo\Laravel\SilaSeoServiceProvider;
use SilaSeo\Statamic\ServiceProvider;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Stache;
use Statamic\Testing\AddonTestCase;

/**
 * Boots a real Statamic (the dev-vendor version, currently 6.x) with this addon,
 * so behaviour that only exists inside Statamic -- fieldset namespaces, globals,
 * the Cascade, blueprints, CP forms -- is tested for real instead of with fakes.
 *
 * Every test gets its own empty content + blueprint directory under the system
 * temp dir; nothing is written into the repository.
 */
abstract class IntegrationTestCase extends AddonTestCase
{
    protected string $addonServiceProvider = ServiceProvider::class;

    protected string $sandbox;

    protected function getPackageProviders($app)
    {
        return [...parent::getPackageProviders($app), SilaSeoServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $this->sandbox = sys_get_temp_dir() . '/silaseo-it-' . bin2hex(random_bytes(6));
        File::ensureDirectoryExists($this->sandbox);

        $content = $this->sandbox . '/content';
        $stores = [
            'taxonomies' => 'taxonomies', 'terms' => 'taxonomies',
            'collections' => 'collections', 'entries' => 'collections',
            'navigation' => 'navigation', 'globals' => 'globals', 'global-variables' => 'globals',
            'asset-containers' => 'assets', 'nav-trees' => 'structures/navigation',
            'collection-trees' => 'structures/collections', 'form-submissions' => 'submissions',
        ];
        foreach ($stores as $store => $dir) {
            $app['config']->set("statamic.stache.stores.{$store}.directory", "{$content}/{$dir}");
        }
        $app['config']->set('statamic.stache.stores.users.directory', $this->sandbox . '/users');
        $app['config']->set('statamic.editions.pro', true);
        $app['config']->set('app.url', 'https://example.test');
        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();

        Blueprint::setDirectory($this->sandbox . '/blueprints');
        Stache::clear();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->sandbox);

        parent::tearDown();
    }
}
