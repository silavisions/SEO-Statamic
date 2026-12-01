<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Tests;

use PHPUnit\Framework\TestCase;
use SilaSeo\Statamic\Redirects\RedirectCsv;

final class RedirectCsvTest extends TestCase
{
    private RedirectCsv $csv;

    protected function setUp(): void
    {
        $this->csv = new RedirectCsv();
    }

    public function testExportWritesHeaderAndRows(): void
    {
        $out = $this->csv->export([
            ['from' => '/old', 'to' => '/new', 'status' => 301],
            ['from' => '/gone', 'to' => '', 'status' => 410],
        ]);

        $lines = array_values(array_filter(explode("\n", trim($out))));
        self::assertSame('from,to,status,match,enabled', trim($lines[0]));
        self::assertStringContainsString('/old,/new,301,exact,1', $out);
        self::assertStringContainsString('/gone,,410,exact,1', $out);
    }

    public function testMatchAndEnabledColumns(): void
    {
        $rows = $this->csv->import("from,to,status,match,enabled\n/old,/new,301,PREFIX,1\n/off,/x,302,exact,0\n/plain,/p");

        self::assertSame(['from' => '/old', 'to' => '/new', 'status' => 301, 'match' => 'prefix'], $rows[0]);
        self::assertSame(['from' => '/off', 'to' => '/x', 'status' => 302, 'enabled' => false], $rows[1]);
        self::assertSame(['from' => '/plain', 'to' => '/p', 'status' => 301], $rows[2]);

        $out = $this->csv->export($rows);
        self::assertStringContainsString('/old,/new,301,prefix,1', $out);
        self::assertStringContainsString('/off,/x,302,exact,0', $out);
        self::assertSame($rows, $this->csv->import($out));
    }

    public function testImportSkipsHeaderAndParsesRows(): void
    {
        $rows = $this->csv->import("from,to,status\n/a,/b,301\n/c,/d,302");

        self::assertCount(2, $rows);
        self::assertSame(['from' => '/a', 'to' => '/b', 'status' => 301], $rows[0]);
        self::assertSame(302, $rows[1]['status']);
    }

    public function testImportDefaultsAndValidatesStatus(): void
    {
        $rows = $this->csv->import("/a,/b\n/c,/d,999");

        self::assertSame(301, $rows[0]['status']);
        self::assertSame(301, $rows[1]['status']);
    }

    public function testImportKeeps410WithoutDestinationButDropsOtherEmptyTargets(): void
    {
        $rows = $this->csv->import("/gone,,410\n/bad,,302\n,,301");

        self::assertCount(1, $rows);
        self::assertSame(['from' => '/gone', 'to' => '', 'status' => 410], $rows[0]);
    }

    public function testImportToleratesBomBlankLinesAndCrlf(): void
    {
        $rows = $this->csv->import("\xEF\xBB\xBFfrom,to,status\r\n\r\n/a,/b,301\r\n");

        self::assertCount(1, $rows);
        self::assertSame('/a', $rows[0]['from']);
    }

    public function testExportImportRoundTrip(): void
    {
        $original = [
            ['from' => '/x', 'to' => '/y', 'status' => 308],
            ['from' => '/z', 'to' => '', 'status' => 410],
        ];

        self::assertSame($original, $this->csv->import($this->csv->export($original)));
    }
}