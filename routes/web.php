<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use SilaSeo\Statamic\Http\Controllers\IndexNowKeyController;
use SilaSeo\Statamic\Http\Controllers\RobotsController;
use SilaSeo\Statamic\Http\Controllers\SitemapController;

Route::get('robots.txt', RobotsController::class)->name('silaseo.robots');

// Opt-in: a project already serving /sitemap.xml from another package (e.g.
// pecotamic) leaves this off so the two never both claim the path. Enable it
// with silaseo.sitemap.enabled to serve the package's own (optionally
// site-scoped) sitemap.
if ((bool) config('silaseo.sitemap.enabled', false)) {
    Route::get('sitemap.xml', SitemapController::class)->name('silaseo.sitemap');
    Route::get('sitemaps/{site}.xml', [SitemapController::class, 'site'])
        ->where('site', '[A-Za-z0-9_\-]+')
        ->name('silaseo.sitemap.site');
    // No .css extension: web servers usually answer *.css themselves.
    Route::get('sitemaps/style', [SitemapController::class, 'style'])->name('silaseo.sitemap.style');
}

// IndexNow key verification file. A key must contain a digit (generated keys
// always do), so ordinary text files such as /llms-full.txt or /humans.txt are
// never captured by this route; a non-matching key 404s.
Route::get('{key}.txt', IndexNowKeyController::class)
    ->where('key', '(?=[A-Za-z\-]*[0-9])[A-Za-z0-9\-]{8,128}')
    ->name('silaseo.indexnow-key');