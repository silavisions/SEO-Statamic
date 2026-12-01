<?php

declare(strict_types=1);

namespace SilaSeo\Core\Redirects;

/**
 * Decides where a request is redirected, from a list of editor-managed rules.
 * Framework-free so every edge case is unit-tested without a server.
 *
 * A rule is ['from' => string, 'to' => string, 'status' => int, 'match' => 'exact'|'prefix'].
 *
 *  - Paths compare decoded, case-insensitively, without surrounding slashes, so
 *    "/Online-English/", "online-english" and a percent-encoded Arabic slug all
 *    match the rule an editor typed.
 *  - A `from` carrying a query (/form?package=x) only matches requests with those
 *    values, and those keys are not carried over to the target.
 *  - A `to` keeps its own ?query and #fragment; the visitor's query (utm_*...) is
 *    appended.
 *  - A full URL on this site counts as a path, so the loop checks apply to it.
 *  - Unsafe rules are ignored, never followed: self-redirects, a prefix whose
 *    target lives under itself (/blog -> /blog/archive), protected paths (the CP,
 *    APIs), loops (A -> B -> A). Chains (A -> B -> C) resolve in one hop, and a
 *    temporary hop anywhere keeps the whole chain temporary.
 */
final class RedirectResolver
{
    private const MAX_HOPS = 10;

    /** @var list<array{from:string, query:array<string,string>, to:string, status:int, prefix:bool}> */
    private array $rules = [];

    /**
     * @param list<array<string,mixed>> $rows
     * @param list<string>              $ownHosts  hosts of this site (www. is ignored)
     * @param list<string>              $protected path prefixes rules may never take over
     */
    public function __construct(array $rows, private readonly array $ownHosts = [], private readonly array $protected = [])
    {
        foreach ($rows as $row) {
            if (($rule = $this->rule($row)) !== null) {
                $this->rules[] = $rule;
            }
        }

        // Rules requiring a query first, then exact before prefix, then the longest path.
        usort($this->rules, static fn (array $a, array $b): int => [! $a['query'], $a['prefix'], -mb_strlen($a['from'])]
            <=> [! $b['query'], $b['prefix'], -mb_strlen($b['from'])]);
    }

    /**
     * @param array<string,mixed> $query the request's query parameters
     *
     * @return array{status:int, location:?string}|null location is a path or absolute URL; null for 410
     */
    public function resolve(string $path, array $query = []): ?array
    {
        $normalized = self::normalize($path);
        if ($normalized === '' || $this->isProtected($normalized)) {
            return null;
        }

        $rule = $this->match($normalized, $query);
        if ($rule === null) {
            return null;
        }

        if ($rule['status'] === 410) {
            return ['status' => 410, 'location' => null];
        }

        $status = $rule['status'];
        $target = $this->target(self::clean($path), $rule);
        $seen = [$normalized => true];

        for ($i = 0; $i < self::MAX_HOPS && ! self::isAbsolute($target); $i++) {
            $targetPath = self::normalize($target);
            if ($targetPath === '') {
                break;
            }
            if (isset($seen[$targetPath])) {
                return null; // a loop: ignore the rule rather than redirect forever
            }
            $seen[$targetPath] = true;

            parse_str((string) parse_url($target, PHP_URL_QUERY), $targetQuery);
            $next = $this->match($targetPath, $targetQuery);
            if ($next === null || $next['status'] === 410) {
                break;
            }
            if (in_array($next['status'], [302, 307], true)) {
                $status = $next['status'];
            }
            $target = $this->target(self::clean($target), $next);
        }

        $carry = $rule['query'] !== [] ? array_diff_key($query, $rule['query']) : $query;

        return ['status' => $status, 'location' => self::withQuery($target, $carry)];
    }

    /**
     * True when some rule takes over this path (used to keep such URLs out of sitemaps).
     */
    public function redirects(string $path): bool
    {
        $normalized = self::normalize($path);

        return $normalized !== '' && ! $this->isProtected($normalized) && $this->match($normalized, []) !== null;
    }

    /**
     * "/Online-English/" -> "online-english"; percent-encoding decoded.
     */
    public static function normalize(string $url): string
    {
        return mb_strtolower(self::clean($url));
    }

