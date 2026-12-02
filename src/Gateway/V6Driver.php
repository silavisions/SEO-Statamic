<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Gateway;

use SilaSeo\Statamic\Fields\AssetUrl;
use SilaSeo\Statamic\Fields\FieldResolver;
use SilaSeo\Statamic\Locale\LocaleStrategy;
use Throwable;

/**
 * Statamic v6 implementation of {@see StatamicGateway}. Every call is defensive:
 * any unexpected entry shape degrades to null/empty rather than breaking a page.
 *
 * In practice the read surface used here (value(), augmentedValue(), site(),
 * absoluteUrl()) is also compatible with Statamic v5; dedicated V5/V4 drivers
 * are added in later phases where the APIs genuinely diverge.
 */
final class V6Driver implements StatamicGateway
{
    public function __construct(
        private readonly ?FieldResolver $resolver = null,
        private readonly ?LocaleStrategy $locale = null,
    ) {
    }

    public function extract(object $entry, string $schemaType): array
    {
        // Every field read goes through the resolver, so a project whose meta
        // description lives in `description` and whose Arabic copy lives in
        // `description_ar` is served without renaming any content. The legacy
        // hardcoded reads remain only as the no-resolver fallback.
        $resolver = $this->resolver;
        $locale = $this->locale?->current() ?? $this->locale($entry);

        return [
            'fields' => [
                'seo_title' => ($resolver !== null ? $resolver->string($entry, 'title', $locale) : $this->raw($entry, 'seo_title')),
                'seo_description' => ($resolver !== null ? $resolver->string($entry, 'description', $locale) : $this->raw($entry, 'seo_description')),
                'seo_canonical' => ($resolver !== null ? $resolver->string($entry, 'canonical', $locale) : $this->raw($entry, 'seo_canonical')),
                'seo_image' => ($resolver !== null ? $resolver->assetUrl($entry, 'image', $locale) : $this->assetUrl($entry, 'seo_image')),
                // An unmapped robots key is false, never a stray read: a project
                // without a noindex toggle must not have pages silently deindexed.
                'noindex' => $resolver !== null
                    ? $resolver->bool($entry, 'robots', $locale)
                    : (bool) $this->raw($entry, 'seo_noindex'),
                'nofollow' => $resolver !== null
                    ? $resolver->bool($entry, 'nofollow', $locale)
                    : (bool) $this->raw($entry, 'seo_nofollow'),
                'schema_json' => ($resolver !== null ? $resolver->string($entry, 'schema_json', $locale) : $this->raw($entry, 'seo_schema_json')),
                'legacy_meta' => $resolver?->legacyMeta($entry, $locale),
            ],
            'context' => [
                'fallback_title' => ($resolver !== null ? $resolver->string($entry, 'title', $locale) : $this->raw($entry, 'title')),
                // The clean content title for the schema headline/name. Read raw
                // (not through the resolver, whose `title` key prefers seo_title)
                // so a "%title% | Brand" SEO title never lands in structured data.
                // In the locale's twin (title_ar) when the profile has one.
                'content_title' => $this->crumbName($entry, $resolver?->map()->suffixFor((string) $locale) ?? ''),
                // Blog structural fields are read directly, not through the SEO
                // resolver: they describe the post (hero image, dates, author,
                // section) rather than an editor's SEO override. Any absent field
                // degrades to null, so a non-blog entry simply carries none of them.
                'fallback_image' => $this->assetUrl($entry, 'hero_image_path'),
                'url' => $this->url($entry),
                'locale' => $locale,
                // schema.org inLanguage wants a language code; on multisite the
                // strategy's locale is the site HANDLE ("default", "english").
                'in_language' => $this->language($locale),
                'schema_type' => $this->firstFilled(
                    ($resolver !== null ? $resolver->string($entry, 'schema_type', $locale) : $this->raw($entry, 'seo_schema_type')),
                    $schemaType,
                ),
                'date_published' => $this->isoDate($this->raw($entry, 'published_on')),
                'date_modified' => $this->lastModified($entry),
                'author' => $this->raw($entry, 'author'),
                'author_url' => $this->raw($entry, 'author_url'),
                'article_section' => $this->raw($entry, 'category'),
                'publisher_id' => $this->organizationId(),
                'breadcrumbs' => $this->breadcrumbs($entry, $resolver?->map()->suffixFor((string) $locale) ?? ''),
            ],
            // Delegated: which pages count as existing translations is a property
            // of the project's content model, not of the Statamic version.
            'alternates' => $this->locale !== null && $resolver !== null
                ? $this->locale->alternatesFor($entry, $resolver->map())
                : $this->alternates($entry),
        ];
    }

