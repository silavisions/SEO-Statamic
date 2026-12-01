<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

use Illuminate\Support\Facades\File;
use SilaSeo\Statamic\NotFound\NotFoundLog;

final class NotFoundLogPathTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->useStoragePath($this->sandbox . '/storage');
    }

    public function test_the_log_lives_under_storage_app(): void
    {
        self::assertSame(storage_path('app/silaseo/404_log.json'), (new NotFoundLog())->path());
    }

    public function test_a_v2_log_is_moved_on_first_use(): void
    {
        File::ensureDirectoryExists(storage_path('silaseo'));
        File::put(storage_path('silaseo/404_log.json'), '{"\/old":{"hits":3}}');

        $path = (new NotFoundLog())->path();

        self::assertSame('{"\/old":{"hits":3}}', File::get($path));
        self::assertFileDoesNotExist(storage_path('silaseo/404_log.json'));
        self::assertDirectoryDoesNotExist(storage_path('silaseo'));
    }
}
