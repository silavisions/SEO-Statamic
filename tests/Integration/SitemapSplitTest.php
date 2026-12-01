<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Facades\Stache;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\Term;

/**
 * The sitemap index (one sitemap per site), taxonomy term pages, and the
 * collection / path filters -- what silaeng used pecotamic and a hand-written
 * index controller for.
 */
final class SitemapSplitTest extends HeadTestCase
{
    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('silaseo.sitemap.enabled', true);
        $app['config']->set('statamic.system.multisite', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Site::setSites([
            'ar' => ['name' => 'Arabic', 'url' => 'http://localhost/ar/', 'locale' => 'ar_SA', 'lang' => 'ar'],
            'en' => ['name' => 'English', 'url' => 'http://localhost/en/', 'locale' => 'en_US', 'lang' => 'en'],
        ]);

        Blueprint::make('service')->setNamespace('collections.services')->setContents([
            'fields' => [['handle' => 'title', 'field' => ['type' => 'text']], ['import' => 'silaseo::seo']],
        ])->save();
        Collection::make('services')->sites(['ar', 'en'])->routes('services/{slug}')->save();

        $origin = Entry::make()->collection('services')->locale('ar')->slug('design')->data(['title' => 'تصميم']);
        $origin->save();
        Entry::make()->collection('services')->locale('en')->origin($origin->id())->slug('design')->data(['title' => 'Design'])->save();
        Entry::make()->collection('services')->locale('ar')->slug('checkout')->data(['title' => 'الدفع'])->save();
        Stache::clear();
    }

    private function xml(string $path): \DOMDocument
    {
        $res = $this->get($path)->assertOk();
        self::assertStringContainsString('application/xml', (string) $res->headers->get('Content-Type'));
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadXML($res->getContent()), "{$path} is not valid XML");

        return $doc;
    }

    /** @return list<string> */
    private function locs(string $path): array
    {
        return array_map(static fn ($n) => $n->textContent, iterator_to_array($this->xml($path)->getElementsByTagName('loc')));
    }

    public function test_split_sitemap_is_an_index_of_one_sitemap_per_site(): void
    {
        config(['silaseo.sitemap.split' => true]);

        $doc = $this->xml('/sitemap.xml');
        self::assertSame('sitemapindex', $doc->documentElement->localName);
        self::assertSame(['http://localhost/sitemaps/ar.xml', 'http://localhost/sitemaps/en.xml'], $this->locs('/sitemap.xml'));

        $en = $this->xml('/sitemaps/en.xml');
        $locs = array_map(static fn ($n) => $n->textContent, iterator_to_array($en->getElementsByTagName('loc')));
        self::assertSame(['http://localhost/en/services/design'], $locs, 'only the English site');

        $alternates = [];
        foreach ($en->getElementsByTagNameNS('http://www.w3.org/1999/xhtml', 'link') as $link) {
            $alternates[$link->getAttribute('hreflang')] = $link->getAttribute('href');
        }
        self::assertSame('http://localhost/ar/services/design', $alternates['ar'] ?? null, 'alternates still cross sites');

        self::assertContains('http://localhost/ar/services/design', $this->locs('/sitemaps/ar.xml'));
        $this->get('/sitemaps/fr.xml')->assertNotFound();
    }

    public function test_restricted_sites_and_excluded_paths(): void
    {
        config([
            'silaseo.sitemap.split' => true,
            'silaseo.sitemap.sites' => ['ar'],
            'silaseo.sitemap.exclude_paths' => ['#(^|/)checkout$#'],
        ]);

        self::assertSame(['http://localhost/sitemaps/ar.xml'], $this->locs('/sitemap.xml'));
        $this->get('/sitemaps/en.xml')->assertNotFound();
        self::assertNotContains('http://localhost/ar/services/checkout', $this->locs('/sitemaps/ar.xml'));
    }

    public function test_collection_filter_and_taxonomy_terms(): void
    {
        Taxonomy::make('topics')->sites(['ar', 'en'])->save();
        Term::make()->taxonomy('topics')->slug('branding')->data(['title' => 'Branding'])->save();
        Term::make()->taxonomy('topics')->slug('hidden-topic')->data(['title' => 'Hidden', 'seo_noindex' => true])->save();
        Stache::clear();

        $before = $this->locs('/sitemap.xml');
        self::assertEmpty(array_filter($before, static fn ($l) => str_contains($l, 'topics')), 'taxonomies are opt-in');

        config(['silaseo.sitemap.taxonomies' => ['topics'], 'silaseo.sitemap.collections' => ['pages']]);
        \SilaSeo\Statamic\Http\Controllers\SitemapController::flush();

        $locs = $this->locs('/sitemap.xml');
        self::assertContains('http://localhost/ar/topics/branding', $locs);
        self::assertContains('http://localhost/en/topics/branding', $locs);
        self::assertNotContains('http://localhost/ar/topics/hidden-topic', $locs);
        self::assertEmpty(array_filter($locs, static fn ($l) => str_contains($l, 'services')), 'only the listed collections');
    }
}
