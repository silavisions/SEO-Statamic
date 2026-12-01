<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Http\Controllers;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use SilaSeo\Core\Sitemap\SitemapRenderer;
use SilaSeo\Statamic\Sitemap\SitemapSource;

/**
 * Serves /sitemap.xml: published, indexable entries with hreflang alternates
 * and images.
 *
 * The XML is cached per scheme + host (URLs are built from the request, so one
 * odd Host header must not decide what everyone else gets) under a version that
 * {@see self::flush()} bumps on every entry save/delete and page-tree move.
 */
final class SitemapController
{
    private const KEY = 'silaseo.sitemap';

    public function __invoke(SitemapSource $source, SitemapRenderer $renderer): Response
    {
        $minutes = (int) config('silaseo.sitemap.cache_minutes', 60);
        $build = static fn (): string => $renderer->render($source->urls());

        $xml = $minutes > 0
            ? Cache::remember(self::cacheKey(), now()->addMinutes($minutes), $build)
            : $build();

        return response($xml, 200)->header('Content-Type', 'application/xml; charset=UTF-8');
    }

    public static function flush(): void
    {
        Cache::forever(self::KEY . '.version', (int) Cache::get(self::KEY . '.version', 1) + 1);
    }

    public static function cacheKey(): string
    {
        return self::KEY . '.v' . (int) Cache::get(self::KEY . '.version', 1) . '.' . md5(request()->getSchemeAndHttpHost());
    }
}
