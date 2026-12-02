<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Stache;

/**
 * A site with more than one asset container (silaeng: images + CVs). The
 * package's fieldsets cannot name a container, so without the project's
 * setting every page with an SEO image field failed to render.
 */
final class AssetContainerConfigTest extends HeadTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.disks.images' => ['driver' => 'local', 'root' => $this->sandbox . '/images', 'url' => '/images']]);
        config(['filesystems.disks.cvs' => ['driver' => 'local', 'root' => $this->sandbox . '/cvs', 'url' => '/cvs']]);
        AssetContainer::make('images')->disk('images')->save();
        AssetContainer::make('cvs')->disk('cvs')->save();
        Storage::disk('images')->putFileAs('', UploadedFile::fake()->image('share.jpg', 1200, 630), 'share.jpg');

        $this->makeEntry('about', ['title' => 'About', 'seo_image' => 'share.jpg']);
        Stache::clear();
    }

    public function test_the_configured_container_is_used_for_the_share_image(): void
    {
        config(['silaseo.statamic.asset_container' => 'images']);

        $html = $this->get('/about')->assertOk()->getContent();

        self::assertMatchesRegularExpression('#<meta property="og:image" content="[^"]*/images/share\.jpg"#', $html);
    }

    public function test_the_field_is_left_alone_without_the_setting(): void
    {
        $field = Entry::query()->where('slug', 'about')->first()->blueprint()->field('seo_image');

        self::assertNull($field->get('container'));
    }

    public function test_a_container_set_in_the_blueprint_is_kept(): void
    {
        config(['silaseo.statamic.asset_container' => 'images']);
        $blueprint = Collection::find('pages')->entryBlueprint();
        $blueprint->ensureFieldHasConfig('seo_image', ['container' => 'cvs']);

        (new \SilaSeo\Statamic\Fields\AssetContainerConfig())->handle((object) ['blueprint' => $blueprint]);

        self::assertSame('cvs', $blueprint->field('seo_image')->get('container'));
    }
}
