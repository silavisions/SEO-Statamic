<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

use Illuminate\Http\Request;
use SilaSeo\Statamic\Http\Controllers\Cp\UnicodeSlugController;
use Statamic\Http\Controllers\CP\SlugController;

final class UnicodeSlugTest extends IntegrationTestCase
{
    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('silaseo.slugs.unicode', true);
    }

    private function slug(string $string, string $separator = '-', string $language = 'ar'): string
    {
        $controller = app(SlugController::class);
        self::assertInstanceOf(UnicodeSlugController::class, $controller);

        return (string) $controller(Request::create('/', 'POST', compact('string', 'separator', 'language')));
    }

    public function test_arabic_keeps_its_letters_and_everything_else_is_unchanged(): void
    {
        self::assertSame('دورة-محاسبة-لغير-المحاسبين', $this->slug('دورة محاسبة لغير المحاسبين!'));
        self::assertSame('english-course-2024', $this->slug('English Course 2024', '-', 'en'));
        self::assertSame('cafe-creme', $this->slug('Café Crème', '-', 'fr'));
        self::assertSame('seo_settings', $this->slug('SEO Settings', '_', 'en'), 'handles stay ASCII');
    }
}
