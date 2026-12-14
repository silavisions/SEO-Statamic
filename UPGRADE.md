# Upgrading to SilaSEO 3

v3 makes the package the single place a site's SEO is managed: fields, settings, redirects,
sitemap and the head all come from the package, so a change released here reaches every
site with `composer update`.

## Per-site checklist

1. `composer require silaseo/seo:^3.0`
2. `php artisan silaseo:install` — creates the `seo_settings` global if missing and its
   blueprint. If the site already has a custom `seo_settings` blueprint the command lists
   the package settings it lacks; re-run with `--force` to replace it (a backup is kept
   next to it).
3. In every public collection blueprint, replace `- import: seo` with
   `- import: 'silaseo::seo'`, then delete `resources/fieldsets/seo.yaml` (the published
   copy). Field handles are unchanged, so no content changes.
   On a site with more than one asset container, set `SILASEO_ASSET_CONTAINER` (or
   `silaseo.statamic.asset_container`) to the images container: the imported image fields
   cannot name one, and Statamic refuses to render them otherwise.
4. In the layout, keep only `@seoHead` / `<x-seo-head />` / `{{ seo }}`. Calls to
   `silaseo_settings()` and `silaseo_entry($page)` can be removed (they still work and still
   win, but are no longer needed). If you passed a schema type to `silaseo_entry()`, move it
   to `silaseo.statamic.schema_types`.
5. Asset containers: replace the `alt` field in each `resources/blueprints/assets/*.yaml`
   with `- import: 'silaseo::asset'` (adds the Decorative switch; the `alt` handle is the same),
   and print alt text with `silaseo_img_attrs($image, $fallback)` / `{{ seo:img_attrs }}`.
6. Move site-specific noindex rules (thank-you pages, checkout, a hidden language) out of
   templates into `silaseo.indexing.noindex_paths` / `noindex_locales`.
7. Copy the site's `script_seo` global (first_head / last_head / first_body / last_body) into
   SEO Settings > Scripts, delete the hand-written output from the layout, and add
   `@seoBodyStart` / `@seoBodyEnd` (or `{{ seo:body_start }}` / `{{ seo:body_end }}`).
8. `php artisan silaseo:import-redirects --global=redirect ...` (add `--dry-run` first), then
   remove the site's own redirect routes/middleware and its `redirect` global.
9. Sitemap: remove pecotamic/sitemap or the site's own controller and set
   `silaseo.sitemap` (`enabled`, `split`, `taxonomies`, `exclude_paths`); add redirects from
   any old per-language sitemap URLs to `/sitemaps/{site}.xml`.
10. Remove site code the package now covers: a LocaleStrategy decorator (use
    `silaseo.hreflang`), a UnicodeSlugController (use `silaseo.slugs.unicode`), GraphQL SEO
    fields (use `seo { ... }`), hand-written BreadcrumbList.
11. `php artisan vendor:publish --provider="SilaSeo\Statamic\ServiceProvider" --force`
12. `php artisan silaseo:doctor` and fix what it reports.

## Behaviour changes

| Area | v2 | v3 |
|---|---|---|
| Head | Layout had to call `silaseo_settings()` / `silaseo_entry()`; the Antlers tag ignored both | Applied automatically before the head renders (`silaseo.statamic.auto`) |
| Fieldset | Published copy in each project | Imported from the package as `silaseo::seo` |
| Settings global | Created by hand; Redirects screen silently saved nothing without it | `silaseo:install`; saving without it raises an error |
| Multisite settings | Read with `data()`: non-default sites saw nothing | Read with `values()`: sites inherit the default site |
| og:image | An asset field emitted its container path | Absolute URL of the asset |
| Schema `inLanguage` | Site handle (`default`) | Site language (`ar`, `en`) |
| Redirects | Exact, case-sensitive, encoded Arabic never matched, GET only, query dropped, A→B→A loops | Decoded + case-insensitive, HEAD too, query kept, loops ignored, chains in one hop, prefix rules, protected paths |
| Sitemap | Listed drafts in window, redirected pages, canonical-elsewhere pages; `hreflang="default"`; uncached | Only indexable URLs, language codes, cached per host and invalidated on save |
| robots.txt | No `Sitemap:` line | Absolute `Sitemap:` line when the package sitemap is on |
| IndexNow | Synchronous during the save; pinged drafts and noindex pages; `{key}.txt` captured any 8+ char text file | After the response; published, indexable pages only; key must contain a digit |
| Migrations | Loaded on every site (`migrate` created `seo_*` tables) | Only with `silaseo.database.enabled` / `SILASEO_DATABASE=true` |
| CP Redirects / 404 screens | Any CP user | `view`/`edit` permission on the `seo_settings` global |
| Redirect match / enabled | Not editable; saving or importing dropped both | Grid columns, kept on save and import, CSV columns |
| nofollow | Not available | `seo_nofollow` toggle (listable) |
| Canonical on noindex pages | Printed | Omitted |
| Forced noindex | Hand-written in each site's templates | `silaseo.indexing.noindex_paths` / `noindex_locales`; also kept out of sitemap and IndexNow |
| `legacy_meta` (e.g. `meta_tags`) | Mapped but never read | Fills gaps; its JSON-LD replaces the automatic node of the same kind; loose text dropped |
| Hand-written Organization / WebSite JSON-LD | Printed beside the automatic ones | The automatic node is skipped |
| `seo_canonical` / `seo_schema_json` | Anything saved | Validated in the CP |
| Same-URL bilingual sites | No strategy | `locale_strategy: session` |
| Decorative images | — | `silaseo::asset` + `silaseo_alt()` / `{{ seo:alt }}` |
| Head / body scripts | Each site's own `script_seo` global printed by hand | Scripts tab in SEO Settings, printed by `@seoHead` / `@seoBodyStart` / `@seoBodyEnd` |
| Sitemap | One urlset, entries only | Optional per-site index, taxonomy terms, collection and path filters |
| BreadcrumbList | — | Automatic on every entry |
| hreflang | Locale codes, untranslated localizations and /home aliases advertised | Options for codes and x-default; untranslated pages and /home aliases fixed |
| Renamed / moved pages | Old URL 404s | 301 added automatically |
| Analysis panel | Read seo_* handles whatever the profile | Reads through the profile; meta fields kept out of the body text |
| Headless | — | `seo` field in Statamic GraphQL |

