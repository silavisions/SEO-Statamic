<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Facades\Stache;

/**
 * hreflang on a structured collection (silaeng's services): Statamic serves its
 * pages as Statamic\Structures\Page, which forwards to the entry via __call.
 */
final class StructuredHreflangTest extends HeadTestCase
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
        Blueprint::make('service')->setNamespace('collections.services')->setContents([
            'fields' => [['handle' => 'title', 'field' => ['type' => 'text']], ['import' => 'silaseo::seo']],
        ])->save();

        $collection = Collection::make('services')->sites(['ar', 'en'])
            ->structureContents(['max_depth' => 1])
            ->routes('services/{slug}')->template('page')->layout('layout');
        $collection->save();

        $ar = Entry::make()->collection('services')->locale('ar')->slug('tasmeem')->data(['title' => 'تصميم']);
        $ar->save();
        $en = Entry::make()->collection('services')->locale('en')->origin($ar->id())->slug('design')->data(['title' => 'Design']);
        $en->save();

        foreach (['ar' => $ar, 'en' => $en] as $site => $entry) {
            $collection->structure()->in($site)->tree([['entry' => $entry->id()]])->save();
        }
        Stache::clear();
    }

    public function test_a_page_of_a_structured_collection_links_its_translations(): void
    {
        $html = $this->get('/en/services/design')->assertOk()->getContent();
        preg_match_all('#<link rel="alternate" href="([^"]+)" hreflang="([^"]+)"#', $html, $m);

        $alternates = array_combine($m[2], array_map('rawurldecode', $m[1]));

        self::assertSame('http://localhost/ar/services/tasmeem', $alternates['ar-EG'] ?? null);
        self::assertSame('http://localhost/en/services/design', $alternates['en-US'] ?? null);
    }
}
