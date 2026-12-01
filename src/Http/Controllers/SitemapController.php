<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Http\Controllers;

use Closure;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use SilaSeo\Core\Sitemap\SitemapRenderer;
use SilaSeo\Statamic\Sitemap\SitemapSource;
use Statamic\Facades\Site;

/**
 * Serves /sitemap.xml: published, indexable entries (and opted-in term pages)
 * with hreflang alternates and images.
 *
 * With `silaseo.sitemap.split` on, /sitemap.xml is a sitemap index pointing at
 * one sitemap per site, /sitemaps/{site}.xml -- the per-language layout search
 * consoles report on separately.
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
        if ((bool) config('silaseo.sitemap.split', false)) {
            return $this->xml('index', fn (): string => $renderer->renderIndex(array_map(
                static fn (string $site): string => url('sitemaps/' . $site . '.xml'),
                self::sites(),
            )));
        }

        return $this->xml('all', static fn (): string => $renderer->render($source->urls()));
    }

    public function site(string $site, SitemapSource $source, SitemapRenderer $renderer): Response
    {
        abort_unless(in_array($site, self::sites(), true), 404);

        return $this->xml('site.' . $site, static fn (): string => $renderer->render($source->urls($site)));
    }

    /**
     * Site handles that get a sitemap: `silaseo.sitemap.sites`, else every site.
     *
     * @return list<string>
     */
    public static function sites(): array
    {
        $all = Site::all()->map(static fn ($site): string => (string) $site->handle())->values()->all();
        $allowed = array_values(array_filter((array) config('silaseo.sitemap.sites', []), 'is_string'));

        return $allowed === [] ? $all : array_values(array_intersect($all, $allowed));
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
        $minutes = (int) config('silaseo.sitemap.cache_minutes', 60);

        $xml = $minutes > 0
            ? Cache::remember(self::cacheKey($variant), now()->addMinutes($minutes), $build)
            : $build();

        return response($xml, 200)->header('Content-Type', 'application/xml; charset=UTF-8');
    }
}