    /**
     * Home, then the page's parents in a structured collection (or the page the
     * collection is mounted on, e.g. /blog for posts), then the page itself.
     * Empty for the home page and for anything with fewer than two crumbs.
     *
     * @return list<array{name: string, url: string}>
     */
    private function breadcrumbs(object $entry, string $suffix): array
    {
        try {
            if (! (bool) config('silaseo.statamic.breadcrumbs', true)) {
                return [];
            }

            $url = $this->url($entry);
            $home = $this->siteRoot($entry);

            if ($url === null || $home === null || rtrim($url, '/') === rtrim($home, '/')) {
                return [];
            }

            $trail = [];
            $seen = [];

            for ($node = $this->parentOf($entry); $node !== null && count($trail) < 10; $node = $this->parentOf($node)) {
                $trail[] = $node;
            }

            if ($trail === [] && ($mount = $this->mountOf($entry)) !== null) {
                $trail[] = $mount;
            }

            $crumbs = [['name' => $this->siteName(), 'url' => $home]];

            foreach ([...array_reverse($trail), $entry] as $node) {
                $nodeUrl = $this->url($node);
                $name = $this->crumbName($node, $suffix);

                if ($nodeUrl === null || $name === null || isset($seen[$nodeUrl]) || rtrim($nodeUrl, '/') === rtrim($home, '/')) {
                    continue;
                }

                $seen[$nodeUrl] = true;
                $crumbs[] = ['name' => $name, 'url' => $nodeUrl];
            }

            return count($crumbs) >= 2 ? $crumbs : [];
        } catch (Throwable) {
            return [];
        }
    }

