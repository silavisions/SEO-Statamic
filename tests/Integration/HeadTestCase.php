<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Stache;

/**
 * Shared setup: a `pages` collection importing silaseo::seo, layouts whose head is
 * nothing but the SEO tag ({{ seo }} in Antlers, @seoHead in Blade), and an
 * installed SEO Settings global.
 */
abstract class HeadTestCase extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $views = $this->sandbox . '/views';
        File::ensureDirectoryExists($views);
        File::put("{$views}/layout.antlers.html", "<html><head>{{ seo }}</head><body>{{ template_content }}</body></html>");
        File::put("{$views}/page.antlers.html", '<h1>{{ title }}</h1>');
        File::put("{$views}/bladepage.blade.php", "<html><head>@seoHead</head><body>{{ \$title ?? '' }}</body></html>");
        View::addLocation($views);

        Blueprint::make('page')->setNamespace('collections.pages')->setContents([
            'tabs' => [
                'main' => ['sections' => [['fields' => [['handle' => 'title', 'field' => ['type' => 'text']]]]]],
                'seo' => ['sections' => [['fields' => [['import' => 'silaseo::seo']]]]],
            ],
        ])->save();

        Collection::make('pages')->routes('{slug}')->template('page')->layout('layout')->save();

        $this->artisan('silaseo:install')->assertSuccessful();
        GlobalSet::find('seo_settings')->inCurrentSite()
            ->set('org_name', 'Sila Org')->set('gsc_verification', 'gsc-token')->save();
    }

    protected function makeEntry(string $slug, array $data, bool $published = true): void
    {
        Entry::make()->collection('pages')->blueprint('page')->slug($slug)->published($published)->data($data)->save();
        Stache::clear();
    }
}
