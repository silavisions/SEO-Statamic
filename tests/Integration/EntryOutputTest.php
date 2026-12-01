<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

use Illuminate\Support\Facades\File;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Stache;

/**
 * What the head emits for an entry: og:image as a fetchable URL, schema
 * inLanguage as a language code, and a publisher that points at the
 * Organization node actually emitted.
 */
final class EntryOutputTest extends HeadTestCase
{
    /**
     * @return array<string, array<string,mixed>>
     */
    private function graph(string $html): array
    {
        preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);
        $nodes = json_decode($m[1] ?? '{}', true)['@graph'] ?? [];

        $byType = [];
        foreach ($nodes as $node) {
            $byType[$node['@type']] = $node;
        }

        return $byType;
    }

    public function test_og_image_from_an_asset_field_is_an_absolute_url(): void
    {
        config(['filesystems.disks.seo_assets' => [
            'driver' => 'local', 'root' => $this->sandbox . '/public/assets', 'url' => '/assets',
        ]]);
        File::ensureDirectoryExists($this->sandbox . '/public/assets/seo');
        File::put($this->sandbox . '/public/assets/seo/share.jpg', 'jpg');
        AssetContainer::make('assets')->disk('seo_assets')->save();

        $this->makeEntry('gallery', ['title' => 'Gallery', 'seo_image' => 'seo/share.jpg']);

        $html = $this->get('/gallery')->assertOk()->getContent();

        preg_match('/property="og:image" content="([^"]+)"/', $html, $m);
        self::assertNotEmpty($m[1] ?? null, 'no og:image');
        self::assertMatchesRegularExpression('#^https?://[^/]+/assets/seo/share\.jpg$#', $m[1]);
    }

    public function test_og_image_typed_as_a_full_url_is_kept(): void
    {
        $this->makeEntry('cdn', ['title' => 'CDN', 'seo_image' => 'https://cdn.example.com/a.png']);

        self::assertStringContainsString(
            'property="og:image" content="https://cdn.example.com/a.png"',
            $this->get('/cdn')->assertOk()->getContent(),
        );
    }

    public function test_schema_language_is_a_language_code_not_the_site_handle(): void
    {
        $this->makeEntry('lang', ['title' => 'Lang']);

        $article = $this->graph($this->get('/lang')->assertOk()->getContent())['Article'] ?? [];

        self::assertNotSame('default', $article['inLanguage'] ?? null);
        self::assertMatchesRegularExpression('/^[a-z]{2}(-[A-Za-z]{2})?$/', (string) ($article['inLanguage'] ?? ''));
    }

    public function test_publisher_references_the_emitted_organization(): void
    {
        GlobalSet::find('seo_settings')->inCurrentSite()->set('org_url', 'https://brand.example')->save();
        Stache::clear();
        $this->makeEntry('news', ['title' => 'News']);

        $graph = $this->graph($this->get('/news')->assertOk()->getContent());

        self::assertSame('https://brand.example/#organization', $graph['Organization']['@id'] ?? null);
        self::assertSame($graph['Organization']['@id'], $graph['Article']['publisher']['@id'] ?? null);
    }
}
