<?php

declare(strict_types=1);

namespace SilaSeo\Statamic;

use SilaSeo\Laravel\MetaService;
use SilaSeo\Statamic\Indexing\IndexingPolicy;
use SilaSeo\Statamic\Settings\SettingsReader;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\View\Cascade;
use Throwable;

/**
 * Runs right before the SEO head is rendered and fills in what the page did not
 * set itself: the SEO Settings global, and the Statamic entry being viewed.
 *
 * That is what lets a layout contain nothing but `@seoHead` / `{{ seo }}`. Before
 * v3 every layout had to call silaseo_settings() and silaseo_entry($page) by hand,
 * Antlers could not do it at all, and in practice most sites ended up building
 * their own <head> around the package.
 *
 * Explicit calls still win: silaseo_entry(), silaseo_settings() or Seo::for()
 * made by the page are never repeated or overridden.
 *
 * Config: silaseo.statamic.auto.settings / .entry (both default true) and
 * silaseo.statamic.schema_types (collection handle => schema type).
 */
final class CurrentPageSeo
{
    public function __construct(
        private readonly EntrySeo $entrySeo,
        private readonly SettingsReader $settings,
    ) {
    }

    public function prepare(MetaService $seo): void
    {
        $auto = (array) config('silaseo.statamic.auto', []);

        if (($auto['settings'] ?? true) && ! $seo->marked(SettingsReader::MARK)) {
            $this->settings->applyTo($seo);
        }

        if (($auto['entry'] ?? true) && ! $seo->hasSource() && ! $seo->marked(EntrySeo::MARK)) {
            $entry = $this->currentEntry();

            if ($entry !== null) {
                $this->entrySeo->apply($entry, $this->schemaTypeFor($entry));
            }
        }

        // Last, so neither the entry nor the page can switch it off.
        $this->applyPolicy($seo);
    }

    private function applyPolicy(MetaService $seo): void
    {
        if (! app()->bound('request')) {
            return;
        }

        try {
            $locale = app(\SilaSeo\Statamic\Locale\LocaleStrategy::class)->current();
        } catch (Throwable) {
            $locale = null;
        }

        $robots = IndexingPolicy::fromConfig()->robotsFor(request()->path(), $locale);

        if ($robots !== null) {
            $seo->robots($robots);
        }
    }

    /**
     * The entry Statamic is rendering, or -- for a Laravel route such as
     * Route::view('/about', ...) whose URL also belongs to an entry -- the entry
     * at the requested URI. Drafts and scheduled entries render as 404 and must
     * never lend their SEO to the error page.
     */
    public function currentEntry(): ?EntryContract
    {
        try {
            $content = app()->bound(Cascade::class) ? app(Cascade::class)->content() : null;

            if (! $content instanceof EntryContract && app()->bound('request')) {
                $site = Site::current();
                $uri = self::siteRelativeUri('/' . ltrim(rawurldecode(request()->path()), '/'), (string) $site->url());

                // A site root served by a Laravel route takes its SEO from the
                // site's `home` entry, the page the sitemap lists at that root.
                $content = Entry::findByUri($uri, $site->handle())
                    ?? ($uri === '/' ? Entry::findByUri('/home', $site->handle()) : null);
            }
        } catch (Throwable) {
            return null;
        }

        if (! $content instanceof EntryContract) {
            return null;
        }

        return method_exists($content, 'status') && $content->status() !== 'published' ? null : $content;
    }

    /**
     * The request path as an entry URI of the site: a multisite whose sites live
     * under /ar/ and /en/ stores /about-us, not /ar/about-us.
     */
    public static function siteRelativeUri(string $path, string $siteUrl): string
    {
        $prefix = rtrim((string) parse_url($siteUrl, PHP_URL_PATH), '/');

        if ($prefix === '' || ($path !== $prefix && ! str_starts_with($path, $prefix . '/'))) {
            return $path;
        }

        return substr($path, strlen($prefix)) ?: '/';
    }

    private function schemaTypeFor(EntryContract $entry): string
    {
        $map = (array) config('silaseo.statamic.schema_types', []);
        $type = $map[$entry->collectionHandle()] ?? null;

        return is_string($type) && $type !== '' ? $type : 'Article';
    }
}
