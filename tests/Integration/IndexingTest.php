<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

/**
 * What decides whether a page may be indexed and its links followed: the entry's
 * toggles today, the site-wide policy below.
 */
final class IndexingTest extends HeadTestCase
{
    public function test_nofollow_toggle_alone_keeps_the_page_indexable(): void
    {
        $this->makeEntry('links', ['title' => 'Links', 'seo_nofollow' => true]);

        $html = $this->get('/links')->assertOk()->getContent();

        self::assertStringContainsString('<meta name="robots" content="nofollow">', $html);
        self::assertStringContainsString('rel="canonical"', $html);
    }

    public function test_noindex_and_nofollow_together_drop_the_canonical(): void
    {
        $this->makeEntry('thanks', ['title' => 'Thanks', 'seo_noindex' => true, 'seo_nofollow' => true]);

        $html = $this->get('/thanks')->assertOk()->getContent();

        self::assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $html);
        self::assertStringNotContainsString('rel="canonical"', $html);
    }

    public function test_the_shipped_fieldset_lists_both_toggles(): void
    {
        $fields = \Statamic\Facades\Blueprint::find('collections.pages.page')->fields()->all();

        self::assertTrue((bool) $fields->get('seo_noindex')->get('listable'));
        self::assertTrue((bool) $fields->get('seo_nofollow')->get('listable'));
    }
}
