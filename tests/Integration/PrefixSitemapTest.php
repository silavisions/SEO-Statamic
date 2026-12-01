<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

/**
 * A single site whose languages are URL prefixes (Arabic at /, English under
 * /en/, lara_proonline and silaeng): every page is listed once per language,
 * cross-linked with the same hreflang set the page's head emits.
 */
final class PrefixSitemapTest extends HeadTestCase
{
    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('silaseo.sitemap.enabled', true);
        $app['config']->set('silaseo.statamic.profile', 'prefixed');
        $app['config']->set('silaseo.statamic.profiles.prefixed', [
            'locale_strategy' => 'prefix',
            'suffixes' => ['ar' => '_ar', 'en' => ''],
            'suffixable' => ['title', 'description'],
            'fields' => ['title' => 'seo_title', 'description' => 'seo_description', 'robots' => 'seo_noindex'],
            'fallbacks' => ['title' => ['title']],
        ]);
        $app['config']->set('silaseo.statamic.locales', [
            'ar' => ['prefix' => '', 'hreflang' => 'ar', 'x_default' => true],
            'en' => ['prefix' => 'en', 'hreflang' => 'en'],
        ]);
    }

    private function sitemap(): \DOMXPath
    {
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadXML($this->get('/sitemap.xml')->assertOk()->getContent()), 'not valid XML');
        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $xpath->registerNamespace('x', 'http://www.w3.org/1999/xhtml');

        return $xpath;
    }

    /**
     * @return list<string>
     */
    private function locs(\DOMXPath $xpath): array
    {
        return array_map(
            static fn ($n) => parse_url($n->textContent, PHP_URL_PATH) ?: '/',
            iterator_to_array($xpath->query('//s:url/s:loc')),
        );
    }

    public function test_every_page_is_listed_in_each_language_with_its_alternates(): void
    {
        $this->makeEntry('about', ['title' => 'About', 'title_ar' => 'من نحن']);

        $xpath = $this->sitemap();

        self::assertSame(['/about', '/en/about'], $this->locs($xpath));

        foreach (['/about', '/en/about'] as $path) {
            $links = [];
            foreach ($xpath->query("//s:url[s:loc[contains(., '{$path}') and substring(., string-length(.) - string-length('{$path}') + 1) = '{$path}']]/x:link") as $link) {
                $links[$link->getAttribute('hreflang')] = parse_url($link->getAttribute('href'), PHP_URL_PATH);
            }
            self::assertSame(['ar' => '/about', 'x-default' => '/about', 'en' => '/en/about'], $links, $path);
        }
    }

    public function test_a_locale_kept_out_of_search_engines_is_not_listed(): void
    {
        config(['silaseo.indexing.noindex_locales' => ['en']]);
        $this->makeEntry('about', ['title' => 'About', 'title_ar' => 'من نحن']);

        self::assertSame(['/about'], $this->locs($this->sitemap()));
    }

    public function test_forced_and_excluded_paths_apply_to_each_language_url(): void
    {
        config([
            'silaseo.indexing.noindex_paths' => ['#^(en/)?thank-?you#i'],
            'silaseo.sitemap.exclude_paths' => ['#^en/contact$#'],
        ]);
        $this->makeEntry('thank-you', ['title' => 'Thanks', 'title_ar' => 'شكرا']);
        $this->makeEntry('contact', ['title' => 'Contact', 'title_ar' => 'تواصل']);

        self::assertSame(['/contact'], $this->locs($this->sitemap()));
    }

    public function test_noindexed_entries_are_left_out_in_every_language(): void
    {
        $this->makeEntry('hidden', ['title' => 'Hidden', 'title_ar' => 'مخفي', 'seo_noindex' => true]);
        $this->makeEntry('shown', ['title' => 'Shown', 'title_ar' => 'ظاهر']);

        self::assertSame(['/shown', '/en/shown'], $this->locs($this->sitemap()));
    }
}
