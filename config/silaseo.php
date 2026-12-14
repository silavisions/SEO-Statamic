<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Database layer (plain Laravel only)
    |--------------------------------------------------------------------------
    | The Eloquent integration -- settings, redirects and model SEO in seo_*
    | tables -- is for Laravel apps without Statamic. Statamic sites keep all
    | SEO in content (the seo_settings global and entry fields), so it is off by
    | default and `php artisan migrate` creates nothing.
    */
    'database' => [
        'enabled' => (bool) env('SILASEO_DATABASE', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Default meta values (the root of the cascade)
    |--------------------------------------------------------------------------
    | Used whenever a page, model, or route does not provide its own value.
    | The cascade order is: these defaults -> DB settings -> bridge defaults
    | (collection/global) -> route registry -> page source -> runtime overrides.
    */
    'defaults' => [
        'site_name' => env('APP_NAME', 'Site'),
        'title_pattern' => '%title% %sep% %sitename%',
        'og_type' => 'website',
        'twitter_card' => 'summary_large_image',
        'twitter_site' => null,
        'image' => null,
        'robots' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Automatic site-wide structured data
    |--------------------------------------------------------------------------
    | When enabled, an Organization (and optional WebSite) JSON-LD node is added
    | to every page's @graph, de-duplicated by @id with any page-level schema.
    */
    'auto_schema' => true,

    'organization' => [
        // A more specific schema.org type, e.g. 'EducationalOrganization'.
        'type' => 'Organization',
        'name' => env('APP_NAME', 'Site'),
        'url' => env('APP_URL', 'http://localhost'),
        'logo' => null,
        'same_as' => [],
        'telephone' => null,
        'email' => null,
    ],

    'website' => [
        'enabled' => true,
        // e.g. env('APP_URL') . '/search?q={search_term_string}'
        'search_url' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Locale handling
    |--------------------------------------------------------------------------
    | Locales rendered right-to-left. hreflang is emitted only when a page
    | actually supplies alternates (off by default for session-locale sites).
    */
    'rtl_locales' => ['ar', 'fa', 'he', 'ur'],

    'integrations' => [
        'indexnow_key' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Redirects
    |--------------------------------------------------------------------------
    | `on_uri_change`: when a published page's URL changes (slug renamed, moved
    | in the tree, or the page a collection is mounted on renamed), a 301 from
    | every old URL to its new one is added to SEO Settings > Redirects.
    | `protected`: extra paths a redirect rule may never take over.
    */
    'redirects' => [
        'on_uri_change' => true,
        'protected' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Headless
    |--------------------------------------------------------------------------
    | Adds `seo { title description canonical robots image alternates json_ld
    | head }` to every entry (and the site-wide nodes to the SEO Settings global)
    | in Statamic's GraphQL API. Inert while Statamic's GraphQL is off.
    */
    'graphql' => true,

    // A headless site (the pages are rendered by another app from GraphQL): the
    // doctor does not look for a Blade/Antlers head.
    'headless' => (bool) env('SILASEO_HEADLESS', false),

    /*
    |--------------------------------------------------------------------------
    | Slugs
    |--------------------------------------------------------------------------
    | `unicode`: slugs generated in the CP from Arabic text keep their Arabic
    | letters (دورة-محاسبة) instead of a Latin transliteration. Statamic 5+.
    */
    'slugs' => [
        'unicode' => (bool) env('SILASEO_UNICODE_SLUGS', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Indexing policy
    |--------------------------------------------------------------------------
    | The safety net under each entry's noindex toggle.
    |
    | `noindex_paths`: regexes matched against the path without its leading
    | slash. Matching pages are always "noindex, nofollow" and never listed in
    | the sitemap or sent to IndexNow, even if someone turns the entry's toggle
    | off. e.g. ['#^thank-?you#i', '#^checkout(/|$)#i']
    |
    | `noindex_locales`: locales kept out of search engines entirely (site
    | handles on multisite, locale keys otherwise), e.g. ['en'].
    |
    | `noindex_untranslated` (prefix-locale sites): a page opened under a
    | prefixed language it was never translated into -- the test that also
    | leaves it out of that language's hreflang and sitemap -- is "noindex,
    | follow", instead of ranking as a copy of the default language.
    */
    'indexing' => [
        'noindex_paths' => [],
        'noindex_locales' => [],
        'noindex_untranslated' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Sitemap
    |--------------------------------------------------------------------------
    | `sites` restricts the XML sitemap to the given site handles; an empty list
    | means every site. A single-language index (e.g. Arabic only) sets ['ar'],
    | so the other locales never appear even when their entries stay published
    | (they are kept out of the index by a per-request noindex, not per-entry).
    | Entries whose slug is "home" are listed at their site root, not the
    | "/…/home" alias that typically redirects.
    |
    | `enabled` registers the package's own /sitemap.xml route. It is off by
    | default so it never collides with another sitemap package (e.g. pecotamic);
    | turn it on for a project that serves its sitemap from this package.
    */
    'sitemap' => [
        'enabled' => false,
        'sites' => [],
        // true: /sitemap.xml becomes an index of one sitemap per site at
        // /sitemaps/{site}.xml (one per language on a multisite), or, on one
        // site whose languages are URL prefixes, one per language at
        // /sitemaps/{locale}.xml (/sitemaps/ar.xml, /sitemaps/en.xml). A locale
        // in indexing.noindex_locales gets no sitemap until it opens.
        'split' => false,
        // Opt-in: link a CSS stylesheet (served at /sitemaps/style) so the
        // sitemap reads as a table in a browser. Off, a browser shows its own
        // XML tree -- unless the sitemap carries hreflang <xhtml:link>s, which
        // make Chrome print the bare text instead. Crawlers ignore it.
        'stylesheet' => false,
        // Collections whose entries are listed; empty = every collection with a route.
        'collections' => [],
        // Taxonomies whose term pages are listed (only those with a term template).
        'taxonomies' => [],
        // Path regexes (no leading slash) left out although indexable, e.g. '#^checkout(/|$)#i'.
        'exclude_paths' => [],
        // Built XML is cached per host; any entry save/delete or page-tree move
        // invalidates it. 0 disables the cache.
        'cache_minutes' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | hreflang
    |--------------------------------------------------------------------------
    | Gates the cross-locale <xhtml:link rel="alternate"> entries in the sitemap.
    | Leave true to list the locale alternates a project already emits; set false
    | on a single-language site so the sitemap carries no self-referential
    | alternate. Page-level hreflang is driven by the alternates a page supplies,
    | independently of this flag.
    */
    'hreflang' => [
        'enabled' => true,
        // 'locale' emits the site locale (en-US); 'language' only the language (en).
        'codes' => 'locale',
        // Site handle whose URL is the x-default alternate, e.g. 'ar'. null = none.
        'x_default' => null,
        // Paths (regex on the path without its language prefix) that exist in one
        // language only: no alternates on the page or in the sitemap. `prefix`
        // strategy. e.g. ['#^blogs?(/|$)#']
        'exclude_paths' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Statamic: field profile
    |--------------------------------------------------------------------------
    | Which entry handles carry which SEO meaning, so a project can adopt this
    | package without renaming its existing content.
    |
    | `native` matches the fieldset this package ships. `suffixed` is for the
    | older shape: one site, several languages by URL prefix, each language's
    | value in a twin handle on the same entry (title / title_ar).
    |
    | Resolution order for a logical field, given a locale:
    |   1. every mapped handle with the locale's suffix   (seo_title_ar, title_ar)
    |   2. every mapped handle bare                       (seo_title,    title)
    |   3. the profile's `defaults` entry
    |   4. null
    | An empty value never ends the walk -- blank means "not translated".
    |
    | `locale_fallbacks` adds handles read for one language only, as written (no
    | suffix), after step 1: for twins that do not share one suffix scheme, e.g.
    |   'locale_fallbacks' => ['title' => ['ar' => ['title_ar'], 'en' => ['title']]]
    | `strict_locales` lists locales that never take step 2 (another language's
    | bare value): a blank twin leaves the page's own defaults, e.g. ['en'].
    |
    | A `null` handle means the project has no such field. It is NOT read from
    | somewhere else: an unmapped `robots` can never noindex a page by accident.
    */
    'statamic' => [

        'profile' => env('SILASEO_PROFILE', 'native'),

        /*
        | One "SEO" tab in the Control Panel on every collection that has pages,
        | gathering the profile's fields and the SEO Analysis panel. Changes the
        | blueprint in memory only, on Control Panel requests. On by default;
        | false is an emergency off switch.
        */
        'cp_tab' => env('SILASEO_CP_TAB', true),

        'profiles' => [

            'native' => [
                'locale_strategy' => 'multisite',
                'fields' => [
                    'title' => 'seo_title',
                    'description' => 'seo_description',
                    'image' => 'seo_image',
                    'canonical' => 'seo_canonical',
                    'robots' => 'seo_noindex',
                    'nofollow' => 'seo_nofollow',
                    'focus_keyword' => 'seo_focus_keyword',
                    'content' => null,
                    'schema_type' => 'seo_schema_type',
                    'schema_json' => 'seo_schema_json',
                ],
                'fallbacks' => [
                    'title' => ['title'],
                ],
                'legacy_meta' => null,
            ],

            'suffixed' => [
                'locale_strategy' => 'prefix',
                'suffixes' => ['ar' => '_ar', 'en' => ''],
                'suffixable' => ['title', 'description', 'content', 'schema_json'],
                'fields' => [
                    'title' => 'seo_title',
                    'description' => 'description',
                    'image' => null,
                    'canonical' => 'canonical_link',
                    'robots' => null,
                    'nofollow' => null,
                    'focus_keyword' => null,
                    'content' => null,
                    'schema_type' => null,
                    'schema_json' => null,
                ],
                'fallbacks' => [
                    'title' => ['title'],
                ],
                // Hand-written markup from before structured fields existed. Read
                // only to fill a gap a mapped field left empty -- never above one.
                'legacy_meta' => 'meta_tags',
            ],
        ],

        /*
        |----------------------------------------------------------------------
        | Statamic: locales of a single-site project
        |----------------------------------------------------------------------
        | Used by the `prefix` and `session` locale strategies; the first key is
        | the default locale.
        |
        | `session`: the language is switched per visitor on the same URL (the
        | site's middleware sets app()->setLocale() from the session). Values are
        | read from the locale's twin handles (seo_title_ar); no hreflang is
        | emitted, since every language shares one address. Only the keys matter:
        |   'ar' => [], 'en' => []
        |
        | `prefix`: the language is a URL prefix. The locale is read from the
        | request path, never from Statamic's site config -- some projects mutate
        | that per request from the session, which config:cache then freezes.
        |
        | An alternate is emitted only for a locale the entry has a title for, so
        | a page that was never translated is not advertised as if it were.
        |
        |   'ar' => ['prefix' => '',   'hreflang' => 'ar', 'x_default' => true],
        |   'en' => ['prefix' => 'en', 'hreflang' => 'en'],
        */
        'locales' => [],

        /*
        |----------------------------------------------------------------------
        | Statamic: asset container of the SEO image fields
        |----------------------------------------------------------------------
        | The container the share image, default share image and logo pick from.
        | Needed only on a site with more than one container: without it Statamic
        | cannot tell which one, and every page with such a field fails to render.
        */
        'asset_container' => env('SILASEO_ASSET_CONTAINER'),

        /*
        |----------------------------------------------------------------------
        | Statamic: automatic head
        |----------------------------------------------------------------------
        | Right before @seoHead / {{ seo }} renders, the package applies the SEO
        | Settings global and the entry being viewed (Statamic's current page, or
        | the entry at the requested URI for a Laravel route), unless the page
        | already did so itself. A layout then needs nothing but the head tag.
        */
        'auto' => [
            'settings' => true,
            'entry' => true,
        ],

        /*
        | Structured-data type per collection for the automatic entry node, when
        | the entry's own "Schema type" field is left on Default.
        |   'blogs' => 'BlogPosting', 'blog_categories' => 'Blog'
        */
        'schema_types' => [],

        // An automatic BreadcrumbList (home > parent pages or the collection's
        // mount page > the page) on every entry, unless the page writes its own.
        'breadcrumbs' => true,

        'links' => [
            'ttl' => 600,
            'max_targets' => 1000,
        ],
    ],
];