<?php

declare(strict_types=1);

namespace SilaSeo\Statamic;

use SilaSeo\Core\Schema\Types\Article;
use SilaSeo\Core\Schema\Types\Blog;
use SilaSeo\Core\Schema\Types\BlogPosting;
use SilaSeo\Core\Schema\Types\BreadcrumbList;
use SilaSeo\Core\Schema\Types\Course;
use SilaSeo\Statamic\Schema\RawMetaParser;

/**
 * Pure mapping from a Statamic entry's extracted SEO field values to a cascade
 * payload (+ JSON-LD). Framework-agnostic and unit-testable without booting
 * Statamic; the version-specific value extraction lives in the gateway drivers.
 */
final class EntryMapper
{
    public function __construct(
        private readonly RawMetaParser $rawMeta = new RawMetaParser(),
    ) {
    }

    /**
     * @param array<string,mixed> $fields  seo_title, seo_description, seo_image(url), seo_canonical, noindex(bool), nofollow(bool), schema_json(raw JSON-LD string)
     * @param array<string,mixed> $context fallback_title, fallback_image, url, locale, schema_type, publisher_id, date_published, date_modified, author, author_url, article_section
     *
     * @return array<string,mixed>
     */
    public function toPayload(array $fields, array $context): array
    {
        $legacy = $this->legacy($fields['legacy_meta'] ?? null);

        $title = $this->firstFilled($fields['seo_title'] ?? null, $context['fallback_title'] ?? null);
        $description = $this->firstFilled($fields['seo_description'] ?? null, $legacy['description']);
        $image = $this->firstFilled($fields['seo_image'] ?? null, $context['fallback_image'] ?? null, $legacy['image']);
        $canonical = $this->trimToNull($fields['seo_canonical'] ?? null);

        $payload = [
            'title' => $title,
            'description' => $description,
            'image' => $image,
            'canonical' => $canonical,
            // Open Graph's "article" is for articles; a course, a page or a listing is a website.
            'og_type' => in_array((string) ($context['schema_type'] ?? 'Article'), ['Article', 'BlogPosting', 'NewsArticle', 'TechArticle'], true) ? 'article' : 'website',
        ];

        $noindex = ! empty($fields['noindex']) || in_array('noindex', $legacy['robots'], true);
        $nofollow = ! empty($fields['nofollow']) || in_array('nofollow', $legacy['robots'], true);

        if ($noindex) {
            $payload['robots'] = ['noindex', $nofollow ? 'nofollow' : 'follow'];
        } elseif ($nofollow) {
            $payload['robots'] = ['nofollow'];
        }

        $schema = $this->buildSchemaGraph($fields, $context, $title, $description, $image, $legacy['schema']);
        $schema = $this->withBreadcrumbs($schema, (array) ($context['breadcrumbs'] ?? []));

        if ($schema !== []) {
            $payload['schema'] = $schema;
        }

        if ($legacy['meta'] !== []) {
            $payload['meta'] = $legacy['meta'];
        }

        return array_filter($payload, static fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * The entry's JSON-LD: the auto-mapped typed node (when a title exists) plus
     * any raw JSON-LD the editor supplied as an override.
     *
     * @param array<string,mixed> $fields
     * @param array<string,mixed> $context
     *
     * @return list<array<string,mixed>>
     */
    private function buildSchemaGraph(array $fields, array $context, ?string $title, ?string $description, ?string $image, array $legacySchema = []): array
    {
        // Hand-written JSON-LD: the schema field, else what an editor pasted into
        // the legacy meta field before the schema field existed.
        $handWritten = $this->parseRawSchema($fields['schema_json'] ?? null);

        if ($handWritten === []) {
            $handWritten = $legacySchema;
        }

        if ($title === null) {
            return $handWritten;
        }

        $auto = $this->buildSchema((string) ($context['schema_type'] ?? 'Article'), $title, $description, $image, $context);

        // A hand-written node of the same kind replaces the automatic one (two
        // Course or two Article blocks for one page is what this prevents); any
        // other kind -- an FAQPage on a course page -- is added beside it.
        return $this->sameKind($handWritten, (string) $auto['@type'])
            ? $handWritten
            : [...$handWritten, $auto];
    }

    private const ARTICLE_KIND = ['Article', 'BlogPosting', 'NewsArticle', 'TechArticle', 'Blog'];

    private const PAGE_KIND = ['WebPage', 'AboutPage', 'ContactPage', 'CollectionPage', 'ItemPage', 'ProfilePage', 'SearchResultsPage'];

    /**
     * @param list<array<string,mixed>> $nodes
     */
    private function sameKind(array $nodes, string $type): bool
    {
        $kind = match (true) {
            in_array($type, self::ARTICLE_KIND, true) => self::ARTICLE_KIND,
            in_array($type, self::PAGE_KIND, true) => self::PAGE_KIND,
            default => [$type],
        };

        foreach ($nodes as $node) {
            if (array_intersect((array) ($node['@type'] ?? []), $kind) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Decode an editor-supplied raw JSON-LD override into one or more nodes.
     *
     * Editors paste whatever a schema generator hands them: a bare object, a bare
     * array, a `@graph` wrapper, or -- most commonly -- a full
     * `<script type="application/ld+json">...</script>` block copied verbatim.
     * Accepting only bare JSON silently dropped the wrapped form, so the auto node
     * kept rendering and the override looked like it did nothing. Parsing is
     * delegated to {@see RawMetaParser}, which unwraps the script tag (and CDATA /
     * entity-encoded markup), keeps only nodes carrying an `@type`, and never
     * throws -- a typo yields no node rather than a broken page head.
     *
     * @return list<array<string,mixed>>
     */
    private function parseRawSchema(mixed $raw): array
    {
        // The override is authored in a `code` fieldtype, whose augmented value is
        // a Statamic ArrayableString (a stringable object), not a bare string.
        // Coerce it so a pasted JSON-LD block is parsed instead of silently
        // falling through to the auto-generated node.
        if ($raw instanceof \Stringable) {
            $raw = (string) $raw;
        } elseif (is_array($raw)) {
            $raw = is_string($raw['code'] ?? null) ? $raw['code'] : null;
        }

        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }

        return $this->rawMeta->parse($raw)['schema'];
    }

    /**
     * Build the auto-generated typed node for the entry.
     *
     * A blog listing page renders as `Blog`; a post as `BlogPosting`; anything
     * else as `Article`. The headline/name is the CLEAN entry title (the
     * `fallback_title`), not the SEO title, so a "%title% | Brand" pattern never
     * leaks into structured data. A post also carries its publication dates,
     * author, section, and a publisher reference to the site-wide Organization.
     *
     * @param array<string,mixed> $context fallback_title, locale, url, publisher_id, date_published, date_modified, author, author_url, article_section
     *
     * @return array<string,mixed>
     */
    private function buildSchema(string $type, string $title, ?string $description, ?string $image, array $context): array
    {
        $language = $this->trimToNull($context['in_language'] ?? null) ?? $this->trimToNull($context['locale'] ?? null);
        $url = $this->trimToNull($context['url'] ?? null);
        $publisherId = $this->trimToNull($context['publisher_id'] ?? null);

        // The clean entry title (without any "| Brand" suffix the SEO title may
        // carry) is the correct schema headline/name. content_title is the raw
        // entry title; fallback_title and $title are last resorts.
        $name = $this->firstFilled($context['content_title'] ?? null, $context['fallback_title'] ?? null, $title) ?? $title;

        if ($type === 'WebPage') {
            // A plain page (home, about, contact): not an article with a headline.
            return array_filter([
                '@type' => 'WebPage',
                'name' => $name,
                'description' => $description,
                'url' => $url,
                'inLanguage' => $language,
            ], static fn (mixed $v): bool => $v !== null && $v !== '');
        }

        if ($type === 'Course') {
            // Google requires a description and a provider for Course rich results.
            return (new Course($name))
                ->description($description)
                ->url($url)
                ->image($image)
                ->inLanguage($language)
                ->providerId($publisherId)
                ->toArray();
        }

        if ($type === 'Blog') {
            return (new Blog($name))
                ->description($description)
                ->image($image)
                ->url($url)
                ->inLanguage($language)
                ->publisherId($publisherId)
                ->toArray();
        }

        $article = $type === 'BlogPosting'
            ? new BlogPosting($this->headline($name))
            : new Article($this->headline($name));

        return $article
            ->description($description)
            ->image($image)
            ->inLanguage($language)
            ->mainEntityOfPage($url)
            ->datePublished($this->trimToNull($context['date_published'] ?? null))
            ->dateModified($this->trimToNull($context['date_modified'] ?? null))
            ->author($this->trimToNull($context['author'] ?? null), $this->trimToNull($context['author_url'] ?? null))
            ->articleSection($this->trimToNull($context['article_section'] ?? null))
            ->publisherId($publisherId)
            ->toArray();
    }

    /**
     * Append the automatic BreadcrumbList unless the page wrote its own.
     *
     * @param list<array<string,mixed>>          $schema
     * @param array<int, array<string, string>> $crumbs
     *
     * @return list<array<string,mixed>>
     */
    private function withBreadcrumbs(array $schema, array $crumbs): array
    {
        if (count($crumbs) < 2) {
            return $schema;
        }

        foreach ($schema as $node) {
            if (in_array('BreadcrumbList', (array) ($node['@type'] ?? []), true)) {
                return $schema;
            }
        }

        $list = new BreadcrumbList();

        foreach ($crumbs as $crumb) {
            if (is_string($crumb['name'] ?? null) && is_string($crumb['url'] ?? null)) {
                $list->add($crumb['name'], $crumb['url']);
            }
        }

        $schema[] = $list->toArray();

        return $schema;
    }

    /**
     * Keys the head already renders from structured fields. A copy of one in the
     * hand-written markup is used only to fill a gap, never printed twice.
     */
    private const RENDERED_META = [
        'description', 'robots', 'viewport', 'charset',
        'og:title', 'og:description', 'og:url', 'og:type', 'og:image', 'og:locale', 'og:site_name',
        'twitter:card', 'twitter:title', 'twitter:description', 'twitter:image', 'twitter:site',
    ];

    /**
     * What a project's hand-written meta field (`legacy_meta` in the profile)
     * still contributes once structured fields exist: values that fill gaps, its
     * JSON-LD, and the remaining meta tags. Loose text -- a pasted keyword list,
     * a stray sentence -- is dropped; it was being printed into <head> as is.
     *
     * @return array{description: string|null, image: string|null, robots: list<string>, schema: list<array<string,mixed>>, meta: list<array{key: string, content: string, property: bool}>}
     */
    private function legacy(mixed $raw): array
    {
        $parsed = $this->rawMeta->parse(is_string($raw) || $raw instanceof \Stringable ? (string) $raw : null);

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
     * schema.org headline is capped at 110 characters; longer titles are cut so
     * the node stays valid (the visible <title>/<h1> keep the full text).
     */
    private function headline(string $title): string
    {
        return mb_strlen($title) <= 110 ? $title : mb_substr($title, 0, 110);
    }

    private function firstFilled(mixed ...$values): ?string
    {
        foreach ($values as $value) {
            $clean = $this->trimToNull($value);

            if ($clean !== null) {
                return $clean;
            }
        }

        return null;
    }

    private function trimToNull(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}