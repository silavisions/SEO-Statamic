<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Fields;

use SilaSeo\Statamic\Locale\LocaleStrategy;

/**
 * The single path by which the package reads an SEO field off an entry.
 *
 * Every consumer -- the meta mapper, the content analyser, the internal-link
 * corpus, the sitemap -- goes through here. Before, each hardcoded its own handle
 * list, so adopting a project whose fields are named differently meant finding and
 * editing four separate call sites, and missing one produced a field that silently
 * read as empty rather than failing.
 *
 * Resolution order for a logical key, given a locale:
 *
 *   1. every mapped handle with the locale's suffix   (seo_title_ar, title_ar)
 *   2. every mapped handle bare                       (seo_title,    title)
 *   3. the profile's configured default
 *   4. null
 *
 * All locale-specific handles are tried before any bare one. The other order
 * serves an English `seo_title` to an Arabic visitor whose entry has `title_ar`.
 *
 * An empty value never stops the walk. A blank `seo_title_ar` means "not
 * translated", not "the title is blank" -- treating it as an answer is what leaves
 * pages with an empty <title>.
 */
final class FieldResolver
{
    public function __construct(
        private readonly FieldMap $map,
        private readonly ValueReader $reader,
        private readonly LocaleStrategy $locale,
    ) {
    }

    public function map(): FieldMap
    {
        return $this->map;
    }

    public function localeStrategy(): LocaleStrategy
    {
        return $this->locale;
    }

    /**
     * The first non-empty raw value for a logical key.
     */
    public function raw(object $entry, string $key, ?string $locale = null): mixed
    {
        foreach ($this->map->candidates($key, $locale ?? $this->locale->current()) as $handle) {
            $value = $this->reader->read($entry, $handle);

            if (self::isFilled($value)) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Which concrete handle actually answered. Diagnostics only -- the doctor
     * command reports it so a misconfigured map is visible rather than silent.
     */
    public function handleUsed(object $entry, string $key, ?string $locale = null): ?string
    {
        foreach ($this->map->candidates($key, $locale ?? $this->locale->current()) as $handle) {
            if (self::isFilled($this->reader->read($entry, $handle))) {
                return $handle;
            }
        }

        return null;
    }

    public function string(object $entry, string $key, ?string $locale = null): ?string
    {
        $value = $this->raw($entry, $key, $locale);

        // A `code` field (the JSON-LD box) stores ['code' => '…', 'mode' => '…'].
        if (is_array($value) && array_key_exists('code', $value)) {
            $value = $value['code'];
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            if ($trimmed !== '') {
                return $trimmed;
            }
        } elseif (is_scalar($value) || $value instanceof \Stringable) {
            // Statamic augments some fields (e.g. `code`) to a stringable object
            // rather than a bare string; coerce so the value is not lost.
            $string = trim((string) $value);

            if ($string !== '') {
                return $string;
            }
        }

        $default = $this->map->defaultFor($key);

        return $default !== null && trim($default) !== '' ? trim($default) : null;
    }

    /**
     * A toggle. Absent and false are the same thing for every flag the package
     * reads, so an unmapped key is simply false rather than an error.
     */
    public function bool(object $entry, string $key, ?string $locale = null): bool
    {
        if (! $this->map->has($key)) {
            return false;
        }

        return (bool) $this->raw($entry, $key, $locale);
    }

    /**
     * An asset field resolved to a URL.
     */
    public function assetUrl(object $entry, string $key, ?string $locale = null): ?string
    {
        $value = $this->raw($entry, $key, $locale);

        if (is_string($value)) {
            $value = trim($value);

            // A full URL typed into a text field is used as is.
            if ($value === '' || preg_match('#^(https?:)?//#i', $value)) {
                return $value !== '' ? $value : null;
            }

            // Anything else is an asset path inside a container ("seo/share.jpg"):
            // the raw value was being emitted as og:image, a URL no crawler can
            // fetch. Resolve it through the field that holds it.
            $handle = $this->handleUsed($entry, $key, $locale);

            try {
                $url = $handle !== null && method_exists($entry, 'augmentedValue')
                    ? AssetUrl::from($entry->augmentedValue($handle)->value())
                    : null;
            } catch (\Throwable) {
                $url = null;
            }

            // The field may not augment to an asset (no such field on the
            // blueprint any more, or a text field): its value is then the same
            // bare path. Look it up in the asset containers instead.
            if ($url === null || ! preg_match('#^(https?:)?//|^/#i', $url)) {
                $url = self::assetInContainers($value) ?? (str_starts_with($value, '/') ? $value : null);
            }

            return $url;
        }

        return AssetUrl::from($value);
    }

    /**
     * The URL of "path/in/container.jpg" (or "container::path") in whichever
     * asset container holds it, or null.
     */
    private static function assetInContainers(string $path): ?string
    {
        if (! class_exists(\Statamic\Facades\AssetContainer::class)) {
            return null;
        }

        try {
            if (str_contains($path, '::')) {
                return AssetUrl::from(\Statamic\Facades\Asset::find($path));
            }

            foreach (\Statamic\Facades\AssetContainer::all() as $container) {
                $asset = $container->asset(ltrim($path, '/'));

                if ($asset !== null) {
                    return AssetUrl::from($asset);
                }
            }
        } catch (\Throwable) {
            // No usable container: no image rather than a broken one.
        }

        return null;
    }

    /**
     * The project's hand-written meta markup for a locale (`meta_tags_ar`, then
     * `meta_tags`), or null when the profile has no such field or it is empty.
     */
    public function legacyMeta(object $entry, ?string $locale = null): ?string
    {
        $handle = $this->map->legacyMetaHandle();

        if ($handle === null) {
            return null;
        }

        $suffix = $this->map->suffixFor($locale ?? $this->locale->current());

        foreach (array_unique([$handle . $suffix, $handle]) as $candidate) {
            $value = $this->reader->read($entry, $candidate);

            if (is_array($value)) {
                $value = $value['code'] ?? null; // a `code` field stored with its mode
            }

            if (is_string($value) || $value instanceof \Stringable) {
                $value = trim((string) $value);

                if ($value !== '') {
                    return $value;
                }
            }
        }

        return null;
    }

    /**
     * Whether a value counts as an answer.
     *
     * Whitespace, empty strings, empty arrays and false are all "not set". Only
     * these stop the fallback walk from continuing to the next candidate.
     */
    public static function isFilled(mixed $value): bool
    {
        if ($value === null || $value === false) {
            return false;
        }

        if (is_string($value)) {
            return trim($value) !== '';
        }

        if (is_array($value)) {
            return $value !== [];
        }

        if ($value instanceof \Countable) {
            return count($value) > 0;
        }

        return true;
    }
}
