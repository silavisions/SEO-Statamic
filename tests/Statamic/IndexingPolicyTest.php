<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Tests;

use PHPUnit\Framework\TestCase;
use SilaSeo\Statamic\Indexing\IndexingPolicy;

final class IndexingPolicyTest extends TestCase
{
    public function testPathsAreMatchedDecodedWithoutTheLeadingSlash(): void
    {
        $policy = new IndexingPolicy(['#^thank-?you#i', '#^شكرا#u']);

        self::assertTrue($policy->pathIsForced('/Thank-You-For-Order'));
        self::assertTrue($policy->pathIsForced('thankyou?x=1'));
        self::assertTrue($policy->pathIsForced('/' . rawurlencode('شكرا-لك')));
        self::assertFalse($policy->pathIsForced('/pricing/thank-you'));
    }

    public function testRobotsPerRule(): void
    {
        $policy = new IndexingPolicy(['#^thanks$#'], ['en']);

        self::assertSame(['noindex', 'nofollow'], $policy->robotsFor('/thanks', 'ar'));
        self::assertSame(['noindex', 'follow'], $policy->robotsFor('/about', 'EN'));
        self::assertNull($policy->robotsFor('/about', 'ar'));
        self::assertNull($policy->robotsFor('/about', null));
    }

    public function testAnInvalidPatternNeverMatches(): void
    {
        self::assertFalse((new IndexingPolicy(['#(broken']))->pathIsForced('/anything'));
    }
}
