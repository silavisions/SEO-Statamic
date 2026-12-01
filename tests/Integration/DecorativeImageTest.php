<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use SilaSeo\Statamic\Support\ImageAlt;
use Statamic\Facades\Asset;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Stache;

/**
 * The asset's "Decorative" switch (silaseo::asset) and the helpers templates use
 * to print alt text with it.
 */
final class DecorativeImageTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.disks.images' => ['driver' => 'local', 'root' => $this->sandbox . '/images', 'url' => '/images']]);
        Storage::disk('images')->put('divider.png', 'x');
        Storage::disk('images')->put('team.jpg', 'x');
        Storage::disk('images')->put('blank.jpg', 'x');

        AssetContainer::make('images')->disk('images')->save();
        Blueprint::make('images')->setNamespace('assets')->setContents([
            'fields' => [['import' => 'silaseo::asset']],
        ])->save();

        Asset::make()->container('images')->path('divider.png')->data(['decorative' => true, 'alt' => 'old alt text'])->save();
        Asset::make()->container('images')->path('team.jpg')->data(['alt' => 'Our team at the office'])->save();
        Asset::make()->container('images')->path('blank.jpg')->save();
        Stache::clear();
    }

    private function asset(string $path): \Statamic\Contracts\Assets\Asset
    {
        return Asset::find("images::{$path}");
    }

    public function test_the_fieldset_gives_assets_a_decorative_switch_and_alt(): void
    {
        $fields = AssetContainer::find('images')->blueprint()->fields()->all();

        self::assertTrue($fields->has('decorative'));
        self::assertTrue($fields->has('alt'));
    }

    public function test_helpers(): void
    {
        self::assertSame('', silaseo_alt($this->asset('divider.png'), 'Fallback'), 'decorative wins over a stale alt');
        self::assertSame('Our team at the office', silaseo_alt($this->asset('team.jpg'), 'Fallback'));
        self::assertSame('Card title', silaseo_alt($this->asset('blank.jpg'), 'Card title'));

        self::assertSame('alt="" role="presentation"', silaseo_img_attrs($this->asset('divider.png')));
        self::assertSame('alt="A &quot;quoted&quot; &lt;title&gt;"', silaseo_img_attrs($this->asset('blank.jpg'), 'A "quoted" <title>'));

        // Augmented shapes a template may hold.
        self::assertTrue(ImageAlt::isDecorative(collect([$this->asset('divider.png')])));
        self::assertSame('Our team at the office', ImageAlt::text($this->asset('team.jpg')->toAugmentedArray()));
        self::assertSame('', ImageAlt::text([['decorative' => true, 'alt' => 'x']]));
        self::assertSame('fb', ImageAlt::text(null, 'fb'));
        self::assertSame('', ImageAlt::text(new \ArrayObject(['decorative' => true, 'alt' => 'x'])));
        self::assertSame('Prop alt', ImageAlt::text((object) ['alt' => 'Prop alt']));
    }

    public function test_antlers_tag(): void
    {
        $views = $this->sandbox . '/views';
        File::ensureDirectoryExists($views);
        File::put("{$views}/imgs.antlers.html", '[{{ seo:alt :image="divider" fallback="F" }}][{{ seo:img_attrs :image="team" }}][{{ seo:alt :image="blank" fallback="Card" }}]');
        View::addLocation($views);

        $html = (string) view('imgs', [
            'divider' => $this->asset('divider.png'),
            'team' => $this->asset('team.jpg'),
            'blank' => $this->asset('blank.jpg'),
        ])->render();

        self::assertSame('[][alt="Our team at the office"][Card]', trim($html));
    }

    public function test_doctor_reports_containers_without_the_switch(): void
    {
        AssetContainer::make('files')->disk('images')->save();

        $this->artisan('silaseo:doctor')
            ->expectsOutputToContain('assets/images: images can be marked decorative')
            ->expectsOutputToContain('assets/files: no Decorative switch');
    }
}
