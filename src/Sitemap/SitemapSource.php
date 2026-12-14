<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Sitemap;

use SilaSeo\Core\Redirects\RedirectResolver;
use SilaSeo\Core\Sitemap\SitemapUrl;
use SilaSeo\Statamic\Fields\FieldMap;
use SilaSeo\Statamic\Fields\FieldResolver;
use SilaSeo\Statamic\Http\Middleware\HandleRedirects;
use SilaSeo\Statamic\Indexing\IndexingPolicy;
use SilaSeo\Statamic\Locale\LocaleStrategy;
use SilaSeo\Statamic\Locale\PrefixLocaleStrategy;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Facades\Term;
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
 *  - `silaseo.sitemap.collections` limits entries to those collections (empty =
 *    every collection with a route), `taxonomies` adds those taxonomies' term
 *    pages, and `exclude_paths` drops URLs whose path matches a regex.
 */
final class SitemapSource
{
    private ?RedirectResolver $redirects = null;

    /**
     * The sitemap's URLs, or only one site's when $site is given, or -- on a
     * prefix-locale site -- only one language's when $locale is given (its
     * hreflang alternates still point at the other sites / languages).
     *
     * @return list<SitemapUrl>
     */
    public function urls(?string $site = null, ?string $locale = null): array
    {
        /** @var array<string,array<string,string>> $groups origin id => (hreflang => url) */
        $groups = [];
        /** @var list<array{site:?string,locale:?string,url:string,group:string,lastmod:?string,images:list<string>}> $items */
        $items = [];

        /** @var list<string> $allowedSites empty = every site */
        $allowedSites = array_values(array_filter((array) config('silaseo.sitemap.sites', [])));

        foreach ([...$this->allEntries(), ...$this->allTerms()] as $entry) {
            if (! $this->isIndexable($entry)) {
                continue;
            }

            $handle = $this->siteHandle($entry);

            if ($allowedSites !== [] && ! in_array($handle, $allowedSites, true)) {
                continue;
            }

            $url = $this->absoluteUrl($entry);

            if ($url === null) {
                continue;
            }

            $group = $this->groupId($entry);

            if (($prefixed = $this->prefixedUrls($entry, $url)) !== null) {
                // One entry, one URL per language prefix (/about, /en/about).
                $groups[$group . '#prefix'] = $prefixed['alternates'];

                foreach ($prefixed['urls'] as $localeUrl) {
                    $items[] = [
                        'site' => $handle,
                        'locale' => $this->urlLocale($localeUrl),
                        'url' => $localeUrl,
                        'group' => $group . '#prefix',
                        'lastmod' => $this->lastmod($entry),
                        'images' => $this->images($entry),
                    ];
                }

                continue;
            }

            $groups[$group][$this->hreflang($entry) ?? $group] = $url;

            $items[] = [
                'site' => $handle,
                'locale' => null,
                'url' => $url,
                'group' => $group,
                'lastmod' => $this->lastmod($entry),
                'images' => $this->images($entry),
            ];
        }

        $urls = [];

        $emitAlternates = (bool) config('silaseo.hreflang.enabled', true);

        foreach ($items as $item) {
            if ($site !== null && $item['site'] !== $site) {
                continue;
            }

            if ($locale !== null && $item['locale'] !== $locale) {
                continue;
            }

            // A page with no other language has nothing to cross-link.
            $alternates = $groups[$item['group']] ?? [];

            $urls[] = new SitemapUrl(
                $item['url'],
                $item['lastmod'],
                $emitAlternates && count($alternates) > 1 ? $alternates : [],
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
            $query = Entry::query()->where('published', true);
            $collections = array_values(array_filter((array) config('silaseo.sitemap.collections', []), 'is_string'));

            if ($collections !== []) {
                $query->whereIn('collection', $collections);
            }

            return array_values($query->get()->all());
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Term pages of the taxonomies listed in `silaseo.sitemap.taxonomies`, one
     * per site the taxonomy is in. Opt-in: a taxonomy without a term template
     * has no pages to list.
     *
     * @return list<object>
     */
    private function allTerms(): array
    {
        $handles = array_values(array_filter((array) config('silaseo.sitemap.taxonomies', []), 'is_string'));

        if ($handles === []) {
            return [];
        }

        $localized = [];

        try {
            $seen = [];

            foreach (Term::query()->whereIn('taxonomy', $handles)->get() as $term) {
                $base = method_exists($term, 'term') ? $term->term() : $term;

                if (isset($seen[$base->id()])) {
                    continue;
                }
                $seen[$base->id()] = true;

                foreach ($base->taxonomy()->sites() as $site) {
                    $localized[] = $base->in($site);
                }
            }
        } catch (Throwable) {
            return $localized;
        }

        return array_values(array_filter($localized, 'is_object'));
    }

    /**
     * On a single site whose languages are URL prefixes (`prefix` strategy:
     * /about in Arabic, /en/about in English), the entry's URL in every language
     * it has content for, cross-linked as hreflang alternates -- the same set the
     * page's own head emits. Each language URL still passes the indexing policy
     * (forced paths, noindex locales) and the sitemap's exclude_paths.
     *
     * Null for every other strategy: multisite localizations are separate
     * entries and are grouped by origin instead.
     *
     * @return array{urls: list<string>, alternates: array<string,string>}|null
     */
    private function prefixedUrls(object $entry, string $url): ?array
    {
        try {
            $strategy = app(LocaleStrategy::class);

            if (! $strategy instanceof PrefixLocaleStrategy || count($strategy->locales()) < 2) {
                return null;
            }

            $forUrl = $strategy->forUrl($url);
            $alternates = [];

            foreach ($forUrl->alternatesFor($entry, app(FieldMap::class)) as $alternate) {
                $alternates[(string) $alternate['hreflang']] = (string) $alternate['url'];
            }
        } catch (Throwable) {
            return null;
        }

        // Only one language has content: the page is listed once, as it is.
        $languageUrls = array_values(array_unique(array_values(array_filter(
            $alternates,
            static fn (string $hreflang): bool => $hreflang !== 'x-default',
            ARRAY_FILTER_USE_KEY,
        ))));

        if ($languageUrls === []) {
            return ['urls' => [$url], 'alternates' => []];
        }

        $policy = IndexingPolicy::fromConfig();
        $excluded = new IndexingPolicy(array_values(array_filter((array) config('silaseo.sitemap.exclude_paths', []), 'is_string')));

        $urls = array_values(array_filter($languageUrls, static function (string $localeUrl) use ($strategy, $policy, $excluded): bool {
            $locale = $strategy->forUrl($localeUrl)->current();

            return ! $policy->pathIsForced($localeUrl)
                && ! $policy->localeIsExcluded($locale)
                && ! $excluded->pathIsForced($localeUrl);
        }));

        return ['urls' => $urls, 'alternates' => $alternates];
    }

    /**
     * The language a URL is in on a prefix-locale site (from its prefix), or null.
     */
    private function urlLocale(string $url): ?string
    {
        try {
            $strategy = app(LocaleStrategy::class);

            return $strategy instanceof PrefixLocaleStrategy ? $strategy->forUrl($url)->current() : null;
        } catch (Throwable) {
            return null;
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

    /**
     * Only URLs a crawler should index: published and inside its publish window,
     * not noindexed (through the site's field profile, not a hardcoded handle), not
     * a Statamic redirect entry, not taken over by a CP redirect, and not pointing
     * its canonical at another URL.
     */
    private function isIndexable(object $entry): bool
    {
        try {
            if (method_exists($entry, 'status') && $entry->status() !== 'published') {
                return false;
            }
            if (method_exists($entry, 'isRedirect') && $entry->isRedirect()) {
                return false;
            }
            if (! IndexingPolicy::fromConfig()->allowsEntry($entry)) {
                return false;
            }

            $resolver = app(FieldResolver::class);
            if ($resolver->bool($entry, 'robots')) {
                return false;
            }

            $url = $this->absoluteUrl($entry);
            if ($url !== null && $this->redirects()->redirects((string) parse_url($url, PHP_URL_PATH))) {
                return false;
            }

            $excluded = array_values(array_filter((array) config('silaseo.sitemap.exclude_paths', []), 'is_string'));
            if ($url !== null && $excluded !== [] && (new IndexingPolicy($excluded))->pathIsForced($url)) {
                return false;
            }

            $canonical = $resolver->string($entry, 'canonical');
            if ($canonical !== null && $url !== null && self::comparable($canonical, $url) !== self::comparable($url, $url)) {
                return false;
            }
        } catch (Throwable) {
            // An entry that cannot be read is still a page; keep it.
        }

        return true;
    }

    private function redirects(): RedirectResolver
    {
        return $this->redirects ??= HandleRedirects::resolver();
    }

    /**
     * Same page despite http/https, www., host case, a trailing slash or
     * percent-encoding; a relative canonical is read against the page's host.
     */
    private static function comparable(string $url, string $page): string
    {
        $host = parse_url($url, PHP_URL_HOST) ?? parse_url($page, PHP_URL_HOST);

        return preg_replace('/^www\./', '', strtolower((string) $host))
            . '/' . trim(mb_strtolower(rawurldecode((string) parse_url($url, PHP_URL_PATH))), '/');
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

    /**
     * The hreflang code for an entry's localization: the site's language
     * ("ar", "en"), not its handle ("default", "english").
     */
    private function hreflang(object $entry): ?string
    {
        try {
            $handle = method_exists($entry, 'locale') ? $entry->locale() : null;
            $site = is_string($handle) ? Site::get($handle) : null;

            if ($site !== null) {
                $lang = method_exists($site, 'lang') ? $site->lang() : null;

                return is_string($lang) && $lang !== '' ? strtolower($lang) : strtolower(str_replace('_', '-', (string) $site->locale()));
            }

            return is_string($handle) ? $handle : null;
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
            // Through the profile, so a site whose image field is not `seo_image`
            // still lists it.
            $url = app(FieldResolver::class)->assetUrl($entry, 'image');

            return $url !== null && preg_match('#^https?://#i', $url) ? [$url] : [];
        } catch (Throwable) {
            return [];
        }
    }
}
