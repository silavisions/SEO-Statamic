<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Http\Controllers;

use Closure;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use SilaSeo\Core\Sitemap\SitemapRenderer;
use SilaSeo\Statamic\Indexing\IndexingPolicy;
use SilaSeo\Statamic\Locale\LocaleStrategy;
use SilaSeo\Statamic\Locale\PrefixLocaleStrategy;
use SilaSeo\Statamic\Sitemap\SitemapSource;
use Statamic\Facades\Site;
use Throwable;

/**
 * Serves /sitemap.xml: published, indexable entries (and opted-in term pages)
 * with hreflang alternates and images.
 *
 * With `silaseo.sitemap.split` on, /sitemap.xml is a sitemap index pointing at
 * one sitemap per site, /sitemaps/{site}.xml -- the per-language layout search
 * consoles report on separately. On a single site whose languages are URL
 * prefixes (/about, /en/about) it is one sitemap per language instead,
 * /sitemaps/{locale}.xml; a language kept out of search engines
 * (`silaseo.indexing.noindex_locales`) gets none until it opens.
 *
 * With `silaseo.sitemap.stylesheet` on, each sitemap links the package's CSS so
 * it reads as a table in a browser; see {@see self::style()}.
 *
 * The XML is cached per scheme + host (URLs are built from the request, so one
 * odd Host header must not decide what everyone else gets) under a version that
 * {@see self::flush()} bumps on every entry/term save or delete, page-tree move
 * and SEO Settings save.
 */
final class SitemapController
{
    private const KEY = 'silaseo.sitemap';

    public function __invoke(SitemapSource $source, SitemapRenderer $renderer): Response
    {
        $style = self::stylesheet();

        if ((bool) config('silaseo.sitemap.split', false)) {
            return $this->xml('index', fn (): string => $renderer->renderIndex(array_map(
                static fn (string $site): string => url('sitemaps/' . $site . '.xml'),
                self::sites(),
            ), $style));
        }

        return $this->xml('all', static fn (): string => $renderer->render($source->urls(), $style));
    }

    public function site(string $site, SitemapSource $source, SitemapRenderer $renderer): Response
    {
        abort_unless(in_array($site, self::sites(), true), 404);

        $style = self::stylesheet();

        return $this->xml('site.' . $site, static fn (): string => $renderer->render(
            self::splitsByLocale() ? $source->urls(locale: $site) : $source->urls($site),
            $style,
        ));
    }

    /**
     * The CSS the sitemaps link to. Served by Laravel at an address without a
     * file extension, because web servers commonly answer *.css themselves and
     * would 404 a route.
     */
    public function style(): Response
    {
        $css = (string) file_get_contents(__DIR__ . '/../../../resources/sitemap/sitemap.css');

        return response($css, 200)
            ->header('Content-Type', 'text/css; charset=UTF-8')
            ->header('Cache-Control', 'public, max-age=86400');
    }

    /**
     * What gets a sitemap of its own when split: one per language on a
     * prefix-locale site (less the languages kept out of search engines), else
     * one per site handle. `silaseo.sitemap.sites` narrows either list.
     *
     * @return list<string>
     */
    public static function sites(): array
    {
        if (self::splitsByLocale()) {
            $policy = IndexingPolicy::fromConfig();
            $all = array_values(array_filter(
                app(LocaleStrategy::class)->locales(),
                static fn (string $locale): bool => ! $policy->localeIsExcluded($locale),
            ));
        } else {
            $all = Site::all()->map(static fn ($site): string => (string) $site->handle())->values()->all();
        }

        $allowed = array_values(array_filter((array) config('silaseo.sitemap.sites', []), 'is_string'));

        return $allowed === [] ? $all : array_values(array_intersect($all, $allowed));
    }

    /**
     * One Statamic site carrying several languages as URL prefixes.
     */
    private static function splitsByLocale(): bool
    {
        try {
            $strategy = app(LocaleStrategy::class);

            return $strategy instanceof PrefixLocaleStrategy
                && count($strategy->locales()) > 1
                && Site::all()->count() === 1;
        } catch (Throwable) {
            return false;
        }
    }

    private static function stylesheet(): ?string
    {
        return (bool) config('silaseo.sitemap.stylesheet', false) ? url('sitemaps/style') : null;
    }

    public static function flush(): void
    {
        Cache::forever(self::KEY . '.version', (int) Cache::get(self::KEY . '.version', 1) + 1);
    }

    public static function cacheKey(string $variant = 'all'): string
    {
        return self::KEY . '.v' . (int) Cache::get(self::KEY . '.version', 1) . '.' . $variant . '.' . md5(request()->getSchemeAndHttpHost());
    }

    /**
     * @param Closure(): string $build
     */
    private function xml(string $variant, Closure $build): Response
    {
        $variant .= self::stylesheet() === null ? '' : '.styled';
        $minutes = (int) config('silaseo.sitemap.cache_minutes', 60);

        $xml = $minutes > 0
            ? Cache::remember(self::cacheKey($variant), now()->addMinutes($minutes), $build)
            : $build();

        return response($xml, 200)->header('Content-Type', 'application/xml; charset=UTF-8');
    }
}
