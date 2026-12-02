<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

use Illuminate\Support\Facades\File;
use SilaSeo\Statamic\Redirects\GlobalRedirectStore;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Stache;

/**
 * silaseo:import-redirects with the shapes the sites actually have.
 */
final class ImportRedirectsTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('silaseo:install')->assertSuccessful();

        // The `redirect` global every site has (pro_co shape: type + match + enabled).
        $this->global('redirect', ['redirect' => [
            ['id' => 'a', 'old_url' => 'kids-pro-camp', 'new_url' => 'kids-english-program', 'type' => 'new_set', 'enabled' => true],
            ['id' => 'b', 'old_url' => '/old-blog', 'new_url' => '/blog', 'redirect_type' => '302', 'match' => 'prefix', 'type' => 'new_set'],
            ['id' => 'c', 'old_url' => 'blog/مقال-قديم', 'new_url' => '/blogs/new', 'type' => 'new_set', 'enabled' => false],
            ['id' => 'd', 'old_url' => '', 'new_url' => '/nowhere', 'type' => 'new_set'],
        ]]);
        $this->global('redirect_to_410', ['url' => '/blog/removed/']);

        config(['seo_legacy_slugs' => ['/ar/blog/latin-slug' => '/ar/blog/عربي']]);
        Stache::clear();
    }

    private function global(string $handle, array $data): void
    {
        $site = \Statamic\Facades\Site::default()->handle();
        $set = GlobalSet::make($handle);

        if (method_exists($set, 'addLocalization')) { // Statamic 4 / 5
            $set->addLocalization($set->makeLocalization($site)->data($data))->save();

            return;
        }

        $set->sites([$site => null])->save(); // Statamic 6
        $set->in($site)->data($data)->save();
    }

    /** @return array<string, array<string,mixed>> */
    private function rules(): array
    {
        Stache::clear();

        return collect((new GlobalRedirectStore())->all())->keyBy('from')->all();
    }

    public function test_every_source_is_imported_once(): void
    {
        $csv = $this->sandbox . '/r.csv';
        File::put($csv, "from,to,status\n/from-csv,/to-csv,308\n");

        $this->artisan('silaseo:import-redirects', [
            '--global' => ['redirect'], '--gone' => ['redirect_to_410.url'], '--config' => ['seo_legacy_slugs'], '--csv' => $csv,
        ])->expectsOutputToContain('6 new')->expectsOutputToContain('1 rule(s) are disabled')->assertSuccessful();

        $rules = $this->rules();
        self::assertSame(['from' => '/kids-pro-camp', 'to' => '/kids-english-program', 'status' => 301], $rules['/kids-pro-camp']);
        self::assertSame(['from' => '/old-blog', 'to' => '/blog', 'status' => 302, 'match' => 'prefix'], $rules['/old-blog']);
        self::assertFalse($rules['/blog/مقال-قديم']['enabled']);
        self::assertSame(410, $rules['/blog/removed/']['status']);
        self::assertSame('/ar/blog/عربي', $rules['/ar/blog/latin-slug']['to']);
        self::assertSame(308, $rules['/from-csv']['status']);
        self::assertCount(6, $rules, 'the row without an old URL is skipped');

        $this->artisan('silaseo:import-redirects', ['--global' => ['redirect']])->expectsOutputToContain('0 new')->assertSuccessful();
        self::assertCount(6, $this->rules());
    }

    public function test_enable_disabled_and_dry_run(): void
    {
        $this->artisan('silaseo:import-redirects', ['--global' => ['redirect'], '--dry-run' => true])
            ->expectsOutputToContain('nothing saved')->assertSuccessful();
        self::assertSame([], $this->rules());

        $this->artisan('silaseo:import-redirects', ['--global' => ['redirect'], '--enable-disabled' => true])->assertSuccessful();
        self::assertArrayNotHasKey('enabled', $this->rules()['/blog/مقال-قديم']);

        $this->get('/' . rawurlencode('kids-pro-camp'))->assertStatus(301)->assertRedirect('http://localhost/kids-english-program');
    }

    public function test_gone_urls_can_be_grid_rows(): void
    {
        // elnokhba's "Spam URLs" global: absolute URLs in grid rows.
        $this->global('spam_urls', ['spam_urls' => [
            ['id' => 's1', 'url' => 'https://example.com/168สล็อตpg/', 'enabled' => true],
            ['id' => 's2', 'url' => 'https://example.com/off/', 'enabled' => false],
        ]]);
        Stache::clear();

        $this->artisan('silaseo:import-redirects', ['--gone' => ['spam_urls.spam_urls']])->assertSuccessful();

        $rules = $this->rules();
        self::assertSame(410, $rules['/168สล็อตpg/']['status'] ?? null);
        self::assertArrayNotHasKey('/off/', $rules);
    }
}