    /**
     * @param array<string,mixed> $row
     *
     * @return array{from:string, query:array<string,string>, to:string, status:int, prefix:bool}|null
     */
    private function rule(array $row): ?array
    {
        if (array_key_exists('enabled', $row) && ! $row['enabled']) {
            return null;
        }

        $rawFrom = $this->localize(trim((string) ($row['from'] ?? '')));
        if ($rawFrom === '' || self::isAbsolute($rawFrom)) {
            return null; // empty, or a URL on another domain that can never reach this site
        }

        $from = self::normalize($rawFrom);
        parse_str((string) parse_url($rawFrom, PHP_URL_QUERY), $fromQuery);
        $fromQuery = array_map(static fn ($v): string => is_array($v) ? '' : (string) $v, $fromQuery);

        $status = (int) ($row['status'] ?? 301);
        $status = in_array($status, [301, 302, 307, 308, 410], true) ? $status : 301;
        $prefix = ($row['match'] ?? 'exact') === 'prefix';
        $to = $this->localize(trim((string) ($row['to'] ?? '')));

        if ($from === '' || $this->isProtected($from)) {
            return null;
        }

        if ($status !== 410) {
            if ($to === '') {
                return null;
            }
            if (! self::isAbsolute($to)) {
                $toPath = self::normalize($to);
                if (($toPath === $from && $fromQuery === []) || ($prefix && str_starts_with($toPath . '/', $from . '/'))) {
                    return null;
                }
            }
        }

        return ['from' => $from, 'query' => $fromQuery, 'to' => $to, 'status' => $status, 'prefix' => $prefix];
    }

    /**
     * @param array<string,mixed> $query
     *
     * @return array{from:string, query:array<string,string>, to:string, status:int, prefix:bool}|null
     */
    private function match(string $path, array $query): ?array
    {
        foreach ($this->rules as $rule) {
            $hit = $rule['prefix']
                ? ($path === $rule['from'] || str_starts_with($path, $rule['from'] . '/'))
                : $path === $rule['from'];
            if (! $hit) {
                continue;
            }
            foreach ($rule['query'] as $key => $value) {
                $given = $query[$key] ?? null;
                if (! is_scalar($given) || (string) $given !== $value) {
                    continue 2;
                }
            }

            return $rule;
        }

        return null;
    }

    /**
     * @param array{from:string, query:array<string,string>, to:string, status:int, prefix:bool} $rule
     */
    private function target(string $source, array $rule): string
    {
        $to = $rule['to'];
        if (self::isAbsolute($to)) {
            return $to;
        }

        $parts = parse_url($to) ?: [];
        $path = self::clean($to);

        if ($rule['prefix']) {
            $rest = trim((string) preg_replace('#/{2,}#', '/', mb_substr($source, mb_strlen($rule['from']))), '/');
            $path = trim($path . ($rest !== '' ? '/' . $rest : ''), '/');
        }

        return '/' . $path
            . (($parts['query'] ?? '') !== '' ? '?' . $parts['query'] : '')
            . (($parts['fragment'] ?? '') !== '' ? '#' . $parts['fragment'] : '');
    }

    /**
     * @param array<string,mixed> $query
     */
    private static function withQuery(string $target, array $query): string
    {
        $fragment = '';
        if (($hash = strpos($target, '#')) !== false) {
            $fragment = substr($target, $hash);
            $target = substr($target, 0, $hash);
        }

        if (! self::isAbsolute($target)) {
            [$path, $own] = array_pad(explode('?', $target, 2), 2, '');
            $target = '/' . implode('/', array_map('rawurlencode', explode('/', ltrim($path, '/'))))
                . ($own !== '' ? '?' . $own : '');
        }

        if ($query !== []) {
            $target .= (str_contains($target, '?') ? '&' : '?') . http_build_query($query);
        }

        return $target . $fragment;
    }

    /** A full URL on this site becomes a path, so loop checks apply to it. */
    private function localize(string $url): string
    {
        if (! self::isAbsolute($url)) {
            return $url;
        }

        $host = preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
        $own = array_map(static fn (string $h): string => (string) preg_replace('/^www\./', '', strtolower($h)), $this->ownHosts);

        if ($host === '' || ! in_array($host, $own, true)) {
            return $url;
        }

        $parts = parse_url($url) ?: [];

        return ($parts['path'] ?? '/')
            . (isset($parts['query']) ? '?' . $parts['query'] : '')
            . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
    }

    private function isProtected(string $path): bool
    {
        foreach ($this->protected as $prefix) {
            $prefix = mb_strtolower(trim($prefix, '/'));
            if ($prefix !== '' && ($path === $prefix || str_starts_with($path, $prefix . '/'))) {
                return true;
            }
        }

        return false;
    }

    private static function clean(string $url): string
    {
        $path = parse_url(trim($url), PHP_URL_PATH);

        return trim(rawurldecode(is_string($path) ? $path : trim($url)), '/');
    }

    private static function isAbsolute(string $url): bool
    {
        return (bool) preg_match('#^https?://#i', $url);
    }
}
