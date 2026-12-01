<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

use SilaSeo\Statamic\Http\Controllers\SitemapController;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Stache;

final class SitemapTest extends HeadTestCase
{
    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('silaseo.sitemap.enabled', true);
    }

    /**
     * @return list<string>
     */
    private function locs(): array
    {
        $res = $this->get('/sitemap.xml')->assertOk();
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadXML($res->getContent()), 'not valid XML');

        return array_map(static fn ($n) => parse_url($n->textContent, PHP_URL_PATH) ?: '/', iterator_to_array($doc->getElementsByTagName('loc')));
    }

    public function test_only_indexable_pages_are_listed(): void
    {
        $this->makeEntry('visible', ['title' => 'Visible']);
        $this->makeEntry('hidden', ['title' => 'Hidden', 'seo_noindex' => true]);
        $this->makeEntry('draft', ['title' => 'Draft'], published: false);
        $this->makeEntry('copy', ['title' => 'Copy', 'seo_canonical' => 'https://example.com/original']);
        $this->makeEntry('self-canonical', ['title' => 'Self', 'seo_canonical' => '/Self-Canonical/']);
        $this->makeEntry('moved', ['title' => 'Moved']);
        GlobalSet::find('seo_settings')->inCurrentSite()
            ->set('redirects', [['from' => '/moved', 'to' => '/visible', 'status' => '301']])->save();
        Stache::clear();

        $locs = $this->locs();

        self::assertContains('/visible', $locs);
        self::assertContains('/self-canonical', $locs, 'a canonical to itself (any case/slashes) keeps the page');
        foreach (['/hidden', '/draft', '/copy', '/moved'] as $excluded) {
            self::assertNotContains($excluded, $locs, "{$excluded} must not be in the sitemap");
        }
    }

    public function test_the_sitemap_is_cached_and_rebuilt_when_an_entry_is_saved(): void
    {
        $this->makeEntry('first', ['title' => 'First']);
        self::assertContains('/first', $this->locs());
        $key = SitemapController::cacheKey();

        Entry::make()->collection('pages')->blueprint('page')->slug('second')->data(['title' => 'Second'])->save();

        self::assertNotSame($key, SitemapController::cacheKey(), 'saving an entry must invalidate the sitemap');
        self::assertContains('/second', $this->locs());
    }

    public function test_single_language_sites_get_no_hreflang_self_links(): void
    {
        $this->makeEntry('solo', ['title' => 'Solo']);

        $xml = $this->get('/sitemap.xml')->getContent();

        self::assertStringNotContainsString('hreflang="default"', $xml);
    }

    public function test_robots_txt_names_the_sitemap_with_an_absolute_url(): void
    {
        $body = $this->get('/robots.txt')->assertOk()->getContent();

        self::assertMatchesRegularExpression('#^Sitemap: https?://[^/]+/sitemap\.xml$#m', $body);
    }

    public function test_robots_txt_keeps_an_editor_supplied_sitemap_line(): void
    {
        GlobalSet::find('seo_settings')->inCurrentSite()
            ->set('robots_txt', "User-agent: *\nDisallow: /cp\nSitemap: https://cdn.example/map.xml")->save();
        Stache::clear();

        $body = $this->get('/robots.txt')->getContent();

        self::assertSame(1, preg_match_all('/^Sitemap:/mi', $body));
        self::assertStringContainsString('Disallow: /cp', $body);
    }
}
