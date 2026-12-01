<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

/**
 * `seo` in Statamic's GraphQL API, for headless front ends (alhirfah).
 */
final class GraphQLSeoTest extends HeadTestCase
{
    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('statamic.graphql.enabled', true);
        $app['config']->set('statamic.graphql.resources', ['collections' => true, 'globals' => true]);
        $app['config']->set('statamic.graphql.cache', false);
    }

    private function query(string $query): array
    {
        $res = $this->postJson('/graphql', ['query' => $query])->assertOk()->json();
        self::assertArrayNotHasKey('errors', $res, json_encode($res['errors'] ?? []));

        return $res['data'];
    }

    public function test_entries_expose_their_seo(): void
    {
        config(['silaseo.indexing.noindex_paths' => ['#^thanks$#']]);
        $this->makeEntry('about', ['title' => 'About', 'seo_title' => 'About Sila', 'seo_description' => 'Who we are']);
        $this->makeEntry('thanks', ['title' => 'Thanks']);

        $data = $this->query('{
            about: entry(collection: "pages", slug: "about") { seo { title description canonical robots alternates { hreflang } json_ld head } }
            thanks: entry(collection: "pages", slug: "thanks") { seo { title robots canonical } }
        }');

        $about = $data['about']['seo'];
        self::assertSame('About Sila - Sila Org', $about['title']);
        self::assertSame('Who we are', $about['description']);
        self::assertSame('http://localhost/about', $about['canonical']);
        self::assertNull($about['robots']);
        self::assertSame([], $about['alternates']);
        self::assertStringContainsString('"@type":"Organization"', $about['json_ld']);
        self::assertStringContainsString('"headline":"About"', $about['json_ld']);
        self::assertStringContainsString('google-site-verification', $about['head']);

        self::assertSame('noindex, nofollow', $data['thanks']['seo']['robots'], 'the indexing policy applies');
        self::assertNull($data['thanks']['seo']['canonical']);
        self::assertSame('Thanks - Sila Org', $data['thanks']['seo']['title'], 'each entry is resolved on its own');
    }

    public function test_the_settings_global_exposes_the_site_wide_nodes(): void
    {
        $data = $this->query('{ globalSet(handle: "seo_settings") { ... on GlobalSet_SeoSettings { seo { json_ld } } } }');

        self::assertStringContainsString('"@type":"Organization"', $data['globalSet']['seo']['json_ld']);
        self::assertStringNotContainsString('Article', $data['globalSet']['seo']['json_ld']);
    }
}
