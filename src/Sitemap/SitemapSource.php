<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Sitemap;

use SilaSeo\Core\Sitemap\SitemapUrl;
use Statamic\Facades\Entry;
use Throwable;

/**
 * Builds the sitemap from published Statamic entries across ALL sites. Entry
 * queries are current-site scoped, so we walk each site to collect every
 * localization, then group localizations by their origin id to emit cross-linked
 * hreflang alternates. Skips seo_noindex / URL-less entries. Defensive.
 *
 * Two project-level options shape the output, both fleet-safe by default:
 *  - `silaseo.sitemap.sites` restricts the index to the given site handles
 *    (empty = every site), so a single-language index lists only its own locale.
 *  - `silaseo.hreflang.enabled` gates the cross-locale <xhtml:link> alternates;
 *    a site that emits no page hreflang keeps them out of the sitemap too.
 */
final class SitemapSource
{
    /**
     * @return list<SitemapUrl>
     */
    public function urls(): array
    {
        /** @var array<string,array<string,string>> $groups origin id => (hreflang => url) */
        $groups = [];
        /** @var list<array{url:string,group:string,lastmod:?string,images:list<string>}> $items */
        $items = [];

        /** @var list<string> $allowedSites empty = every site */
        $allowedSites = array_values(array_filter((array) config('silaseo.sitemap.sites', [])));

        foreach ($this->allEntries() as $entry) {
            if (! $this->isIndexable($entry)) {
                continue;
            }

            if ($allowedSites !== [] && ! in_array($this->siteHandle($entry), $allowedSites, true)) {
                continue;
            }

            $url = $this->absoluteUrl($entry);

            if ($url === null) {
                continue;
            }

            $group = $this->groupId($entry);
            $groups[$group][$this->locale($entry) ?? $group] = $url;

            $items[] = [
                'url' => $url,
                'group' => $group,
                'lastmod' => $this->lastmod($entry),
                'images' => $this->images($entry),
            ];
        }

        $urls = [];

        $emitAlternates = (bool) config('silaseo.hreflang.enabled', true);

        foreach ($items as $item) {
            $urls[] = new SitemapUrl(
                $item['url'],
                $item['lastmod'],
                $emitAlternates ? ($groups[$item['group']] ?? []) : [],
                $item['images'],
            );
        }

        return $urls;
    }

    /**
     * Published entries (current/default site). Cross-site localization coverage
     * depends on the project's multisite setup; page-level hreflang remains the
     * authoritative signal.
     *
     * @return list<object>
     */
    private function allEntries(): array
    {
        try {
            return array_values(Entry::query()->where('published', true)->get()->all());
        } catch (Throwable) {
            return [];
        }
    }

    private function groupId(object $entry): string
    {
        try {
            if (method_exists($entry, 'origin')) {
                $origin = $entry->origin();

                if (is_object($origin) && method_exists($origin, 'id')) {
                    return (string) $origin->id();
                }
            }
        } catch (Throwable) {
            // Fall through to own id.
        }

        try {
            if (method_exists($entry, 'id')) {
                return (string) $entry->id();
            }
        } catch (Throwable) {
            // Fall through.
        }

        return spl_object_hash($entry);
    }

    private function siteHandle(object $entry): ?string
    {
        try {
            if (method_exists($entry, 'site')) {
                $site = $entry->site();

                if (is_object($site) && method_exists($site, 'handle')) {
                    return (string) $site->handle();
                }
            }
        } catch (Throwable) {
            // Fall through to locale.
        }

        try {
            return method_exists($entry, 'locale') ? $entry->locale() : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function isIndexable(object $entry): bool
    {
        try {
            return ! (method_exists($entry, 'value') && (bool) $entry->value('seo_noindex'));
        } catch (Throwable) {
            return true;
        }
    }

    private function absoluteUrl(object $entry): ?string
    {
        try {
            // A page whose slug is "home" is conventionally served at its site
            // root, so list the canonical root URL rather than the "/…/home"
            // alias (which typically redirects).
            if ($this->isHomeEntry($entry)) {
                $root = $this->siteRoot($entry);

                if ($root !== null) {
                    return $root;
                }
            }

            if (method_exists($entry, 'absoluteUrl')) {
                $url = $entry->absoluteUrl();

                return is_string($url) && $url !== '' ? $url : null;
            }
        } catch (Throwable) {
            // Fall through.
        }

        return null;
    }

    private function isHomeEntry(object $entry): bool
    {
        try {
            return method_exists($entry, 'slug') && $entry->slug() === 'home';
        } catch (Throwable) {
            return false;
        }
    }

    private function siteRoot(object $entry): ?string
    {
        try {
            if (method_exists($entry, 'site')) {
                $site = $entry->site();

                if (is_object($site) && method_exists($site, 'absoluteUrl')) {
                    $url = rtrim((string) $site->absoluteUrl(), '/');

                    return $url !== '' ? $url : null;
                }
            }
        } catch (Throwable) {
            // Fall through.
        }

        return null;
    }

    private function lastmod(object $entry): ?string
    {
        try {
            if (method_exists($entry, 'lastModified')) {
                return $entry->lastModified()?->toAtomString();
            }
        } catch (Throwable) {
            // Fall through.
        }

        return null;
    }

    private function locale(object $entry): ?string
    {
        try {
            return method_exists($entry, 'locale') ? $entry->locale() : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return list<string>
     */
    private function images(object $entry): array
    {
        try {
            $value = $entry->augmentedValue('seo_image')->value();

            if (is_object($value) && method_exists($value, 'first')) {
                $value = $value->first();
            }

            if (is_object($value) && method_exists($value, 'absoluteUrl')) {
                return [$value->absoluteUrl()];
            }

            if (is_object($value) && method_exists($value, 'url')) {
                return [$value->url()];
            }
        } catch (Throwable) {
            // No image.
        }

        return [];
    }
}
