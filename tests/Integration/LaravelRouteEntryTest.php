<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

use Illuminate\Support\Facades\Route;
use SilaSeo\Statamic\CurrentPageSeo;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Facades\Stache;

/**
 * A multisite whose sites live under /ar/ and /en/ and serves some pages from
 * Laravel routes (silaeng): the head still takes its SEO from the entry at the
 * same address, and the site root from the site's `home` entry.
 */
final class LaravelRouteEntryTest extends HeadTestCase
{
    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('statamic.system.multisite', true);
        $app['config']->set('statamic.routes.enabled', false);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Site::setSites([
            'ar' => ['name' => 'Arabic', 'url' => 'http://localhost/ar/', 'locale' => 'ar_EG', 'lang' => 'ar'],
            'en' => ['name' => 'English', 'url' => 'http://localhost/en/', 'locale' => 'en_US', 'lang' => 'en'],
        ]);
        Collection::find('pages')->sites(['ar', 'en'])->save();

        foreach (['careers' => 'الوظائف', 'home' => 'الرئيسية'] as $slug => $title) {
            Entry::make()->collection('pages')->blueprint('page')->locale('ar')->slug($slug)
                ->data(['title' => $title, 'seo_title' => $title . ' | سيلا'])->save();
        }
        Stache::clear();

        foreach (['/ar', '/ar/careers', '/ar/pricing'] as $path) {
            Route::get($path, static fn () => view('bladepage'));
        }
    }

    private function title(string $path): ?string
    {
        $html = $this->get($path)->assertOk()->getContent();
        $this->app->forgetScopedInstances();

        return preg_match('#<title>(.*?)</title>#', $html, $m) ? $m[1] : null;
    }

    public function test_a_laravel_route_takes_the_seo_of_the_entry_at_its_address(): void
    {
        self::assertStringStartsWith('الوظائف | سيلا', (string) $this->title('/ar/careers'));
    }

    public function test_the_site_root_takes_the_seo_of_the_home_entry(): void
    {
        self::assertStringStartsWith('الرئيسية | سيلا', (string) $this->title('/ar'));
    }

    public function test_a_route_with_no_entry_keeps_the_page_defaults(): void
    {
        self::assertStringNotContainsString('سيلا', (string) $this->title('/ar/pricing'));
    }

    public function test_the_site_prefix_is_stripped_only_at_a_segment_boundary(): void
    {
        self::assertSame('/careers', CurrentPageSeo::siteRelativeUri('/ar/careers', 'http://localhost/ar/'));
        self::assertSame('/', CurrentPageSeo::siteRelativeUri('/ar', '/ar/'));
        self::assertSame('/arabic', CurrentPageSeo::siteRelativeUri('/arabic', '/ar/'));
        self::assertSame('/about', CurrentPageSeo::siteRelativeUri('/about', 'https://example.com/'));
    }
}
