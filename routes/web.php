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
}

// IndexNow key verification file. The 8–128 char constraint keeps it from
// shadowing shorter paths (e.g. robots.txt); a non-matching key 404s.
Route::get('{key}.txt', IndexNowKeyController::class)
    ->where('key', '[A-Za-z0-9\-]{8,128}')
    ->name('silaseo.indexnow-key');