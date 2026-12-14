# SilaSEO

**An in-house SEO toolkit for the Statamic fleet.** Meta & Open Graph/Twitter tags,
canonical URLs, hreflang, JSON-LD schema, XML sitemap, redirects, a 404 monitor,
live content analysis, internal-link suggestions, and IndexNow — with a Control Panel
that runs on **Statamic 4, 5 and 6**.

---

## Table of contents

- [Features](#features)
- [Compatibility](#compatibility)
- [Installation](#installation)
- [Quick start](#quick-start)
- [SEO fields](#seo-fields)
- [The SEO analysis panel](#the-seo-analysis-panel)
- [Control Panel tools](#control-panel-tools)
- [Sitemap, robots.txt & IndexNow](#sitemap-robotstxt--indexnow)
- [Configuration](#configuration)
- [Programmatic API](#programmatic-api)
- [Multilingual & hreflang](#multilingual--hreflang)
- [Using it in plain Laravel](#using-it-in-plain-laravel)
- [Statamic 4 / 5 / 6 support](#statamic-4--5--6-support)
- [Troubleshooting](#troubleshooting)
- [Development](#development)
- [License](#license)

---

## Features

- **Meta & social tags** — title, description, canonical, robots, Open Graph and Twitter cards, resolved through a predictable cascade.
- **Structured data (JSON-LD)** — automatic `Organization` + `WebSite` nodes, per-page `Article`/`BlogPosting` schema, or a raw `@graph` override per entry.
- **XML sitemap** — every published, indexable entry across all sites, with hreflang alternates and images.
- **Redirects** — managed in the Control Panel, with CSV import/export and a self-loop guard.
- **404 monitor** — a flat-file log of missed URLs, sorted by hit count, viewable and clearable in the CP.
- **Live SEO analysis** — an in-form panel showing a score, a pass/warn/fail checklist, and SERP + social previews that update as you type (Arabic content aware).
- **Internal-link suggestions** — surfaces relevant existing entries for the focus keyword.
- **IndexNow** — pings search engines automatically when an entry is saved or deleted.
- **robots.txt** — served dynamically and editable from the SEO settings.
- **Configurable field mapping** — adopt the package on a project whose fields are named differently, without renaming any content.

## Compatibility

| Requirement | Supported |
|---|---|
| **Statamic** | 4.x · 5.x · 6.x |
| **PHP** | 8.1+ |
| **Laravel** | 10 · 11 · 12 · 13 |

Every feature — including the in-form SEO analysis panel — works identically across
Statamic 4, 5 and 6. See [Statamic 4 / 5 / 6 support](#statamic-4--5--6-support) for how
the Control Panel assets are shipped per version.

---

## Installation

```bash
composer require silaseo/seo
php artisan silaseo:install
php artisan vendor:publish --provider="SilaSeo\Statamic\ServiceProvider" --force   # Control Panel assets
```

`silaseo:install` creates the **SEO Settings** global (`seo_settings`) on every site and
its blueprint. The blueprint only *imports* the package's settings fieldsets, so settings
added to the package appear with `composer update`. It is safe to re-run; it never
overwrites a customised blueprint unless you pass `--force` (the old one is kept as a
backup).

Optional publishes:

```bash
php artisan vendor:publish --tag=silaseo-config       # config/silaseo.php
php artisan vendor:publish --tag=silaseo-migrations   # plain-Laravel Eloquent layer only
```

> **Re-publishing:** after every package update, re-run the `--provider … --force` command
> so the newest Control Panel bundle is copied into `public/`.

Then check the site:

```bash
php artisan silaseo:doctor
```

The doctor is read-only. It reports a missing settings global, blueprints without SEO
fields, published fieldset copies, views that never render the head or build their own,
static `public/robots.txt` / `public/sitemap.xml` files shadowing the package routes, and
missing Organization details. It exits non-zero on errors, so it can gate a deploy.

---

## Quick start

### 1. Add the SEO fields to every public collection

Import the fieldset **from the package** with one line, in its own tab:

```yaml
# resources/blueprints/collections/blogs/blog.yaml
tabs:
  main:
    # ... your content sections ...
  seo:
    display: SEO
    sections:
      -
        fields:
          - import: 'silaseo::seo'   # every SEO field + the analysis panel
```

`silaseo::seo` is read from the installed package, so a field added to the package
reaches every site on `composer update`. Do **not** publish a copy into
`resources/fieldsets/` -- a copy freezes the fields at the version you published.

In the Control Panel blueprint builder: open the blueprint, add a tab **SEO**, choose
**Link Existing** → the fieldset **SEO** (from SilaSEO) → **import the whole fieldset**,
then **Save**. If your deployment overwrites `resources/` from git, commit the blueprint
file the Control Panel wrote.

### 2. Put the head tag in your layout

`@seoHead` / `{{ seo }}` in `<head>`, and for the Scripts tab of SEO Settings (tag managers,
pixels, chat widgets) `@seoBodyStart` / `{{ seo:body_start }}` right after `<body>` and
`@seoBodyEnd` / `{{ seo:body_end }}` before `</body>`.

That is the only thing a layout needs. Right before it renders, the package applies the
SEO Settings global and the entry being viewed (Statamic's current page, or the entry at
the requested URI for a Laravel route).

**Blade**

```blade
<head>
    <meta charset="utf-8">
    @seoHead            {{-- or <x-seo-head /> --}}
</head>
```

**Antlers**

```antlers
<head>
    <meta charset="utf-8" />
    {{ seo }}
</head>
```

A page can still set things explicitly, and explicit calls always win over the automatic
step: `silaseo_entry($entry, 'BlogPosting')`, `silaseo_settings()`,
`Seo::for([...])`, `Seo::title('...')`, `Seo::noindex()`.

Per-collection schema types (used when an entry's **Schema type** is left on Default):

```php
// config/silaseo.php
'statamic' => [
    'schema_types' => ['blogs' => 'BlogPosting', 'blog_categories' => 'Blog'],
],
```

To switch the automatic step off: `silaseo.statamic.auto.settings` / `.entry` => `false`.

### 3. Fill in SEO Settings

**Globals → SEO Settings**: organization (name, logo, social profiles), title pattern,
default share image, site verification, IndexNow key, redirects and robots.txt.

---

## SEO fields

The bundled `seo` fieldset provides these handles:

| Handle | Type | Purpose |
|---|---|---|
| `seo_focus_keyword` | text | The phrase the page should rank for — drives the analysis and link suggestions. |
| `seo_title` | text | Overrides the `<title>` in search results. Falls back to the entry title. |
| `seo_description` | textarea | The meta description (~155 chars). |
| `seo_image` | assets (1) | Open Graph / Twitter share image. |
| `seo_canonical` | text | Canonical URL (full URL or `/path`, validated). Blank self-references the page. |
| `seo_noindex` | toggle | Hide the page from search engines and the sitemap. Shown as a column in the entry list. |
| `seo_nofollow` | toggle | Ask search engines not to follow the page's links. Shown as a column in the entry list. |
| `seo_schema_type` | select | Structured-data type (Default / Article / Blog Posting / Blog). |
| `seo_schema_json` | code | Hand-written JSON-LD (object, array, `@graph` or a pasted `<script>` block; validated on save). A node of the same kind as the automatic one replaces it; any other (FAQPage, Event) is added beside it. |
| `seo_report` | seo_report | The live [analysis panel](#the-seo-analysis-panel) (stores nothing). |

Every field is localizable. If your project already stores these under different handles,
map them instead of renaming content — see [field profiles](#field-profiles).

A noindex page prints no canonical link. A page whose head already carries its own
Organization or WebSite JSON-LD (top-level, not a Course's nested `provider`) does not get
the automatic one as well.

### Indexing policy

A safety net under the per-entry toggle, for pages that must never be indexed whatever an
editor does:

```php
// config/silaseo.php
'indexing' => [
    'noindex_paths'   => ['#^thank-?you#i', '#^checkout(/|$)#i'], // "noindex, nofollow", no sitemap, no IndexNow
    'noindex_locales' => [],                                     // e.g. ['en']: "noindex, follow"
    'noindex_untranslated' => false,                             // prefix sites: see below
],
```

`noindex_untranslated` (prefix-locale sites): a page opened under a prefixed language it was
never translated into -- the same `translated_if` test that leaves it out of that language's
hreflang and sitemap -- is "noindex, follow" instead of ranking as a copy of the default
language. The unprefixed language is never affected.

Patterns match the decoded path without its leading slash, on entries and plain Laravel
routes alike. They are applied last, so neither the entry nor the page can switch them off.

### Image alt text and decorative images

Add the switch to each asset container blueprint (in place of its `alt` field):

```yaml
# resources/blueprints/assets/assets.yaml
fields:
  - import: 'silaseo::asset'   # "Decorative image" toggle + "Alt text"
```

Then print alt text through the helper, which returns an empty alt for a decorative image
and the fallback when the editor left alt blank:

```blade
<img src="{{ $image->url() }}" {!! silaseo_img_attrs($image, $title) !!}>   {{-- alt="…" or alt="" role="presentation" --}}
<img src="{{ $image->url() }}" alt="{{ silaseo_alt($image, $title) }}">
```

```antlers
<img src="{{ hero:url }}" {{ seo:img_attrs :image="hero" :fallback="title" }}>
```

---

## The SEO analysis panel

Adding `seo_report` to a blueprint renders a panel inside the publish form that shows,
live as you edit:

- A **score** (0–100) with a colour-coded rating.
- A **pass / warn / fail checklist** (title length, description, keyword usage, readability, …), with **Arabic content support** (readability, harakat/alef normalisation).
- A **Google SERP preview** and a **social share preview**.
- **Internal-link suggestions** for the focus keyword.

The analysis runs server-side; the panel only renders it. It works on Statamic 4, 5 and 6
(see [below](#statamic-4--5--6-support)).

> For Arabic analysis, optionally install [`khaled.alshamaa/ar-php`](https://packagist.org/packages/khaled.alshamaa/ar-php)
> for improved readability and slug transliteration.

---

## Control Panel tools

Under the **SEO** section in the Control Panel navigation:

### Redirects

A grid of `from → to → status` rules stored in the `seo_settings` global, each with a
**Match** (exact path, or the path and everything below it: `/old/a` → `/new/a`) and an
**Enabled** switch.

- **Import / export CSV** (`from,to,status[,match,enabled]`) from the Redirects page. An
  imported row without the last two columns keeps the stored rule's values.
- Source paths match however they were spelled (leading/trailing slash, case, encoded Arabic);
  the query string is kept; HEAD requests are redirected too.
- Loops and chains are resolved safely; the CP, `/api`, `/livewire`, `sitemap.xml` and
  `robots.txt` can never be redirected.

### Redirects added for you

When a published page's URL changes (slug renamed, moved in the page tree, or the page a
collection is mounted on renamed), a 301 from every old URL -- the page, its child pages and
the mounted entries -- is added to the grid. Rules that pointed at an old URL follow the page,
and a rule redirecting away from the new URL is removed. Off with
`silaseo.redirects.on_uri_change`.

### Importing a site's old redirects

```bash
php artisan silaseo:import-redirects --global=redirect --gone=redirect_to_410.url \
    --config=seo_legacy_slugs --csv=storage/redirects.csv --dry-run
```

`--global` reads a replicator/grid of `old_url`/`new_url` (or `from`/`to`) rows with optional
`redirect_type`, `match` and `enabled`; rules merge by `from`, so re-running is safe. Disabled
rows stay disabled unless `--enable-disabled`.

### 404 log

A flat-file log of requested URLs that returned 404, sorted by hit count. View it, then
clear it, from the CP. Bounded and safely serialised so it can't grow unbounded.

---

## Sitemap, robots.txt & IndexNow

### robots.txt

Served automatically at `/robots.txt` from the `seo_settings` global. No setup needed.

### IndexNow

Set an IndexNow key in the SEO settings (or `config('silaseo.integrations.indexnow_key')`).
The key-verification file is served automatically at `/{key}.txt`, and saving or deleting
a published, indexable entry pings IndexNow after the response is sent.

### Sitemap

Turn on the package's `/sitemap.xml` route (off by default so it never collides with
another sitemap package):

```php
// config/silaseo.php
'sitemap' => [
    'enabled' => true,
    'split' => true,          // /sitemap.xml = index of /sitemaps/{site}.xml (one per language)
    'stylesheet' => false,    // true: link a CSS table layout for people (/sitemaps/style)
    'sites' => [],            // limit to these site handles
    'collections' => [],      // limit to these collections (empty = all with a route)
    'taxonomies' => ['tags'], // add these taxonomies' term pages
    'exclude_paths' => ['#^checkout(/|$)#i'],
    'cache_minutes' => 60,
],
```

It lists only indexable URLs: published and inside their publish window, not noindexed, not
a redirect entry, not taken over by a CP redirect, and not pointing their canonical
elsewhere. Alternates use the site language as `hreflang`, images come from the share-image
field. The XML is cached per host and rebuilt after any entry save, page-tree move or SEO
Settings save. Remove a static `public/sitemap.xml` (the doctor warns about it).

On one site whose languages are URL prefixes, `split` gives one sitemap per language
(`/sitemaps/ar.xml`, `/sitemaps/en.xml`); a language in `indexing.noindex_locales` gets none
until it opens.

In a browser, Chrome shows a sitemap as an XML tree only while it holds no XHTML element: its
hreflang `<xhtml:link>`s make it print the bare text instead. For the tree, set
`hreflang.enabled` to false (the page heads keep their hreflang); for a styled table, set
`stylesheet` to true. It is CSS, not XSLT, which browsers are removing.

---

### Breadcrumbs

Every entry gets a `BreadcrumbList`: home, then its parents in a structured collection (or the
page its collection is mounted on), then the page. A page whose own JSON-LD has one keeps it.
Off with `silaseo.statamic.breadcrumbs`.

### Headless (GraphQL)

With Statamic's GraphQL API on, every entry has a `seo` field built exactly like a rendered
page's head:

```graphql
entry(uri: "/about", site: "ar") {
  seo { title description canonical robots image alternates { hreflang href } json_ld head }
}
globalSet(handle: "seo_settings", site: "ar") { ... on GlobalSet_SeoSettings { seo { json_ld } } }
```

Print `json_ld` verbatim inside `<script type="application/ld+json">`; `canonical` is null on
noindex pages. The global's `seo` holds only the site-wide nodes, for routes with no entry.

### Arabic slugs

`silaseo.slugs.unicode` (Statamic 5+) keeps Arabic letters in slugs generated in the CP
(`دورة-محاسبة`) instead of transliterating them.

## Configuration

Publish and edit `config/silaseo.php`. Highlights:

### Cascade defaults

```php
'defaults' => [
    'site_name'     => env('APP_NAME', 'Site'),
    'title_pattern' => '%title% %sep% %sitename%',
    'og_type'       => 'website',
    'twitter_card'  => 'summary_large_image',
    'twitter_site'  => null,
    'image'         => null,
    'robots'        => null,
],
```

Resolution order: config defaults → DB/global settings → collection/global bridge →
route registry → page source → runtime overrides.

### Automatic schema

```php
'auto_schema'  => true,
'organization' => ['name' => env('APP_NAME'), 'url' => env('APP_URL'), 'logo' => null, 'same_as' => [], ...],
'website'      => ['enabled' => true, 'search_url' => null],
```

An `Organization` (and optional `WebSite`) node is added to every page's `@graph`,
de-duplicated by `@id` against any page-level schema.

### RTL locales

```php
'rtl_locales' => ['ar', 'fa', 'he', 'ur'],
```

### Field profiles

Map which entry handles carry which SEO meaning, so a project can adopt the package
**without renaming existing content**. Nothing branches on a project name.

```php
'statamic' => [
    'profile' => env('SILASEO_PROFILE', 'native'),   // which profile below to use
    'profiles' => [
        'native' => [                                 // matches the shipped fieldset
            'locale_strategy' => 'multisite',
            'fields' => [
                'title'       => 'seo_title',
                'description' => 'seo_description',
                'image'       => 'seo_image',
                'canonical'   => 'seo_canonical',
                'robots'      => 'seo_noindex',
                'focus_keyword' => 'seo_focus_keyword',
                'schema_type' => 'seo_schema_type',
                'schema_json' => 'seo_schema_json',
            ],
            'fallbacks' => ['title' => ['title']],
        ],
        'suffixed' => [ /* legacy: one site, per-language twin handles (title / title_ar) */ ],
    ],
],
```

Resolution per logical field, per locale: every mapped handle with the locale suffix →
every mapped handle bare → the profile default → `null`. An **unmapped** field resolves to
`null`/`false`, so a project without a `robots` field can never deindex a page by accident.

### Locale strategies

Three strategies replace the single-multisite assumption:

- `multisite` — the default; one Statamic site per locale.
- `prefix` — the locale is read from the request path (`/en/…`, `/ar/…`), never from
  Statamic's site config. Configure the locales under `statamic.locales`.
  The sitemap lists each page once per language (`/about`, `/en/about`), cross-linked with
  the same hreflang set as the page head; `noindex_locales`, `noindex_paths` and
  `sitemap.exclude_paths` apply to each language URL.
  A language can also answer under `aliases` (Arabic at `/` and `/ar/`): its pages link the
  main URLs. `translated_if` is a pattern a page's title must match to count as translated
  (e.g. `'/^[^\p{Arabic}]+$/u'` for English), and `silaseo.hreflang.exclude_paths` lists
  sections that exist in one language only.
- Field profiles: `locale_fallbacks` adds per-language handles read as written (an English
  `title` beside an Arabic `title_ar`), and `strict_locales` stops a language from borrowing
  another language's bare value when its own twin is blank.
- Headless sites set `silaseo.headless` (the frontend renders the head from GraphQL); sites
  with several asset containers set `silaseo.statamic.asset_container`.
hreflang options (`silaseo.hreflang`): `codes` = `locale` (en-US) or `language` (en), and
`x_default` = the site handle whose URL is x-default. On multisite, a localization that was
never translated (no title of its own) is not advertised, and the `home` page points at the
site root.

- `session` — one site, the language switched per visitor on the **same URL** (the site's
  middleware calls `app()->setLocale()`); values come from the locale's twin handles
  (`seo_title_ar`). No hreflang is emitted, since every language shares one address. List
  the locales under `statamic.locales` (`['ar' => [], 'en' => []]`, first is the default).
- `singlesite` — a single-locale site.

A profile's `legacy_meta` handle (e.g. `meta_tags`, with its `_ar` twin) is read for the
hand-written markup older content carries. It only fills gaps: description, image and robots
from its meta tags, its JSON-LD as the page's schema override, other meta tags printed once;
loose text such as a pasted keyword list is dropped. A structured field always wins.

### Internal links

```php
'statamic' => [
    'links' => ['ttl' => 600, 'max_targets' => 1000],
],
```

---

## Programmatic API

Every page's SEO is accumulated on a request-scoped **meta service**, reachable via the
`seo()` helper or the `Seo` facade. Use it to set SEO on custom routes, or to override
anything the cascade resolved.

```php
use SilaSeo\Laravel\Facades\Seo;

Seo::title('Pricing')
   ->description('Simple, transparent plans.')
   ->image('https://example.com/og/pricing.png')
   ->canonical('https://example.com/pricing')
   ->robots(['index', 'follow'])
   ->alternate('ar', 'https://example.com/ar/pricing')
   ->schema(['@type' => 'Product', 'name' => 'Pro plan']);
```

| Method | Description |
|---|---|
| `for(mixed $source)` | Apply a source (an array payload or a `SeoSource`) in one call. |
| `defaults(array $payload)` | Set the cascade defaults. |
| `title` / `description` / `image` / `canonical` | Set individual tags. |
| `robots(array\|string)` / `noindex(bool $follow = true)` | Robots directives. |
| `alternate(string $hreflang, string $url)` | Add an hreflang alternate. |
| `schema(array $node)` | Add a JSON-LD node to the `@graph`. |
| `render()` | Get the resolved `SeoResult`. |
| `head()` | Render the full `<head>` HTML block. |
| `jsonLd()` | Render just the JSON-LD `<script>`. |
| `httpHeaders()` | Get SEO-related HTTP headers (e.g. `X-Robots-Tag`). |

Rendering helpers: `@seoHead` (Blade directive), `<x-seo-head />` (Blade component),
`{{ seo }}` (Antlers), or `seo()->head()`.

### Middleware

Aliases are registered for optional wiring:

| Alias | Effect |
|---|---|
| `silaseo.redirects` | Apply redirect rules. |
| `silaseo.404` | Log 404s. |
| `silaseo.robots` | Send the `X-Robots-Tag` header. |
| `silaseo.inject` | **Last-resort** — inject the SEO head before `</head>` for layouts you cannot edit. Do not combine with `@seoHead`. |

In Statamic, the redirect and 404-logging middleware are attached to the `web` group
automatically.

---

## Multilingual & hreflang

- `hreflang` alternates are emitted **only** when a page actually supplies them, so a
  page that was never translated is not advertised as if it were.
- Locale tags are normalised to BCP-47; anything that isn't a real language tag is dropped
  (so single-site installs never emit `hreflang="default"`).
- RTL locales drive the direction of the SERP/social previews.
- Choose how locales are detected with the [locale strategy](#locale-strategies).

---

## Using it in plain Laravel

Beyond Statamic, the `SilaSeo\Laravel` layer works in any Laravel app. Give an Eloquent
model SEO with the `HasSeo` trait (backed by a polymorphic `seo_meta` table — publish and
run the migrations first):

```php
use Illuminate\Database\Eloquent\Model;
use SilaSeo\Laravel\Concerns\HasSeo;
use SilaSeo\Laravel\Contracts\SeoSource;

class Post extends Model implements SeoSource
{
    use HasSeo;

    protected function defaultSeoPayload(string $locale): array
    {
        return [
            'title'       => $this->name,
            'description' => $this->excerpt,
            'image'       => $this->cover_url,
            'schema'      => ['@type' => 'Article', 'headline' => $this->name],
        ];
    }
}
```

Then in the controller / view:

```php
Seo::for($post);   // or seo()->for($post);
```

Stored per-record overrides (via the `seo_meta` relation) are merged over the model's
default payload.

---

## Statamic 4 / 5 / 6 support

The server-side features (meta, schema, sitemap, redirects, 404, robots, IndexNow) are
version-agnostic. The **in-form analysis panel** is a Vue component, and Statamic ships two
Control Panel generations:

- **Statamic 6** runs Vue 3. The panel is delivered through **Vite** (`resources/dist/`).
- **Statamic 4 & 5** run Vue 2.7. The panel is delivered as a **pre-built Vue 2.7 script**
  (`resources/dist-legacy/js/cp-legacy.js`) through the addon's `$scripts`.

The correct bundle is chosen automatically from the running Statamic major version — you
only ever run the publish command. Both bundles are committed, so **consumers never need
Node or npm.** If the version can't be determined, no CP script is shipped and the field
degrades to a display-only label (the rest of the publish form is unaffected).

---

## Troubleshooting

### The SEO tab is empty or doesn't show up in a collection

The blueprint isn't importing the fieldset. The fields and panel are **never** injected
automatically — each blueprint that needs SEO must import it. Open the collection's
blueprint (e.g. `resources/blueprints/collections/blogs/blog.yaml`) and make sure the
`seo` tab imports the fieldset:

```yaml
  seo:
    display: SEO
    sections:
      -
        fields:
          - import: 'silaseo::seo'
```

A tab defined as `sections: [ {} ]` (an empty section) renders blank — that's the usual
cause. See [Quick start → step 1](#1-add-the-seo-fields-to-every-public-collection).

### The SEO tab shows the analysis panel but no fields to fill in

You added the `seo_report` field on its own. Use the full `- import: 'silaseo::seo'` so the input
fields (focus keyword, title, description, image, canonical, …) come in with it — the
panel analyses those fields, so they must be present.

### The panel renders as a plain grey label (no score, no previews)

The Control Panel assets weren't published (or are stale after an update). Re-run:

```bash
php artisan vendor:publish --provider="SilaSeo\Statamic\ServiceProvider" --force
```

This copies the correct bundle for your Statamic version into `public/vendor/seo/`.
On a **server** deployment, run this on the server after each pull/update — the built
assets live under `public/` and aren't something you build locally; a `git pull` alone
won't refresh them. Then hard-refresh the Control Panel so the browser drops the old script.

---

## Development

Only needed if you change the Control Panel components (`resources/js/`). Consumers install
the committed bundles and never build.

```bash
npm install

# Statamic 6 bundle (Vue 3, Vite). Requires the @statamic/cms dev dependency.
npm run build

# Statamic 4/5 bundle (Vue 2.7, IIFE). Builds anywhere.
npm run build:legacy
```

Commit both `resources/dist/` and `resources/dist-legacy/` after a component change, and
bump `lib/Version.php` in the same commit that creates a release tag.

Run the test suite:

```bash
composer install
vendor/bin/phpunit
```

Suites: `core`, `laravel` and `statamic` are unit tests; `integration` boots a real
Statamic with the addon (fieldset namespace, install/doctor, the automatic head, redirects,
sitemap, IndexNow) and needs Statamic 5 or 6 (`Statamic\Testing\AddonTestCase` does not exist
in 4). To check another Statamic major, run in a scratch copy:

```bash
composer require statamic/cms:~5.73.0 -W        # integration suite included
vendor/bin/phpunit
```

---

## License

Proprietary — internal use within the fleet. Not for public distribution.
