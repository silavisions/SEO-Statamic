<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

use Illuminate\Support\Facades\Storage;
use Statamic\Facades\Asset;
use Statamic\Facades\AssetContainer;

/**
 * og:image from a value that does not augment to an asset (a path left in
 * content after its field was renamed or removed), and og:type per schema type.
 */
final class ImageFallbackTest extends HeadTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.disks.images' => ['driver' => 'local', 'root' => $this->sandbox . '/images', 'url' => '/images']]);
        Storage::disk('images')->put('courses/accounting.jpg', 'x');
        AssetContainer::make('images')->disk('images')->save();
        Asset::make()->container('images')->path('courses/accounting.jpg')->save();

        config(['silaseo.statamic.profiles.native.fallbacks.image' => ['main_image']]);
        app()->forgetInstance(\SilaSeo\Statamic\Fields\ProfileFactory::class);
        app()->forgetInstance(\SilaSeo\Statamic\Fields\FieldMap::class);
    }

    private function og(string $html, string $property): ?string
    {
        return preg_match('#<meta property="' . preg_quote($property, '#') . '" content="([^"]*)"#', $html, $m) ? $m[1] : null;
    }

    public function test_a_bare_path_is_found_in_the_containers(): void
    {
        $this->makeEntry('accounting', ['title' => 'Accounting', 'main_image' => 'courses/accounting.jpg']);

        self::assertSame('http://localhost/images/courses/accounting.jpg', $this->og($this->get('/accounting')->getContent(), 'og:image'));
    }

    public function test_an_unknown_path_gives_no_image_rather_than_a_broken_one(): void
    {
        $this->makeEntry('ghost', ['title' => 'Ghost', 'main_image' => 'nowhere/missing.jpg']);

        self::assertNull($this->og($this->get('/ghost')->getContent(), 'og:image'));
    }

    public function test_og_type_follows_the_schema_type(): void
    {
        config(['silaseo.statamic.schema_types' => ['pages' => 'Course']]);
        $this->makeEntry('course', ['title' => 'Course']);
        self::assertSame('website', $this->og($this->get('/course')->getContent(), 'og:type'));

        $this->app->forgetScopedInstances();
        config(['silaseo.statamic.schema_types' => ['pages' => 'BlogPosting']]);
        self::assertSame('article', $this->og($this->get('/course')->getContent(), 'og:type'));
    }
}
