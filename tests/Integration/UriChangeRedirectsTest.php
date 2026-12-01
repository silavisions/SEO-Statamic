<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

use SilaSeo\Statamic\Redirects\GlobalRedirectStore;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Facades\Stache;

/**
 * Renaming a published page keeps its old URL alive as a 301.
 */
final class UriChangeRedirectsTest extends HeadTestCase
{
    /** @return array<string,string> from => to */
    private function rules(): array
    {
        Stache::clear();

        return collect((new GlobalRedirectStore())->all())->mapWithKeys(fn ($r) => [$r['from'] => $r['to']])->all();
    }

    private function rename(string $slug, string $to): void
    {
        $entry = Entry::query()->where('slug', $slug)->first();
        $entry->slug($to)->save();
    }

    public function test_a_renamed_page_redirects_from_its_old_url(): void
    {
        $this->makeEntry('old-name', ['title' => 'Page']);
        $this->rename('old-name', 'new-name');

        self::assertSame(['/old-name' => '/new-name'], $this->rules());
        $this->get('/old-name')->assertStatus(301)->assertRedirect('http://localhost/new-name');
        $this->get('/new-name')->assertOk();
    }

    public function test_renaming_twice_and_back_keeps_no_chain_and_never_hijacks_the_page(): void
    {
        $this->makeEntry('a', ['title' => 'Page']);
        $this->rename('a', 'b');
        $this->rename('b', 'c');

        self::assertSame(['/a' => '/c', '/b' => '/c'], $this->rules(), 'the first rule follows the page');

        $this->rename('c', 'a');

        self::assertSame(['/b' => '/a', '/c' => '/a'], $this->rules(), 'the rule away from /a is gone');
        $this->get('/a')->assertOk();
    }

    public function test_drafts_new_pages_and_the_switch(): void
    {
        $this->makeEntry('draft', ['title' => 'Draft'], published: false);
        $this->rename('draft', 'draft-2');
        $this->makeEntry('fresh', ['title' => 'Fresh']);

        config(['silaseo.redirects.on_uri_change' => false]);
        $this->makeEntry('kept', ['title' => 'Kept']);
        $this->rename('kept', 'kept-2');

        self::assertSame([], $this->rules());
    }

    public function test_children_and_a_mounted_collection_move_with_their_parent(): void
    {
        Blueprint::make('doc')->setNamespace('collections.docs')->setContents([
            'fields' => [['handle' => 'title', 'field' => ['type' => 'text']]],
        ])->save();
        Collection::make('docs')->routes('{parent_uri}/{slug}')->template('page')->layout('layout')->structureContents(['max_depth' => 3])->save();
        $guide = Entry::make()->collection('docs')->slug('guide')->data(['title' => 'Guide']);
        $guide->save();
        $install = Entry::make()->collection('docs')->slug('install')->data(['title' => 'Install']);
        $install->save();
        Collection::find('docs')->structure()->in(Site::default()->handle())
            ->tree([['entry' => $guide->id(), 'children' => [['entry' => $install->id()]]]])->save();

        Collection::make('posts')->routes('{mount}/{slug}')->mount($guide->id())->template('page')->layout('layout')->save();
        Entry::make()->collection('posts')->slug('hello')->data(['title' => 'Hello'])->save();
        Stache::clear();
        self::assertSame('/guide/hello', Entry::query()->where('slug', 'hello')->first()->uri());

        $this->rename('guide', 'handbook');

        $rules = $this->rules();
        self::assertSame('/handbook', $rules['/guide'] ?? null);
        self::assertSame('/handbook/install', $rules['/guide/install'] ?? null);
        self::assertSame('/handbook/hello', $rules['/guide/hello'] ?? null);
    }

    public function test_without_the_settings_global_the_save_still_works(): void
    {
        GlobalSet::find('seo_settings')->delete();
        $this->makeEntry('x', ['title' => 'X']);
        $this->rename('x', 'y');

        self::assertSame('/y', Entry::query()->where('slug', 'y')->first()->uri());
    }
}