    private function parentOf(object $entry): ?object
    {
        try {
            $parent = method_exists($entry, 'parent') ? $entry->parent() : null;

            return is_object($parent) && method_exists($parent, 'uri') ? $parent : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function mountOf(object $entry): ?object
    {
        try {
            $mount = method_exists($entry, 'collection') ? $entry->collection()?->mount() : null;

            if (! is_object($mount)) {
                return null;
            }

            $localized = method_exists($entry, 'locale') && method_exists($mount, 'in') ? $mount->in($entry->locale()) : $mount;

            return is_object($localized) && $localized->id() !== $entry->id() ? $localized : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function crumbName(object $entry, string $suffix): ?string
    {
        foreach (array_unique(['title' . $suffix, 'title']) as $handle) {
            $value = $this->raw($entry, $handle);

            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    private function siteRoot(object $entry): ?string
    {
        try {
            $site = method_exists($entry, 'site') ? $entry->site() : null;
            $url = is_object($site) && method_exists($site, 'absoluteUrl') ? (string) $site->absoluteUrl() : (string) url('/');

            return $url !== '' ? rtrim($url, '/') . '/' : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function siteName(): string
    {
        try {
            $name = \SilaSeo\Statamic\Settings\SettingsGlobal::values()['org_name'] ?? null;
        } catch (Throwable) {
            $name = null;
        }

        return is_string($name) && trim($name) !== '' ? trim($name) : (string) config('silaseo.defaults.site_name', 'Home');
    }

    private function raw(object $entry, string $handle): mixed
    {
        try {
            return $entry->value($handle);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * First non-empty string; the "default" sentinel from the schema-type select
     * is treated as empty so the template-supplied default wins.
     */
    private function firstFilled(mixed ...$values): string
    {
        foreach ($values as $value) {
            if (is_string($value) && trim($value) !== '' && $value !== 'default') {
                return $value;
            }
        }

        return 'Article';
    }

    private function assetUrl(object $entry, string $handle): ?string
    {
        try {
            // Delegated so the multi-asset case is handled. The old inline guard
            // probed method_exists($value, 'first'), which is FALSE for
            // Statamic\Assets\OrderedQueryBuilder -- it reaches first() through
            // __call -- so every assets field with max_files !== 1 silently
            // resolved to null and the page emitted no og:image at all.
            return AssetUrl::from($entry->augmentedValue($handle)->value());
        } catch (Throwable) {
            return null;
        }
    }

    private function url(object $entry): ?string
    {
        try {
            if (method_exists($entry, 'absoluteUrl')) {
                return $entry->absoluteUrl();
            }

            if (method_exists($entry, 'url')) {
                return $entry->url();
            }
        } catch (Throwable) {
            // Fall through.
        }

        return null;
    }

    private function language(?string $locale): ?string
    {
        if ($locale === null || $locale === '') {
            return null;
        }

        try {
            $site = \Statamic\Facades\Site::get($locale);
            if ($site !== null) {
                $lang = method_exists($site, 'lang') ? $site->lang() : null;

                return is_string($lang) && $lang !== '' ? $lang : str_replace('_', '-', (string) $site->locale());
            }
        } catch (Throwable) {
            // Not a site handle: it already is a locale (prefix / suffixed profiles).
        }

        return str_replace('_', '-', $locale);
    }

    private function locale(object $entry): ?string
    {
        try {
            if (method_exists($entry, 'locale')) {
                return $entry->locale();
            }

            if (method_exists($entry, 'site')) {
                return $entry->site()->lang();
            }
        } catch (Throwable) {
            // Fall through.
        }

        return null;
    }

    /**
     * Normalise a stored date (Carbon, DateTime, or a plain string) to ISO 8601 so
     * schema.org datePublished/dateModified are valid; unparseable input is null.
     */
    private function isoDate(mixed $value): ?string
    {
        try {
            if ($value instanceof \DateTimeInterface) {
                return \Illuminate\Support\Carbon::instance($value)->toIso8601String();
            }

            if (is_string($value) && trim($value) !== '') {
                return \Illuminate\Support\Carbon::parse($value)->toIso8601String();
            }
        } catch (Throwable) {
            // Unparseable date.
        }

        return null;
    }

    private function lastModified(object $entry): ?string
    {
        try {
            if (method_exists($entry, 'lastModified')) {
                return $entry->lastModified()?->toIso8601String();
            }
        } catch (Throwable) {
            // Fall through.
        }

        return null;
    }

    /**
     * The @id of the site-wide Organization node emitted by MetaService, so a
     * post's publisher references it instead of duplicating the entity.
     */
    private function organizationId(): ?string
    {
        try {
            // Same base MetaService uses for the Organization node's @id, so the
            // reference resolves (url('/') could be another host or scheme).
            $base = rtrim(\SilaSeo\Statamic\Settings\SettingsReader::organizationUrl() ?? (string) url('/'), '/');

            return $base !== '' ? $base . '/#organization' : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return list<array{hreflang:string,url:string}>
     */
    private function alternates(object $entry): array
    {
        try {
            if (! method_exists($entry, 'sites') || ! method_exists($entry, 'in')) {
                return [];
            }

            $alternates = [];

            foreach ($entry->sites() as $siteHandle) {
                $localized = $entry->in($siteHandle);

                if ($localized === null || ($this->isPublished($localized) === false)) {
                    continue;
                }

                $url = $this->url($localized);
                $hreflang = $this->locale($localized) ?? $siteHandle;

                if (is_string($url) && $url !== '') {
                    $alternates[] = ['hreflang' => $hreflang, 'url' => $url];
                }
            }

            return $alternates;
        } catch (Throwable) {
            return [];
        }
    }

    private function isPublished(object $entry): bool
    {
        try {
            return method_exists($entry, 'published') ? (bool) $entry->published() : true;
        } catch (Throwable) {
            return true;
        }
    }
}