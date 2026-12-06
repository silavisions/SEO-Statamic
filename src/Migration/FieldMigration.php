<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Migration;

use SilaSeo\Statamic\Fields\FieldMap;
use SilaSeo\Statamic\Fields\FieldResolver;
use SilaSeo\Statamic\Fields\ValueReader;
use SilaSeo\Statamic\Locale\SingleSiteLocaleStrategy;
use SilaSeo\Statamic\Schema\LegacyMeta;

/**
 * Moves one entry's SEO values from a project's own handles (a profile's
 * `fields`) to the package's handles, and empties the hand-written meta field
 * (`legacy_meta`) into the structured fields that now render the same tags.
 *
 * Pure: arrays in, arrays out, no Statamic. An entry is changed only when the
 * head it renders is the same before and after -- every locale's title,
 * description, image, canonical, robots, schema and extra meta tags are worked
 * out with the old profile on the old data and the new profile on the new data,
 * and any difference leaves the entry as it was. The one difference allowed is
 * the one the migration exists for: a `keywords` meta tag is dropped (search
 * engines ignore it).
 */
final class FieldMigration
{
    /** Meta tags dropped from the legacy field, beyond what the head already renders. */
    private const DROPPED_META = ['keywords'];

    /** Tags the head renders from structured fields; a copy in the legacy field is never printed. */
    private const REDUNDANT_META = [
        'viewport', 'charset',
        'og:title', 'og:url', 'og:type', 'og:locale', 'og:site_name',
        'twitter:card', 'twitter:title', 'twitter:description', 'twitter:site',
    ];

    private readonly FieldMap $from;

    private readonly FieldMap $after;

    /** @var array<string, string> key => target handle */
    private readonly array $to;

    /** @var list<array{key: string, from: string, to: string}> concrete handle moves */
    private readonly array $moves;

    /** @var list<string> */
    private readonly array $suffixes;

    private readonly LegacyMeta $legacy;

    /**
     * @param array<string, mixed>       $fromProfile the profile the content was written for
     * @param array<string, string|null> $toFields    logical key => handle the content moves to
     * @param list<string>               $drop        top-level keys to delete (stray fields)
     */
    public function __construct(
        private readonly array $fromProfile,
        array $toFields,
        private readonly array $drop = [],
    ) {
        $this->from = FieldMap::fromArray($fromProfile);
        $this->legacy = new LegacyMeta();

        $to = [];

        foreach (FieldMap::KEYS as $key) {
            if (is_string($toFields[$key] ?? null) && trim($toFields[$key]) !== '') {
                $to[$key] = trim($toFields[$key]);
            }
        }

        $this->to = $to;

        $suffixes = array_values(array_unique(['', ...array_values($this->from->suffixes())]));
        $this->suffixes = $suffixes;

        $moves = [];

        foreach (FieldMap::KEYS as $key) {
            $source = $this->from->primary($key);
            $target = $to[$key] ?? null;

            if ($source === null || $target === null || $source === $target) {
                continue;
            }

            foreach ($this->from->isSuffixable($key) ? $suffixes : [''] as $suffix) {
                $moves[] = ['key' => $key, 'from' => $source . $suffix, 'to' => $target . $suffix];
            }
        }

        $this->moves = $moves;
        $this->after = FieldMap::fromArray($this->afterProfile());
    }

    /**
     * The profile the project should run once its content is migrated: the old
     * one with the moved keys pointing at their new handles. Where the legacy
     * field held one language's JSON-LD, the schema field becomes language-aware
     * so that language keeps it.
     *
     * @return array<string, mixed>
     */
    public function afterProfile(): array
    {
        $profile = $this->fromProfile;
        $fields = is_array($profile['fields'] ?? null) ? $profile['fields'] : [];

        foreach ($this->moves as $move) {
            $fields[$move['key']] = $this->to[$move['key']];
        }

        $profile['fields'] = $fields;

        if ($this->hasLegacy() && count($this->suffixes) > 1 && isset($this->to['schema_json'])) {
            $suffixable = (array) ($profile['suffixable'] ?? FieldMap::KEYS);

            if (! in_array('schema_json', $suffixable, true)) {
                $suffixable[] = 'schema_json';
            }

            $profile['suffixable'] = array_values($suffixable);
        }

        return $profile;
    }

