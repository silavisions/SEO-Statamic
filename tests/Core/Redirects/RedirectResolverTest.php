<?php

declare(strict_types=1);

namespace SilaSeo\Core\Tests\Redirects;

use PHPUnit\Framework\TestCase;
use SilaSeo\Core\Redirects\RedirectResolver;

final class RedirectResolverTest extends TestCase
{
    private function resolver(array $rows): RedirectResolver
    {
        return new RedirectResolver($rows, ['example.com'], ['cp', 'api', 'livewire', 'sitemap.xml']);
    }

    private function to(array $rows, string $path, array $query = []): ?array
    {
        return $this->resolver($rows)->resolve($path, $query);
    }

    public function test_exact_match_ignores_case_slashes_and_encoding(): void
    {
        $rows = [['from' => 'online-english', 'to' => '/english-course', 'status' => '301']];

        foreach (['/online-english', '/Online-English/', 'online-english'] as $path) {
            self::assertSame(['status' => 301, 'location' => '/english-course'], $this->to($rows, $path), $path);
        }
    }

    public function test_arabic_slugs_match_percent_encoded_requests(): void
    {
        $rows = [['from' => '/الموارد-البشرية', 'to' => '/hr', 'status' => 301]];

        self::assertSame('/hr', $this->to($rows, '/' . rawurlencode('الموارد-البشرية'))['location'] ?? null);
    }

    public function test_arabic_target_is_percent_encoded(): void
    {
        $rows = [['from' => '/hr', 'to' => '/الموارد', 'status' => 301]];

        self::assertSame('/' . rawurlencode('الموارد'), $this->to($rows, '/hr')['location']);
    }

    public function test_status_codes(): void
    {
        $rows = [
            ['from' => '/a', 'to' => '/x', 'status' => '302'],
            ['from' => '/b', 'to' => '/x', 'status' => 307],
            ['from' => '/c', 'to' => '', 'status' => 410],
            ['from' => '/d', 'to' => '/x', 'status' => 999],
        ];

        self::assertSame(302, $this->to($rows, '/a')['status']);
        self::assertSame(307, $this->to($rows, '/b')['status']);
        self::assertSame(['status' => 410, 'location' => null], $this->to($rows, '/c'));
        self::assertSame(301, $this->to($rows, '/d')['status']);
    }

    public function test_unsafe_rules_are_ignored(): void
    {
        $rows = [
            ['from' => '/self', 'to' => '/SELF/', 'status' => 301],
            ['from' => '/abs-self', 'to' => 'https://www.example.com/abs-self', 'status' => 301],
            ['from' => '/nest', 'to' => '/nest/archive', 'status' => 301, 'match' => 'prefix'],
            ['from' => '/cp/x', 'to' => '/y', 'status' => 301],
            ['from' => '/api', 'to' => '/y', 'status' => 301],
            ['from' => '/sitemap.xml', 'to' => '/y', 'status' => 301],
            ['from' => '/', 'to' => '/y', 'status' => 301],
            ['from' => '/empty-target', 'to' => '', 'status' => 301],
            ['from' => '/off', 'to' => '/y', 'status' => 301, 'enabled' => false],
            ['from' => 'https://other.com/x', 'to' => '/y', 'status' => 301],
        ];

        foreach (['/self', '/abs-self', '/nest/a', '/cp/x', '/api', '/sitemap.xml', '/', '/empty-target', '/off', '/x'] as $path) {
            self::assertNull($this->to($rows, $path), "{$path} must not be redirected");
        }
    }

    public function test_loops_are_ignored_and_chains_take_one_hop(): void
    {
        $rows = [
            ['from' => '/loop-a', 'to' => '/loop-b', 'status' => 301],
            ['from' => '/loop-b', 'to' => '/loop-a', 'status' => 301],
            ['from' => '/c1', 'to' => '/c2', 'status' => 301],
            ['from' => '/c2', 'to' => '/c3', 'status' => 301],
            ['from' => '/c3', 'to' => '/final', 'status' => 301],
        ];

        self::assertNull($this->to($rows, '/loop-a'));
        self::assertSame(['status' => 301, 'location' => '/final'], $this->to($rows, '/c1'));
    }

    public function test_a_temporary_hop_keeps_the_chain_temporary(): void
    {
        $rows = [
            ['from' => '/a', 'to' => '/b', 'status' => 301],
            ['from' => '/b', 'to' => '/c', 'status' => 302],
        ];

        self::assertSame(['status' => 302, 'location' => '/c'], $this->to($rows, '/a'));
    }

    public function test_prefix_moves_the_rest_of_the_path_and_exact_wins(): void
    {
        $rows = [
            ['from' => '/old-blog', 'to' => '/blogs', 'status' => 301, 'match' => 'prefix'],
            ['from' => '/old-blog/special', 'to' => '/contact', 'status' => 301],
        ];

        self::assertSame('/blogs/My-Post', $this->to($rows, '/old-blog/My-Post')['location']);
        self::assertSame('/blogs', $this->to($rows, '/old-blog')['location']);
        self::assertSame('/contact', $this->to($rows, '/old-blog/special')['location']);
        self::assertNull($this->to($rows, '/old-blogger'), 'a prefix stops at a path segment');
        self::assertSame('/blogs/evil.com', $this->to($rows, '/old-blog//evil.com')['location'], 'no protocol-relative output');
    }

    public function test_query_handling(): void
    {
        $rows = [
            ['from' => '/form?package=hr', 'to' => '/hr-form', 'status' => 301],
            ['from' => '/qf', 'to' => '/about?tab=en#top', 'status' => 301],
            ['from' => '/plain', 'to' => '/about', 'status' => 301],
        ];

        self::assertNull($this->to($rows, '/form'), 'a query rule never takes the bare path');
        self::assertNull($this->to($rows, '/form', ['package' => 'x']));
        self::assertSame('/hr-form?utm_source=fb', $this->to($rows, '/form', ['package' => 'hr', 'utm_source' => 'fb'])['location']);
        self::assertSame('/about?tab=en&utm_source=fb#top', $this->to($rows, '/qf', ['utm_source' => 'fb'])['location']);
        self::assertSame('/about?utm_source=fb', $this->to($rows, '/plain', ['utm_source' => 'fb'])['location']);
    }

    public function test_same_site_absolute_targets_become_paths_and_external_ones_are_kept(): void
    {
        $rows = [
            ['from' => '/local', 'to' => 'http://www.example.com/about', 'status' => 301],
            ['from' => '/away', 'to' => 'https://partner.com/x?y=1', 'status' => 301],
            ['from' => 'https://example.com/abs-old', 'to' => '/about', 'status' => 301],
        ];

        self::assertSame('/about', $this->to($rows, '/local')['location']);
        self::assertSame('https://partner.com/x?y=1', $this->to($rows, '/away')['location']);
        self::assertSame('/about', $this->to($rows, '/abs-old')['location']);
    }

    public function test_redirects_reports_paths_taken_over(): void
    {
        $resolver = $this->resolver([['from' => '/gone', 'to' => '/new', 'status' => 301]]);

        self::assertTrue($resolver->redirects('/Gone/'));
        self::assertFalse($resolver->redirects('/stays'));
    }
}
