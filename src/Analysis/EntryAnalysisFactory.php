<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Analysis;

use SilaSeo\Core\Analysis\AnalysisInput;
use SilaSeo\Statamic\Fields\FieldMap;
use Throwable;

/**
 * Builds an {@see AnalysisInput} from a Statamic entry, reading the SEO fields
 * plus a best-effort body text extraction.
 *
 * Fields are read through the site's field profile, like the head: on a site
 * whose meta description lives in `description` / `description_ar` the analysis
 * scores that, and keeps it out of the body text, instead of looking for a
 * `seo_description` that does not exist.
 */
final class EntryAnalysisFactory
{
    private readonly ?FieldMap $map;

    public function __construct(?FieldMap $map = null)
    {
        if ($map === null) {
            try {
                $map = app(FieldMap::class);
            } catch (Throwable) {
                $map = null;
            }
        }

        $this->map = $map instanceof FieldMap ? $map : null;
    }

    /**
     * Build from a raw publish-form values array (used by the live CP analyze endpoint).
     *
     * @param array<string,mixed> $values
     */
    public function fromValues(array $values, string $locale = 'en', string $pageType = 'article'): AnalysisInput
    {
        $read = fn (string $key): string => $this->firstFilled(...array_map(
            fn (string $handle): string => $this->arrayString($values, $handle),
            $this->candidates($key, $locale),
        ));

        return new AnalysisInput(
            focusKeyword: $read('focus_keyword'),
            title: $read('title'),
            description: $read('description'),
            slug: $this->arrayString($values, 'slug'),
            body: EntryTextExtractor::extract($values, $this->metaHandles()),
            locale: $locale,
            pageType: $pageType,
        );
    }

    public function fromEntry(object $entry, string $pageType = 'article'): AnalysisInput
    {
        $locale = $this->locale($entry);
        $read = fn (string $key): string => $this->firstFilled(...array_map(
            fn (string $handle): string => $this->string($entry, $handle),
            $this->candidates($key, $locale),
        ));

        return new AnalysisInput(
            focusKeyword: $read('focus_keyword'),
            title: $read('title'),
            description: $read('description'),
            slug: $this->slug($entry),
            body: $this->body($entry),
            locale: $locale,
            pageType: $pageType,
        );
    }

    /**
     * Handles to try for a logical field, most specific first. Without a profile
     * (or a field it leaves unmapped) the shipped fieldset's handles are used.
     *
     * @return list<string>
     */
    private function candidates(string $key, string $locale): array
    {
        $mapped = $this->map?->candidates($key, $locale) ?? [];

        if ($mapped !== []) {
            return $mapped;
        }

        return match ($key) {
            'title' => ['seo_title', 'title'],
            'description' => ['seo_description', 'description'],
            'focus_keyword' => ['seo_focus_keyword'],
            default => [],
        };
    }

    /**
     * The profile's meta-field handles (with their locale twins) that must not be
     * read as body text. Not the body (`content`) and not the plain `title`,
     * which are page content.
     *
     * @return list<string>
     */
    private function metaHandles(): array
    {
        if ($this->map === null) {
            return [];
        }

        $handles = [];

        foreach (['title', 'description', 'image', 'canonical', 'robots', 'nofollow', 'focus_keyword', 'schema_type', 'schema_json'] as $key) {
            foreach ($this->map->handles($key) as $handle) {
                $handles[] = $handle;
            }
        }

        if (($legacy = $this->map->legacyMetaHandle()) !== null) {
            $handles[] = $legacy;
        }

        $all = [];

        foreach (array_diff($handles, ['title']) as $handle) {
            $all[] = $handle;

            foreach ($this->map->suffixes() as $suffix) {
                if ($suffix !== '') {
                    $all[] = $handle . $suffix;
                }
            }
        }

        return array_values(array_unique($all));
    }

    private function string(object $entry, string $handle): string
    {
        try {
            $value = $entry->value($handle);

            return is_string($value) ? $value : '';
        } catch (Throwable) {
            return '';
        }
    }

    private function firstFilled(string ...$values): string
    {
        foreach ($values as $value) {
            if (trim($value) !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * @param array<string,mixed> $values
     */
    private function arrayString(array $values, string $key): string
    {
        return is_string($values[$key] ?? null) ? $values[$key] : '';
    }

    private function slug(object $entry): string
    {
        try {
            return method_exists($entry, 'slug') ? (string) $entry->slug() : '';
        } catch (Throwable) {
            return '';
        }
    }

    private function locale(object $entry): string
    {
        return self::localeOf($entry);
    }

    /**
     * The language an entry is written in. Statamic's entry locale is a site
     * handle, which on a single-site install is `default` -- not a language --
     * so the site's own language is used (Site::lang() exists in Statamic 4-6):
     * `ar` there, so Arabic text is analysed as Arabic and the profile's `_ar`
     * twins are read. A handle with no site behind it is used as it is.
     */
    public static function localeOf(object $entry): string
    {
        try {
            $handle = method_exists($entry, 'locale') ? (string) $entry->locale() : 'en';
        } catch (Throwable) {
            return 'en';
        }

        try {
            $lang = \Statamic\Facades\Site::get($handle)?->lang();

            if (is_string($lang) && $lang !== '') {
                return strtolower($lang);
            }
        } catch (Throwable) {
            // Fall back to the handle.
        }

        return $handle;
    }

    private function body(object $entry): string
    {
        try {
            $data = method_exists($entry, 'data') ? $entry->data()->all() : [];

            return EntryTextExtractor::extract(is_array($data) ? $data : [], $this->metaHandles());
        } catch (Throwable) {
            return '';
        }
    }
}