    /**
     * @return list<array{key: string, from: string, to: string}>
     */
    public function moves(): array
    {
        return $this->moves;
    }

    public function legacyHandle(): ?string
    {
        return $this->from->legacyMetaHandle();
    }

    public function hasWork(): bool
    {
        return $this->moves !== [] || $this->hasLegacy() || $this->drop !== [];
    }

    /**
     * @param array<string, mixed> $data an entry's own data
     *
     * @return array{status: 'unchanged'|'migrate'|'skipped', data: array<string, mixed>, notes: list<string>, problems: list<string>, attention: list<string>}
     */
    public function migrate(array $data): array
    {
        $new = $data;
        $notes = [];
        $problems = [];
        $attention = [];

        foreach ($this->moves as $move) {
            if (! array_key_exists($move['from'], $new)) {
                continue;
            }

            $value = $new[$move['from']];

            if (! FieldResolver::isFilled($value)) {
                unset($new[$move['from']]);

                continue;
            }

            $existing = $new[$move['to']] ?? null;

            if (FieldResolver::isFilled($existing) && $existing !== $value) {
                $problems[] = "{$move['to']} already holds a different value than {$move['from']}";

                continue;
            }

            $new[$move['to']] = $value;
            unset($new[$move['from']]);
            $notes[] = "{$move['from']} -> {$move['to']}";
        }

        if ($this->hasLegacy()) {
            $new = $this->migrateLegacy($data, $new, $notes, $problems, $attention);
        }

        foreach ($this->drop as $key) {
            if (array_key_exists($key, $new)) {
                unset($new[$key]);
                $notes[] = "{$key} removed";
            }
        }

        if ($new === $data && $problems === []) {
            return ['status' => 'unchanged', 'data' => $data, 'notes' => [], 'problems' => [], 'attention' => $attention];
        }

        if ($new !== $data) {
            foreach ($this->differences($data, $new) as $difference) {
                $problems[] = "the page would change: {$difference}";
            }
        }

        if ($problems !== []) {
            return ['status' => 'skipped', 'data' => $data, 'notes' => $notes, 'problems' => $problems, 'attention' => $attention];
        }

        return ['status' => 'migrate', 'data' => $new, 'notes' => $notes, 'problems' => [], 'attention' => $attention];
    }

    private function hasLegacy(): bool
    {
        return $this->from->legacyMetaHandle() !== null;
    }

