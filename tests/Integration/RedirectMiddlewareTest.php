<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

use Statamic\Facades\GlobalSet;
use Statamic\Facades\Stache;

/**
 * Redirects saved in SEO Settings, through real HTTP requests.
 */
final class RedirectMiddlewareTest extends HeadTestCase
{
    private function redirects(array $rows): void
    {
        GlobalSet::find('seo_settings')->inCurrentSite()->set('redirects', $rows)->save();
        Stache::clear();
    }

    public function test_redirects_apply_through_the_web_middleware(): void
    {
        $this->redirects([
            ['from' => 'online-english', 'to' => '/english-course', 'status' => '301'],
            ['from' => '/الموارد-البشرية', 'to' => '/hr', 'status' => '301'],
            ['from' => '/temp', 'to' => '/about?tab=1', 'status' => '302'],
            ['from' => '/gone', 'to' => '', 'status' => '410'],
        ]);

        $this->get('/Online-English/')->assertStatus(301)->assertRedirect('http://localhost/english-course');
        $this->get('/' . rawurlencode('الموارد-البشرية'))->assertStatus(301)->assertRedirect('http://localhost/hr');
        $this->get('/temp?utm_source=fb')->assertStatus(302)->assertRedirect('http://localhost/about?tab=1&utm_source=fb');
        $this->get('/gone')->assertStatus(410);
        $this->call('HEAD', '/temp')->assertStatus(302);
    }

    public function test_prefix_rules_and_disabled_rules_from_the_settings_grid(): void
    {
        $this->redirects([
            ['from' => '/old-blog', 'to' => '/blog', 'status' => '301', 'match' => 'prefix'],
            ['from' => '/paused', 'to' => '/elsewhere', 'status' => '301', 'enabled' => false],
        ]);

        $this->get('/old-blog/first-post')->assertStatus(301)->assertRedirect('http://localhost/blog/first-post');
        $this->get('/old-blog')->assertStatus(301)->assertRedirect('http://localhost/blog');
        self::assertNotSame(301, $this->get('/paused')->getStatusCode());
    }

    public function test_saving_and_importing_keep_match_and_enabled(): void
    {
        $store = new \SilaSeo\Statamic\Redirects\GlobalRedirectStore();
        $store->save([
            ['from' => '/a', 'to' => '/b', 'status' => 301, 'match' => 'prefix'],
            ['from' => '/c', 'to' => '/d', 'status' => 302, 'enabled' => false],
        ]);
        Stache::clear();

        // A plain from/to/status import of /a must not reset its match.
        $store->merge([['from' => '/a', 'to' => '/b2', 'status' => 301]]);
        Stache::clear();

        $rows = collect((new \SilaSeo\Statamic\Redirects\GlobalRedirectStore())->all())->keyBy('from');
        self::assertSame(['from' => '/a', 'to' => '/b2', 'status' => 301, 'match' => 'prefix'], $rows['/a']);
        self::assertFalse($rows['/c']['enabled']);

        $stored = GlobalSet::find('seo_settings')->inCurrentSite()->get('redirects');
        self::assertArrayNotHasKey('enabled', $stored[0], 'defaults are not written to the content file');
    }

    public function test_post_requests_and_the_control_panel_are_never_redirected(): void
    {
        $this->redirects([
            ['from' => '/form', 'to' => '/elsewhere', 'status' => '301'],
            ['from' => '/cp', 'to' => '/elsewhere', 'status' => '301'],
        ]);

        self::assertNotSame(301, $this->post('/form')->getStatusCode());
        self::assertNotSame('http://localhost/elsewhere', $this->get('/cp')->headers->get('Location'));
    }

    public function test_a_redirect_loop_saved_by_an_editor_does_not_take_the_page_down(): void
    {
        $this->makeEntry('about', ['title' => 'About']);
        $this->redirects([
            ['from' => '/about', 'to' => '/about-us', 'status' => '301'],
            ['from' => '/about-us', 'to' => '/about', 'status' => '301'],
        ]);

        $this->get('/about')->assertOk();
    }
}