## Requirements

`import: 'silaseo::seo'` needs v3 installed: on an older version Statamic throws when it
cannot find the namespace.

## 3.3: one SEO tab on every collection

Nothing to do on a site: after `composer update silaseo/seo`, every collection that has a
route shows one **SEO** tab in the Control Panel, with the SEO Analysis panel at the end.

- The tab gathers the fields the site's field profile names (`description` on one site,
  `seo_description` on another), with their language twins (`_ar` / `_en`), the legacy
  meta field and any other `seo_*` field, from wherever the blueprint kept them.
- A field the profile maps but a blueprint lacks is added from the package fieldset under
  the site's own handle. A field the profile leaves `null` is never added.
- Collections without a route (data shown inside other pages) get no tab.
- Only the blueprint in memory changes, on Control Panel requests: no blueprint file is
  written, entry data is untouched (it is stored by handle, not by tab), and the front end,
  sitemap and GraphQL see the blueprints as the site wrote them.
- `SILASEO_CP_TAB=false` (`silaseo.statamic.cp_tab`) turns it off, for emergencies.

The analysis now reads an entry's language from its site, so a single-site install (site
handle `default`) is analysed in the site's language and reads the profile's twins (`_ar`).
The live Google / social preview reads the same handles as the analysis.

## 3.5: one sitemap per language on prefix sites

Nothing changes until a site opts in.

- `sitemap.split` on a single site whose languages are URL prefixes now gives one sitemap
  per language, `/sitemaps/{locale}.xml`, instead of one for the whole site. A language in
  `indexing.noindex_locales` is left out of the index (and its sitemap answers 404) until it
  opens.
- `indexing.noindex_untranslated` (default false): on such a site, a page viewed under a
  prefixed language it has no translation for is "noindex, follow".
- `sitemap.stylesheet` (default false): links a CSS layout, served at `/sitemaps/style` (no
  `.css` extension, which web servers often answer themselves).

## 3.4: move a site's own field names to the package's

`php artisan silaseo:migrate-fields` moves entry content from the handles a site's profile
names (`description`, `og_image`, `canonical_link`, `schema_json`, and their `_ar` twins) to
the package's (`seo_description`, `seo_image`, `seo_canonical`, `seo_schema_json`), in every
collection that has pages.

- **A dry run by default.** It prints the moves, a table per collection and every entry it
  would skip or that needs a person's look. Nothing is written without `--apply`.
- **Backup first.** `--apply` copies each entry file it changes to
  `storage/app/silaseo/migrations/STAMP/`; `--restore=STAMP` puts them back and clears the
  Stache.
- **Nothing is overwritten.** A target that already holds a different value skips the entry.
- **The page must not change.** For every locale it works out the title, description, image,
  canonical, robots, schema and extra meta tags with the old profile on the old data and the
  new profile on the new data; an entry whose head would differ is skipped and reported.
- **The legacy field** (`meta_tags`): JSON-LD moves to the schema field, a description fills
  the description field where it was empty, a robots tag becomes the toggles, `keywords` and
  copies of tags the head already prints are dropped, any other tag stays. Text outside any
  tag is never printed but stays in place and is reported, for a person to move.
- **Idempotent.** A second run finds nothing to move.

Options: `--from=PROFILE` (default: the active one), `--to=PROFILE` (default `native`),
`--drop=KEY` (delete a stray key), `--collection=HANDLE`, `-v` (list every change).

Order on a live site, where editors edit: deploy the profile the dry run prints under
"Profile to run afterwards" (keeping the old profile under another name for `--from`) and the
templates that read the new handles, run the dry run, then `--apply`.