    /**
     * @param array<string, mixed> $original
     * @param array<string, mixed> $new
     * @param list<string>         $notes
     * @param list<string>         $problems
     * @param list<string>         $attention
     *
     * @return array<string, mixed>
     */
    private function migrateLegacy(array $original, array $new, array &$notes, array &$problems, array &$attention): array
    {
        $handle = (string) $this->from->legacyMetaHandle();
        $schemaHandle = $this->to['schema_json'] ?? null;
        $descriptionHandle = $this->to['description'] ?? null;

        // A schema field filled before the migration already overrides every
        // language's hand-written JSON-LD: the legacy copy was never printed.
        $sourceSchema = $this->from->primary('schema_json');
        $schemaOverridden = $sourceSchema !== null && FieldResolver::isFilled($original[$sourceSchema] ?? null);

        // A language-less description already answers every language: a legacy
        // description was then only ever read where that one was empty.
        $bareDescription = $descriptionHandle !== null && FieldResolver::isFilled($new[$descriptionHandle] ?? null);

        foreach ($this->suffixes as $suffix) {
            $field = $handle . $suffix;
            $raw = $new[$field] ?? null;
            $text = LegacyMeta::text($raw);

            if ($text === null || trim($text) === '') {
                continue;
            }

            $tags = $this->legacy->tags($text);
            $nodes = $this->legacy->schema($text);
            $loose = self::looseText($text);

            // Text outside any tag (a pasted keyword list, a sentence meant as the
            // description) is not printed, but it is an editor's words: it stays
            // in the field for a person to move.
            if ($loose !== '') {
                $attention[] = "{$field}: text outside any tag, left in place (not printed on the page; move it by hand): " . mb_strimwidth($loose, 0, 80, '...');
            }

            // Nothing in it the package reads: leave the field exactly as written.
            if ($tags === [] && $nodes === []) {
                continue;
            }

            $kept = [];
            $keptSchema = [];
            $description = null;

            foreach ($tags as $tag) {
                $key = strtolower($tag['key']);

                if ($key === 'description' || $key === 'og:description') {
                    $description ??= $tag['content'];
                } elseif (in_array($key, self::DROPPED_META, true)) {
                    $notes[] = "{$field}: {$key} dropped";
                } elseif ($key === 'robots') {
                    if (! $this->robotsToToggles($tag['content'], $new, $notes, $field)) {
                        $kept[] = $tag;
                    }
                } elseif (! in_array($key, self::REDUNDANT_META, true)) {
                    $kept[] = $tag; // og:image fills a gap; anything else is printed as is
                }
            }

            if ($description !== null && $descriptionHandle !== null) {
                $target = $descriptionHandle . ($this->from->isSuffixable('description') ? $suffix : '');

                $reached = $target === $descriptionHandle
                    ? ! $bareDescription
                    : ! $bareDescription && ($new[$descriptionHandle] ?? null) !== $description;

                if ($reached && ! FieldResolver::isFilled($new[$target] ?? null)) {
                    $new[$target] = $description;
                    $notes[] = "{$field}: description -> {$target}";
                }
            }

            if ($nodes !== []) {
                $target = $schemaHandle !== null ? $schemaHandle . $suffix : null;

                if ($schemaOverridden) {
                    $notes[] = "{$field}: JSON-LD dropped (the schema field already overrides it)";
                } elseif ($target === null || FieldResolver::isFilled($new[$target] ?? null)) {
                    $keptSchema = $nodes;
                    $problems[] = "{$field}: JSON-LD kept, " . ($target === null ? 'no schema field to move it to' : "{$target} is already filled");
                } else {
                    $new[$target] = self::json($nodes);
                    $notes[] = "{$field}: JSON-LD -> {$target}";
                }
            }

            $rebuilt = trim(self::markup($kept, $keptSchema) . "\n" . $loose);

            if ($rebuilt === '') {
                unset($new[$field]);
                $notes[] = "{$field} emptied";
            } else {
                $new[$field] = is_array($raw) ? ['code' => $rebuilt] + $raw : $rebuilt;

                if (count($kept) > 0) {
                    $notes[] = "{$field}: kept " . implode(', ', array_map(static fn (array $t): string => $t['key'], $kept));
                }
            }
        }

        return $new;
    }

    /**
     * A robots tag becomes the noindex / nofollow toggles. False when the tag
     * says something the toggles cannot (it is then kept as written).
     *
     * @param array<string, mixed> $data
     * @param list<string>         $notes
     */
    private function robotsToToggles(string $content, array &$data, array &$notes, string $field): bool
    {
        $tokens = array_values(array_filter(array_map(
            static fn (string $t): string => strtolower(trim($t)),
            explode(',', $content),
        )));

        foreach ($tokens as $token) {
            if (! in_array($token, ['index', 'noindex', 'follow', 'nofollow', 'all'], true)) {
                return false;
            }
        }

        foreach (['noindex' => 'robots', 'nofollow' => 'nofollow'] as $token => $key) {
            if (! in_array($token, $tokens, true)) {
                continue;
            }

            $handle = $this->to[$key] ?? null;

            if ($handle === null) {
                return false;
            }

            $data[$handle] = true;
            $notes[] = "{$field}: robots {$token} -> {$handle}";
        }

        return true;
    }

    /**
     * Where the head of one entry would differ, e.g. "ar.description".
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     *
     * @return list<string>
     */
    private function differences(array $before, array $after): array
    {
        $differences = [];
        $locales = array_keys($this->from->suffixes()) ?: ['default'];

        foreach ($locales as $locale) {
            $old = $this->view($before, $this->from, $locale);
            $new = $this->view($after, $this->after, $locale);

            foreach ($old as $key => $value) {
                if ($value !== $new[$key]) {
                    $differences[] = "{$locale}.{$key}";
                }
            }
        }

        return $differences;
    }

