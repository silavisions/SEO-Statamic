<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

use Illuminate\Support\Facades\Route;

/**
 * Laravel routes (Route::view / controllers) whose URL also belongs to an entry:
 * Statamic's own front-end routing is off here, so the entry can only be found
 * through its URI -- the path a site with hand-written routes relies on.
 */
final class LaravelRouteHeadTest extends HeadTestCase
{
    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('statamic.routes.enabled', false);
    }


    public function test_blade_directive_alone_works_on_a_laravel_route_backed_by_an_entry(): void
    {
        $this->makeEntry('services', ['title' => 'Services', 'seo_description' => 'What we do']);
        Route::get('/services', fn () => view('bladepage'))->middleware('web');

        $html = $this->get('/services')->assertOk()->getContent();

        self::assertStringContainsString('content="What we do"', $html);
        self::assertStringContainsString('google-site-verification', $html);
    }

    public function test_a_draft_never_lends_its_seo_to_the_404_page(): void
    {
        $this->makeEntry('secret', ['title' => 'Secret', 'seo_description' => 'Do not leak'], published: false);
        Route::get('/secret-view', fn () => view('bladepage'))->middleware('web');

        $html = $this->get('/secret-view')->getContent();

        self::assertStringNotContainsString('Do not leak', $html);
    }

    public function test_an_explicit_call_in_the_page_wins(): void
    {
        $this->makeEntry('pricing', ['title' => 'Pricing', 'seo_description' => 'From the entry']);
        Route::get('/pricing', function () {
            app(\SilaSeo\Laravel\MetaService::class)->for(['title' => 'Set by the page', 'description' => 'Explicit']);

            return view('bladepage');
        })->middleware('web');

        $html = $this->get('/pricing')->assertOk()->getContent();

        self::assertStringContainsString('content="Explicit"', $html);
        self::assertStringNotContainsString('From the entry', $html);
    }

    public function test_a_forced_path_wins_over_what_the_page_set_itself(): void
    {
        config(['silaseo.indexing.noindex_paths' => ['#^thankyou$#']]);
        Route::get('/thankyou', static function () {
            \SilaSeo\Laravel\Facades\Seo::for(['title' => 'Done', 'robots' => 'index, follow']);

            return view('bladepage');
        })->middleware('web');

        $this->get('/thankyou')->assertOk()->assertSee('<meta name="robots" content="noindex, nofollow">', false);
    }
}
