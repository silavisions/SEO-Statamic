<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Facades\Stache;

/**
 * The automatic BreadcrumbList.
 */
final class BreadcrumbsTest extends HeadTestCase
{
    /** @return list<array{name:string,item:string}> */
    private function crumbs(string $html): array
    {
        preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);
        foreach (json_decode($m[1] ?? '{}', true)['@graph'] ?? [] as $node) {
            if (($node['@type'] ?? null) === 'BreadcrumbList') {
                return array_map(static fn ($i) => ['name' => $i['name'], 'item' => $i['item']], $node['itemListElement']);
            }
        }

        return [];
    }

    private function docsTree(): array
    {
        Blueprint::make('doc')->setNamespace('collections.docs')->setContents([
            'fields' => [['handle' => 'title', 'field' => ['type' => 'text']], ['import' => 'silaseo::seo']],
        ])->save();
        Collection::make('docs')->routes('{parent_uri}/{slug}')->template('page')->layout('layout')
            ->structureContents(['max_depth' => 3])->save();

        $make = static function (string $slug, string $title): string {
            $e = Entry::make()->collection('docs')->slug($slug)->data(['title' => $title]);
            $e->save();

            return $e->id();
        };
        $guide = $make('guide', 'Guide');
        $install = $make('install', 'Install');
        Collection::find('docs')->structure()->in(Site::default()->handle())
            ->tree([['entry' => $guide, 'children' => [['entry' => $install]]]])->save();
        Stache::clear();

        return [$guide, $install];
    }

    public function test_structured_pages_list_their_parents(): void
    {
        $this->docsTree();

        $crumbs = $this->crumbs($this->get('/guide/install')->assertOk()->getContent());

        self::assertSame([
            ['name' => 'Sila Org', 'item' => 'http://localhost/'],
            ['name' => 'Guide', 'item' => 'http://localhost/guide'],
            ['name' => 'Install', 'item' => 'http://localhost/guide/install'],
        ], $crumbs);
    }

    public function test_a_collection_mounted_on_a_page_lists_that_page(): void
    {
        $this->makeEntry('blog', ['title' => 'Blog']);
        $mount = Entry::query()->where('slug', 'blog')->first();

        Blueprint::make('post')->setNamespace('collections.posts')->setContents([
            'fields' => [['handle' => 'title', 'field' => ['type' => 'text']], ['import' => 'silaseo::seo']],
        ])->save();
        Collection::make('posts')->routes('blog/{slug}')->mount($mount->id())->template('page')->layout('layout')->save();
        Entry::make()->collection('posts')->slug('hello')->data(['title' => 'Hello'])->save();
        Stache::clear();

        self::assertSame(
            ['Sila Org', 'Blog', 'Hello'],
            array_column($this->crumbs($this->get('/blog/hello')->assertOk()->getContent()), 'name'),
        );
    }

    public function test_a_hand_written_list_wins_and_the_switch_turns_it_off(): void
    {
        $this->makeEntry('about', ['title' => 'About']);
        self::assertSame(['Sila Org', 'About'], array_column($this->crumbs($this->get('/about')->getContent()), 'name'));

        $this->makeEntry('faq', [
            'title' => 'FAQ',
            'seo_schema_json' => '[{"@type":"FAQPage","mainEntity":[]},{"@type":"BreadcrumbList","itemListElement":[{"@type":"ListItem","position":1,"name":"Mine","item":"http://localhost/faq"}]}]',
        ]);
        $this->app->forgetScopedInstances();
        self::assertSame(['Mine'], array_column($this->crumbs($this->get('/faq')->getContent()), 'name'), 'a hand-written list wins');

        config(['silaseo.statamic.breadcrumbs' => false]);
        $this->app->forgetScopedInstances();
        self::assertSame([], $this->crumbs($this->get('/about')->getContent()));
    }
}