    /**
     * What the head reads from one entry for one locale.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function view(array $data, FieldMap $map, string $locale): array
    {
        $reader = new class () implements ValueReader {
            public function read(object $entry, string $handle): mixed
            {
                return $entry->data[$handle] ?? null;
            }
        };

        $entry = (object) ['data' => $data];
        $resolver = new FieldResolver($map, $reader, new SingleSiteLocaleStrategy($locale));
        $legacy = $this->legacy->read($resolver->legacyMeta($entry, $locale));

        $schema = $this->legacy->schema(LegacyMeta::text($resolver->raw($entry, 'schema_json', $locale)));

        return [
            'title' => self::normal($resolver->raw($entry, 'title', $locale)),
            'description' => self::normal($resolver->raw($entry, 'description', $locale)) ?? $legacy['description'],
            'image' => self::normal($resolver->raw($entry, 'image', $locale)) ?? $legacy['image'],
            'canonical' => self::normal($resolver->raw($entry, 'canonical', $locale)),
            'noindex' => $resolver->bool($entry, 'robots', $locale) || in_array('noindex', $legacy['robots'], true),
            'nofollow' => $resolver->bool($entry, 'nofollow', $locale) || in_array('nofollow', $legacy['robots'], true),
            'focus_keyword' => self::normal($resolver->raw($entry, 'focus_keyword', $locale)),
            'schema_type' => self::normal($resolver->raw($entry, 'schema_type', $locale)),
            'schema' => json_encode($schema !== [] ? $schema : $legacy['schema']),
            'meta' => json_encode(array_values(array_filter(
                $legacy['meta'],
                static fn (array $tag): bool => ! in_array(strtolower($tag['key']), self::DROPPED_META, true),
            ))),
        ];
    }

    private static function normal(mixed $value): ?string
    {
        if (is_array($value) && array_key_exists('code', $value)) {
            $value = $value['code'];
        }

        if (is_string($value) || $value instanceof \Stringable) {
            $value = trim((string) $value);

            return $value === '' ? null : $value;
        }

        if ($value === null || $value === false || $value === []) {
            return null;
        }

        return is_scalar($value) ? (string) $value : (string) json_encode($value);
    }

    /**
     * @param list<array<string, mixed>> $nodes
     */
    private static function json(array $nodes): string
    {
        return (string) json_encode(
            count($nodes) === 1 ? $nodes[0] : $nodes,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    /**
     * @param list<array{key: string, content: string, property: bool}> $tags
     * @param list<array<string, mixed>>                                 $schema
     */
    private static function markup(array $tags, array $schema): string
    {
        $lines = [];

        foreach ($tags as $tag) {
            $lines[] = sprintf(
                '<meta %s="%s" content="%s">',
                $tag['property'] ? 'property' : 'name',
                htmlspecialchars($tag['key'], ENT_QUOTES, 'UTF-8'),
                htmlspecialchars($tag['content'], ENT_QUOTES, 'UTF-8'),
            );
        }

        if ($schema !== []) {
            $lines[] = '<script type="application/ld+json">' . self::json($schema) . '</script>';
        }

        return implode("\n", $lines);
    }

    /**
     * The text outside the markup's tags (a pasted keyword list), or ''.
     */
    private static function looseText(string $markup): string
    {
        if (preg_match('#^\s*[\[{]#', $markup) === 1) {
            return ''; // bare JSON-LD, read as schema
        }

        if (preg_match('#<\s*(script|meta)\b#i', $markup) !== 1 && str_contains($markup, '&lt;')) {
            $markup = html_entity_decode($markup, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        $rest = (string) preg_replace(
            ['#<script\b[^>]*>.*?</script\s*>#is', '#<meta\b[^>]*>#i', '#<!--.*?-->#s'],
            '',
            $markup,
        );

        return trim((string) preg_replace('/\s+/u', ' ', $rest));
    }
}
