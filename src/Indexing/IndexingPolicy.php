<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Indexing;

use Throwable;

/**
 * Site-wide rules that keep pages out of search engines whatever their own
 * toggles say: the safety net under the per-entry "noindex" switch.
 *
 *  - `silaseo.indexing.noindex_paths`: regexes matched against the decoded path
 *    without its leading slash (e.g. '#^thank-?you#i'). A match is rendered
 *    "noindex, nofollow" and kept out of the sitemap and IndexNow, even when an
 *    editor turns the entry's toggle off or the page is a plain Laravel route.
 *  - `silaseo.indexing.noindex_locales`: locales that are never indexed (site
 *    handles on multisite, locale keys on prefix/session sites), for a site that
 *    publishes a language it does not want in Google yet. Links on those pages
 *    are still followed.
 */
final class IndexingPolicy
{
    /**
     * @param list<string> $paths
     * @param list<string> $locales
     */
    public function __construct(
        private readonly array $paths = [],
        private readonly array $locales = [],
    ) {
    }

    public static function fromConfig(): self
    {
        $config = (array) config('silaseo.indexing', []);

        return new self(
            array_values(array_filter((array) ($config['noindex_paths'] ?? []), 'is_string')),
            array_values(array_map('strtolower', array_filter((array) ($config['noindex_locales'] ?? []), 'is_string'))),
        );
    }

    public function pathIsForced(string $path): bool
    {
        $path = ltrim(rawurldecode((string) parse_url($path, PHP_URL_PATH)), '/');

        foreach ($this->paths as $pattern) {
            // An invalid pattern is skipped rather than taking the page down.
            if (@preg_match($pattern, $path) === 1) {
                return true;
            }
        }

        return false;
    }

    public function localeIsExcluded(?string $locale): bool
    {
        return $locale !== null && $locale !== '' && in_array(strtolower($locale), $this->locales, true);
    }

    /**
     * The robots directives the policy imposes on a request, or null.
     *
     * @return list<string>|null
     */
    public function robotsFor(string $path, ?string $locale): ?array
    {
        if ($this->pathIsForced($path)) {
            return ['noindex', 'nofollow'];
        }

        return $this->localeIsExcluded($locale) ? ['noindex', 'follow'] : null;
    }

    /**
     * Whether an entry may be listed in the sitemap or announced to IndexNow.
     */
    public function allowsEntry(object $entry): bool
    {
        try {
            $uri = method_exists($entry, 'uri') ? (string) $entry->uri() : '';
            $locale = method_exists($entry, 'locale') ? $entry->locale() : null;
        } catch (Throwable) {
            return true;
        }

        return ! $this->pathIsForced($uri) && ! $this->localeIsExcluded(is_string($locale) ? $locale : null);
    }
}
