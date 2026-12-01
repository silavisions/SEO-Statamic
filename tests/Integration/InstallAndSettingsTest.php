<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

use SilaSeo\Laravel\MetaService;
use SilaSeo\Statamic\Console\InstallCommand;
use SilaSeo\Statamic\Redirects\GlobalRedirectStore;
use SilaSeo\Statamic\Settings\SettingsGlobal;
use SilaSeo\Statamic\Settings\SettingsReader;
use Statamic\Facades\Blueprint;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Facades\Stache;

final class InstallAndSettingsTest extends IntegrationTestCase
{
    public function test_install_creates_the_global_and_a_blueprint_built_from_package_fieldsets(): void
    {
        $this->artisan('silaseo:install')->assertSuccessful();

        self::assertNotNull(GlobalSet::find('seo_settings'));

        $blueprint = Blueprint::find('globals.seo_settings');
        self::assertNotNull($blueprint);
        $handles = $blueprint->fields()->all()->keys()->all();
        foreach (InstallCommand::packageHandles() as $handle) {
            self::assertContains($handle, $handles, "blueprint lacks {$handle}");
        }

        // Only imports: the fields themselves stay in the package.
        $yaml = file_get_contents($this->sandbox . '/blueprints/globals/seo_settings.yaml');
        self::assertStringContainsString('silaseo::settings_organization', $yaml);
        self::assertStringNotContainsString('handle: org_name', $yaml);
    }

    public function test_install_is_idempotent_and_never_overwrites_a_custom_blueprint_without_force(): void
    {
        Blueprint::make('seo_settings')->setNamespace('globals')->setContents([
            'fields' => [['handle' => 'site_name', 'field' => ['type' => 'text']]],
        ])->save();

        $this->artisan('silaseo:install')->expectsOutputToContain('is missing')->assertSuccessful();
        $this->artisan('silaseo:install')->assertSuccessful();

        self::assertSame(['site_name'], Blueprint::find('globals.seo_settings')->fields()->all()->keys()->all());

        $this->artisan('silaseo:install --force')->expectsOutputToContain('kept the old blueprint')->assertSuccessful();

        self::assertContains('org_name', Blueprint::find('globals.seo_settings')->fields()->all()->keys()->all());
        self::assertNotEmpty(glob($this->sandbox . '/blueprints/globals/seo_settings_backup_*.yaml'));
    }

    public function test_settings_are_inherited_by_every_site(): void
    {
        config(['statamic.system.multisite' => true]);
        Site::setSites([
            'ar' => ['name' => 'Arabic', 'url' => '/', 'locale' => 'ar_SA'],
            'en' => ['name' => 'English', 'url' => '/en/', 'locale' => 'en_US'],
        ]);
        $this->artisan('silaseo:install')->assertSuccessful();

        $origin = GlobalSet::find('seo_settings')->in('ar');
        $origin->set('org_name', 'Sila')->set('redirects', [['from' => '/old', 'to' => '/new', 'status' => '301']])->save();
        Stache::clear();

        Site::setCurrent('en');
        $values = SettingsGlobal::values();

        self::assertSame('Sila', $values['org_name'] ?? null, 'the English site must inherit the Arabic origin');
        self::assertSame('/new', (new GlobalRedirectStore())->find('/old')['to'] ?? null);
    }

    public function test_image_settings_accept_a_legacy_url_or_an_asset(): void
    {
        $this->artisan('silaseo:install')->assertSuccessful();
        GlobalSet::find('seo_settings')->inCurrentSite()->set('org_logo', 'https://cdn.example.com/logo.png')->save();
        Stache::clear();

        self::assertSame('https://cdn.example.com/logo.png', SettingsGlobal::imageUrl('org_logo'));
        self::assertNull(SettingsGlobal::imageUrl('default_og_image'));
    }

    public function test_settings_reach_the_meta_service(): void
    {
        $this->artisan('silaseo:install')->assertSuccessful();
        GlobalSet::find('seo_settings')->inCurrentSite()
            ->set('org_name', 'Sila Org')->set('org_type', 'EducationalOrganization')->set('gsc_verification', 'abc123')->save();
        Stache::clear();

        $seo = app(MetaService::class);
        (new SettingsReader())->applyTo($seo);
        $head = $seo->head();

        self::assertStringContainsString('google-site-verification', $head);
        self::assertStringContainsString('Sila Org', $head);
        self::assertStringContainsString('"@type":"EducationalOrganization"', $head);
    }

    public function test_saving_redirects_without_the_global_fails_loudly(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('silaseo:install');

        (new GlobalRedirectStore())->save([['from' => '/a', 'to' => '/b', 'status' => 301]]);
    }

    public function test_redirect_import_persists_after_install(): void
    {
        $this->artisan('silaseo:install')->assertSuccessful();

        $added = (new GlobalRedirectStore())->merge([['from' => '/a', 'to' => '/b', 'status' => 302]]);
        Stache::clear();

        self::assertSame(1, $added);
        self::assertSame(['to' => '/b', 'status' => 302], (new GlobalRedirectStore())->find('/a'));
    }

    public function test_a_statamic_site_gets_no_package_migrations_by_default(): void
    {
        $paths = array_map(static fn (string $p): string => str_replace(DIRECTORY_SEPARATOR, '/', $p), app('migrator')->paths());

        foreach ($paths as $path) {
            self::assertStringNotContainsString('silaseo/database/migrations', $path);
        }
        self::assertSame([], app(\SilaSeo\Laravel\Settings\SettingsRepository::class)->all());
    }

    public function test_doctor_fails_on_a_bare_site_and_passes_the_global_check_after_install(): void
    {
        $this->artisan('silaseo:doctor')
            ->expectsOutputToContain('seo_settings global is missing')
            ->assertFailed();

        $this->artisan('silaseo:install')->assertSuccessful();

        $this->artisan('silaseo:doctor')
            ->expectsOutputToContain('seo_settings global exists')
            ->expectsOutputToContain('seo_settings blueprint has every package setting');
    }
}
