<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

use SilaSeo\Statamic\Redirects\GlobalRedirectStore;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Facades\Stache;

/**
 * Redirects are saved on the default site. On a multisite whose SEO Settings
 * localizations do not inherit from it (silaeng: ar and en each have their own),
 * they must still apply under every site's prefix.
 */
final class RedirectMultisiteTest extends HeadTestCase
{
    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('statamic.system.multisite', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Site::setSites([
            'ar' => ['name' => 'Arabic', 'url' => 'http://localhost/ar/', 'locale' => 'ar_EG', 'lang' => 'ar'],
            'en' => ['name' => 'English', 'url' => 'http://localhost/en/', 'locale' => 'en_US', 'lang' => 'en'],
        ]);

        $set = GlobalSet::find('seo_settings');

        if (method_exists($set, 'addLocalization')) { // Statamic 4 / 5
            foreach (['ar', 'en'] as $site) {
                $set->addLocalization($set->makeLocalization($site)->data(['org_name' => $site]));
            }
            $set->save();
        } else { // Statamic 6: each site its own data, no origin
            $set->sites(['ar' => null, 'en' => null])->save();
            foreach (['ar', 'en'] as $site) {
                $set->in($site)->data(['org_name' => $site])->save();
            }
        }

        (new GlobalRedirectStore())->save([
            ['from' => '/en/services/old-slug', 'to' => '/en/services/new-slug', 'status' => 301],
            ['from' => '/ar/services/old-slug', 'to' => '/ar/services/new-slug', 'status' => 301],
        ]);
        Stache::clear();
    }

    public function test_rules_saved_on_the_default_site_apply_under_every_prefix(): void
    {
        $this->get('/en/services/old-slug')->assertStatus(301)->assertRedirect('http://localhost/en/services/new-slug');
        $this->get('/ar/services/old-slug')->assertStatus(301)->assertRedirect('http://localhost/ar/services/new-slug');
    }
}
