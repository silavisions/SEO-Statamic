<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

use Illuminate\Support\Facades\File;
use SilaSeo\Statamic\Console\InstallCommand;
use Statamic\Facades\Collection;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Stache;

/**
 * The Scripts tab of SEO Settings: what the fleet kept in a `script_seo` global.
 */
final class ScriptsTest extends HeadTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        File::put($this->sandbox . '/views/full.antlers.html',
            "<html><head><meta charset=\"utf-8\">{{ seo }}</head><body>{{ seo:body_start }}<main>{{ template_content }}</main>{{ seo:body_end }}</body></html>");
        File::put($this->sandbox . '/views/fullblade.blade.php',
            "<html><head>@seoHead</head><body>@seoBodyStart<main></main>@seoBodyEnd</body></html>");
        Collection::find('pages')->layout('full')->save();

        GlobalSet::find('seo_settings')->inCurrentSite()
            ->set('first_head', '<script>/* gtm */</script>')
            ->set('last_head', '<script type="application/ld+json">{"@context":"https://schema.org","@type":"EducationalOrganization","name":"Hand Org"}</script>')
            ->set('first_body', ['code' => '<noscript>gtm-frame</noscript>', 'mode' => 'htmlmixed'])
            ->set('last_body', '&lt;script&gt;chat()&lt;/script&gt;')
            ->save();
        Stache::clear();
    }

    public function test_the_settings_blueprint_has_the_script_fields(): void
    {
        foreach (['first_head', 'last_head', 'first_body', 'last_body'] as $handle) {
            self::assertContains($handle, InstallCommand::packageHandles());
        }
    }

    public function test_scripts_land_in_their_places_around_the_seo_tags(): void
    {
        $this->makeEntry('about', ['title' => 'About']);

        $html = $this->get('/about')->assertOk()->getContent();

        $order = array_map(static fn (string $needle): int|false => strpos($html, $needle), [
            '<script>/* gtm */</script>', '<title>', 'Hand Org', '<body><noscript>gtm-frame</noscript>', '<script>chat()</script></body>',
        ]);
        self::assertNotContains(false, $order, $html);
        self::assertSame($order, array_values(array_unique($order)));
        $sorted = $order;
        sort($sorted);
        self::assertSame($sorted, $order, 'head start, SEO tags, head end, body start, body end');
    }

    public function test_an_organization_in_the_scripts_replaces_the_automatic_one(): void
    {
        $this->makeEntry('about', ['title' => 'About']);

        $html = $this->get('/about')->assertOk()->getContent();

        self::assertStringNotContainsString('"@type":"Organization"', $html);
        self::assertStringContainsString('"@type":"WebSite"', $html);
    }

    public function test_blade_directives(): void
    {
        $html = (string) view('fullblade')->render();

        self::assertStringContainsString('<head><script>/* gtm */</script>', $html);
        self::assertStringContainsString('<body><noscript>gtm-frame</noscript><main></main><script>chat()</script></body>', $html);
    }
}
