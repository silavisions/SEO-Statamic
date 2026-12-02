<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Facades\Stache;

/**
 * Page-level hreflang on a real multisite: what sila.vision wrapped the
 * package's strategy in a decorator for.
 */
final class HreflangTest extends HeadTestCase
{
    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('statamic.system.multisite', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Site::setSites([
            'en' => ['name' => 'English', 'url' => 'http://localhost/en/', 'locale' => 'en_US', 'lang' => 'en'],
            'ar' => ['name' => 'Arabic', 'url' => 'http://localhost/ar/', 'locale' => 'ar_EG', 'lang' => 'ar'],
        ]);
        Blueprint::make('service')->setNamespace('collections.services')->setContents([
            'fields' => [['handle' => 'title', 'field' => ['type' => 'text']], ['import' => 'silaseo::seo']],
        ])->save();
        Collection::make('services')->sites(['en', 'ar'])->routes('{slug}')->template('page')->layout('layout')->save();

        $pair = function (string $slug, array $ar, array $en): void {
            $origin = Entry::make()->collection('services')->locale('ar')->slug($slug)->data($ar);
            $origin->save();
            Entry::make()->collection('services')->locale('en')->origin($origin->id())->slug($slug)->data($en)->save();
        };
        $pair('design', ['title' => 'تصميم'], ['title' => 'Design']);
        $pair('hidden', ['title' => 'مخفي', 'seo_noindex' => true], ['title' => 'Hidden', 'seo_noindex' => true]);
        $pair('draft-translation', ['title' => 'صفحة'], []); // English created, never translated
        $pair('home', ['title' => 'الرئيسية'], ['title' => 'Home']);
        Stache::clear();
    }

    /** @return array<string,string> */
    private function alternates(string $path): array
    {
        preg_match_all('#<link rel="alternate" href="([^"]+)" hreflang="([^"]+)"#', $this->get($path)->assertOk()->getContent(), $m);
        $this->app->forgetScopedInstances();

        return array_combine($m[2], $m[1]);
    }

    public function test_defaults_locale_codes_and_the_first_site_as_x_default(): void
    {
        self::assertSame(
            ['en-US' => 'http://localhost/en/design', 'ar-EG' => 'http://localhost/ar/design', 'x-default' => 'http://localhost/en/design'],
            $this->alternates('/en/design'),
        );
    }

    public function test_language_codes_and_an_x_default_site(): void
    {
        config(['silaseo.hreflang.codes' => 'language', 'silaseo.hreflang.x_default' => 'ar']);

        self::assertSame(
            ['en' => 'http://localhost/en/design', 'ar' => 'http://localhost/ar/design', 'x-default' => 'http://localhost/ar/design'],
            $this->alternates('/ar/design'),
        );
    }

    public function test_untranslated_localizations_are_not_advertised(): void
    {
        self::assertSame([], $this->alternates('/ar/draft-translation'));
    }

    public function test_the_home_page_points_at_the_site_roots(): void
    {
        config(['silaseo.hreflang.codes' => 'language']);

        self::assertSame(
            ['en' => 'http://localhost/en', 'ar' => 'http://localhost/ar', 'x-default' => 'http://localhost/en'],
            $this->alternates('/en/home'),
        );
    }

    public function test_a_page_noindexed_in_its_own_right_links_no_translations(): void
    {
        self::assertSame([], $this->alternates('/ar/hidden'));
    }

    public function test_a_language_kept_out_as_a_whole_keeps_its_alternates(): void
    {
        config(['silaseo.indexing.noindex_locales' => ['en']]);

        self::assertArrayHasKey('ar-EG', $this->alternates('/en/design'));
    }
}
