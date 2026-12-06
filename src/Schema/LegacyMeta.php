<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Schema;

/**
 * What a project's hand-written meta field (`legacy_meta` in the profile) still
 * contributes once structured fields exist: values that fill gaps, its JSON-LD,
 * and the remaining meta tags. Loose text -- a pasted keyword list, a stray
 * sentence -- is dropped; it was being printed into <head> as is.
 *
 * Shared by the head (EntryMapper) and silaseo:migrate-fields, so a migration
 * moves exactly what the head would have read.
 */
final class LegacyMeta
{
    /**
     * Keys the head already renders from structured fields. A copy of one in the
     * hand-written markup is used only to fill a gap, never printed twice.
     */
    public const RENDERED_META = [
        'description', 'robots', 'viewport', 'charset',
        'og:title', 'og:description', 'og:url', 'og:type', 'og:image', 'og:locale', 'og:site_name',
        'twitter:card', 'twitter:title', 'twitter:description', 'twitter:image', 'twitter:site',
    ];

    public function __construct(private readonly RawMetaParser $parser = new RawMetaParser())
    {
    }

    /**
     * @return array{description: string|null, image: string|null, robots: list<string>, schema: list<array<string,mixed>>, meta: list<array{key: string, content: string, property: bool}>}
     */
    public function read(mixed $raw): array
    {
        $parsed = $this->parser->parse(self::text($raw));

        $legacy = ['description' => null, 'image' => null, 'robots' => [], 'schema' => $parsed['schema'], 'meta' => []];

        foreach ($parsed['meta'] as $tag) {
            $key = strtolower($tag['key']);

            if ($key === 'description' || $key === 'og:description') {
                $legacy['description'] ??= $tag['content'];
            } elseif ($key === 'og:image' || $key === 'twitter:image') {
                $legacy['image'] ??= preg_match('#^https?://#i', $tag['content']) ? $tag['content'] : null;
            } elseif ($key === 'robots') {
                $legacy['robots'] = array_map(static fn (string $t): string => strtolower(trim($t)), explode(',', $tag['content']));
            }

            if (! in_array($key, self::RENDERED_META, true)) {
                $legacy['meta'][] = $tag;
            }
        }

        return $legacy;
    }

    /**
     * Every meta tag in the markup, in order, before any filtering.
     *
     * @return list<array{key: string, content: string, property: bool}>
     */
    public function tags(mixed $raw): array
    {
        return $this->parser->parse(self::text($raw))['meta'];
    }

    /**
     * The JSON-LD nodes in the markup.
     *
     * @return list<array<string,mixed>>
     */
    public function schema(mixed $raw): array
    {
        return $this->parser->parse(self::text($raw))['schema'];
    }

    /**
     * The markup as a string: a `code` field stores ['code' => '…', 'mode' => '…'].
     */
    public static function text(mixed $raw): ?string
    {
        if (is_array($raw)) {
            $raw = $raw['code'] ?? null;
        }

        return is_string($raw) || $raw instanceof \Stringable ? (string) $raw : null;
    }
}
