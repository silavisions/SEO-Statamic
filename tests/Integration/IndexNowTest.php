<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Stache;

final class IndexNowTest extends HeadTestCase
{
    private const KEY = 'a1b2c3d4e5f60718';

    protected function setUp(): void
    {
        parent::setUp();
        GlobalSet::find('seo_settings')->inCurrentSite()->set('indexnow_key', self::KEY)->save();
        Stache::clear();
        Http::fake(['api.indexnow.org/*' => Http::response([], 200)]);
    }

    private function save(string $slug, array $data, bool $published = true): void
    {
        Entry::make()->collection('pages')->blueprint('page')->slug($slug)->published($published)->data($data)->save();
    }

    public function test_a_published_page_is_pinged_after_the_response(): void
    {
        $this->save('news', ['title' => 'News']);

        Http::assertNothingSent(); // not during the save itself

        $this->app->terminate();

        Http::assertSent(fn ($request) => str_contains($request->url(), 'indexnow')
            && in_array('http://localhost/news', $request['urlList'] ?? [], true));
    }

    public function test_drafts_and_noindex_pages_are_not_pinged(): void
    {
        $this->save('draft', ['title' => 'Draft'], published: false);
        $this->save('hidden', ['title' => 'Hidden', 'seo_noindex' => true]);

        $this->app->terminate();

        Http::assertNothingSent();
    }

    public function test_pages_under_the_indexing_policy_are_not_pinged(): void
    {
        config(['silaseo.indexing.noindex_paths' => ['#^thank-?you#i']]);
        $this->save('thank-you', ['title' => 'Thanks']);

        $this->app->terminate();

        Http::assertNothingSent();
    }

    public function test_the_key_file_is_served_and_other_text_files_are_not_captured(): void
    {
        $this->get('/' . self::KEY . '.txt')->assertOk()->assertSeeText(self::KEY);
        $this->get('/wrong12345key.txt')->assertNotFound();

        // Text files without a digit in their name are left to the site's own routes.
        $routes = app('router')->getRoutes();
        foreach (['/llms-full.txt', '/humans.txt', '/security.txt'] as $path) {
            $name = rescue(fn () => $routes->match(\Illuminate\Http\Request::create($path))->getName(), null, false);
            self::assertNotSame('silaseo.indexnow-key', $name, "{$path} is captured by the IndexNow key route");
        }
    }
}
