<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Http\Controllers;

use Illuminate\Http\Response;
use SilaSeo\Statamic\Redirects\GlobalRedirectStore;

/**
 * Serves /robots.txt from the SEO Settings global, falling back to a permissive
 * default. When the package sitemap is on and the body does not name a sitemap,
 * an absolute `Sitemap:` line is added (crawlers ignore relative ones).
 */
final class RobotsController
{
    public function __invoke(GlobalRedirectStore $store): Response
    {
        $body = rtrim($store->robotsTxt() ?? "User-agent: *\nDisallow:", "\r\n") . "\n";

        if (config('silaseo.sitemap.enabled') && ! preg_match('/^\s*sitemap\s*:/mi', $body)) {
            $body .= "\nSitemap: " . rtrim(url('/'), '/') . "/sitemap.xml\n";
        }

        return response($body, 200)->header('Content-Type', 'text/plain; charset=UTF-8');
    }
}
