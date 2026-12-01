<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

use Illuminate\Support\Facades\Route;
use SilaSeo\Statamic\Locale\LocaleStrategy;
use SilaSeo\Statamic\Locale\SessionLocaleStrategy;

/**
 * A single site whose language follows the visitor's session on the same URL,
 * with Arabic content in `_ar` twin fields (pro_co, lara_proonline).
 */
final class SessionLocaleTest extends HeadTestCase
{
    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('statamic.routes.enabled', false);
        $app['config']->set('silaseo.statamic.profile', 'twins');
        $app['config']->set('silaseo.statamic.profiles.twins', [
            'locale_strategy' => 'session',
            'suffixes' => ['ar' => '_ar', 'en' => ''],
            'suffixable' => ['title', 'description'],
            'fields' => ['title' => 'seo_title', 'description' => 'seo_description', 'robots' => 'seo_noindex'],
            'fallbacks' => ['title' => ['title']],
            'legacy_meta' => 'meta_tags',
        ]);
        $app['config']->set('silaseo.statamic.locales', ['en' => [], 'ar' => []]);
    }

    private function page(string $locale): string
    {
        Route::get('/course', static function () use ($locale) {
            app()->setLocale($locale); // what the site's locale middleware does

            return view('bladepage');
        })->middleware('web');

        return $this->get('/course')->assertOk()->getContent();
    }

    public function test_the_strategy_is_built_from_the_profile(): void
    {
        self::assertInstanceOf(SessionLocaleStrategy::class, app(LocaleStrategy::class));
    }

    public function test_arabic_visitors_get_the_ar_twins(): void
    {
        $this->makeEntry('course', [
            'title' => 'Accounting', 'title_ar' => 'محاسبة',
            'seo_description' => 'English description', 'seo_description_ar' => 'وصف عربي',
        ]);

        $html = $this->page('ar_SA');

        self::assertStringContainsString('<title>محاسبة', $html);
        self::assertStringContainsString('content="وصف عربي"', $html);
        self::assertStringNotContainsString('hreflang', $html, 'one URL for every language: no alternates');
        self::assertStringContainsString('"headline":"محاسبة"', $html, 'the schema uses the Arabic title too');
        self::assertStringNotContainsString('"headline":"Accounting"', $html);
    }

    public function test_english_visitors_get_the_bare_fields_and_an_empty_twin_falls_back(): void
    {
        $this->makeEntry('course', ['title' => 'Accounting', 'title_ar' => '', 'seo_description' => 'English description']);

        $html = $this->page('en');

        self::assertStringContainsString('<title>Accounting', $html);
        self::assertStringContainsString('content="English description"', $html);
    }

    public function test_the_app_locale_is_mapped_onto_the_configured_locales(): void
    {
        $strategy = new SessionLocaleStrategy(['en', 'ar']);

        app()->setLocale('AR-eg');
        self::assertSame('ar', $strategy->current());

        app()->setLocale('fr');
        self::assertSame('en', $strategy->current(), 'an unconfigured locale reads as the default');
    }

    public function test_hand_written_meta_tags_per_language_are_used_once(): void
    {
        config(['silaseo.statamic.schema_types' => ['pages' => 'Course']]);
        $this->makeEntry('course', [
            'title' => 'Accounting', 'title_ar' => 'محاسبة',
            'meta_tags' => '<script type="application/ld+json">{"@type":"Course","name":"Accounting EN"}</script>',
            'meta_tags_ar' => "<script type=\"application/ld+json\">{\"@type\":\"Course\",\"name\":\"محاسبة\"}</script>\nمحاسبة, دورات",
        ]);

        $html = $this->page('ar');

        self::assertSame(1, substr_count($html, '"@type":"Course"'));
        self::assertStringContainsString('"name":"محاسبة"', $html);
        self::assertStringNotContainsString('Accounting EN', $html);
        self::assertStringNotContainsString('"@type":"Article"', $html, 'the hand-written Course replaces the automatic one');
        self::assertStringNotContainsString('محاسبة, دورات', $html, 'loose text never reaches the head');
    }
}
