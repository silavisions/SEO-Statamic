<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

/**
 * What decides whether a page may be indexed and its links followed: the entry's
 * toggles today, the site-wide policy below.
 */
final class IndexingTest extends HeadTestCase
{
    public function test_nofollow_toggle_alone_keeps_the_page_indexable(): void
    {
        $this->makeEntry('links', ['title' => 'Links', 'seo_nofollow' => true]);

        $html = $this->get('/links')->assertOk()->getContent();

        self::assertStringContainsString('<meta name="robots" content="nofollow">', $html);
        self::assertStringContainsString('rel="canonical"', $html);
    }

    public function test_noindex_and_nofollow_together_drop_the_canonical(): void
    {
        $this->makeEntry('thanks', ['title' => 'Thanks', 'seo_noindex' => true, 'seo_nofollow' => true]);

        $html = $this->get('/thanks')->assertOk()->getContent();

        self::assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $html);
        self::assertStringNotContainsString('rel="canonical"', $html);
    }

    public function test_the_shipped_fieldset_lists_both_toggles(): void
    {
        $fields = \Statamic\Facades\Blueprint::find('collections.pages.page')->fields()->all();

        self::assertTrue((bool) $fields->get('seo_noindex')->get('listable'));
        self::assertTrue((bool) $fields->get('seo_nofollow')->get('listable'));
    }

    public function test_a_forced_path_is_noindex_nofollow_even_with_the_toggle_off(): void
    {
        config(['silaseo.indexing.noindex_paths' => ['#^thank-?you#i']]);
        $this->makeEntry('thank-you-for-order', ['title' => 'Thanks', 'seo_noindex' => false]);
        $this->makeEntry('pricing', ['title' => 'Pricing']);

        self::assertStringContainsString(
            '<meta name="robots" content="noindex, nofollow">',
            $this->get('/thank-you-for-order')->assertOk()->getContent(),
        );
        $this->app->forgetScopedInstances(); // a new request, as under FPM/Octane
        self::assertStringNotContainsString('name="robots"', $this->get('/pricing')->assertOk()->getContent());
    }

    public function test_an_excluded_locale_is_noindex_but_followed(): void
    {
        config(['silaseo.indexing.noindex_locales' => ['DEFAULT']]);
        $this->makeEntry('about', ['title' => 'About']);

        self::assertStringContainsString(
            '<meta name="robots" content="noindex, follow">',
            $this->get('/about')->assertOk()->getContent(),
        );
    }

    public function test_an_invalid_pattern_is_ignored(): void
    {
        config(['silaseo.indexing.noindex_paths' => ['#(unclosed']]);
        $this->makeEntry('about', ['title' => 'About']);

        self::assertStringNotContainsString('name="robots"', $this->get('/about')->assertOk()->getContent());
    }

    public function test_policy_pages_stay_out_of_the_sitemap(): void
    {
        config(['silaseo.indexing.noindex_paths' => ['#^thank-?you#i']]);
        $this->makeEntry('thank-you', ['title' => 'Thanks']);
        $this->makeEntry('pricing', ['title' => 'Pricing']);

        $xml = (string) app()->call([app(\SilaSeo\Statamic\Http\Controllers\SitemapController::class), '__invoke'])->getContent();

        self::assertStringContainsString('/pricing</loc>', $xml);
        self::assertStringNotContainsString('/thank-you</loc>', $xml);
    }
}
