<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Redirects;

use Statamic\Events\EntrySaved;
use Statamic\Events\EntrySaving;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Stache;
use Throwable;

/**
 * When an editor renames a published page's slug (or moves it in the page tree),
 * its old URL starts returning 404 and everything Google or other sites link to
 * is lost. This adds a 301 from every URL that changed to its new address, in
 * the SEO Settings redirects: the page itself, its child pages, and the entries
 * of a collection mounted on it (renaming /blog moves every post).
 *
 * The old URLs are read from Statamic's own URI index before the save and
 * compared with the entries' URIs after it, so nothing is guessed.
 *
 * Config: silaseo.redirects.on_uri_change (default true).
 */
final class UriChangeRedirects
{
    /** @var array<string, array<string, string>> saving entry id => (entry id => old uri) */
    private static array $snapshots = [];

    public function saving(EntrySaving $event): void
    {
        $entry = $event->entry;

        try {
            if (! $this->enabled() || ! $entry->id() || ! $entry->getOriginal('published') || $entry->getOriginal('slug') === null) {
                return;
            }

            $uris = [];

            foreach ($this->collectionsAffectedBy($entry) as $handle) {
                foreach (Stache::store('entries')->store($handle)->index('uri')->load()->items() as $id => $uri) {
                    if (is_string($uri) && $uri !== '') {
                        $uris[(string) $id] = $uri;
                    }
                }
            }

            self::$snapshots[$entry->id()] = $uris;
        } catch (Throwable) {
            // Never let SEO bookkeeping block a save.
        }
    }

    public function saved(EntrySaved $event): void
    {
        $id = $event->entry->id();
        $before = self::$snapshots[$id] ?? null;
        unset(self::$snapshots[$id]);

        // Children and mounted entries only move when the page itself did: an
        // ordinary save (content edit) costs nothing beyond this comparison.
        if ($before === null || ($before[$id] ?? null) === null || $event->entry->uri() === $before[$id]) {
            return;
        }

        try {
            // Child page URIs are still cached (and indexed) with their old value
            // here; recompute them so uri() returns where the page now lives.
            $this->flushUriCaches();

            foreach ($this->collectionsAffectedBy($event->entry) as $handle) {
                Collection::find($handle)?->updateEntryUris();
            }

            $this->flushUriCaches();

            $moves = [];

            foreach ($before as $entryId => $oldUri) {
                $entry = Entry::find($entryId);

                if ($entry === null || $entry->status() !== 'published') {
                    continue;
                }

                $newUri = $entry->uri();
                $newUrl = $entry->url();

                if (! is_string($newUri) || ! is_string($newUrl) || $newUri === $oldUri || ! str_ends_with($newUrl, rtrim($newUri, '/'))) {
                    continue;
                }

                // url() is the uri behind the site's path (/en/...): put the old uri behind the same path.
                $prefix = substr($newUrl, 0, strlen($newUrl) - strlen(rtrim($newUri, '/')));
                $moves[rtrim($prefix, '/') . '/' . ltrim($oldUri, '/')] = $newUrl;
            }

            if ($moves !== []) {
                (new GlobalRedirectStore())->moved($moves);
            }
        } catch (Throwable) {
            // The global may be missing (silaseo:install not run): nothing to record into.
        }
    }

    /**
     * @return list<string>
     */
    private function collectionsAffectedBy(object $entry): array
    {
        $handles = [$entry->collectionHandle()];

        foreach (Collection::all() as $collection) {
            if ($collection->mount()?->id() === ($entry->origin()?->id() ?? $entry->id()) || $collection->mount()?->id() === $entry->id()) {
                $handles[] = $collection->handle();
            }
        }

        return array_values(array_unique($handles));
    }

    private function flushUriCaches(): void
    {
        foreach (['entry-uris', 'structure-uris', 'structure-entries'] as $store) {
            \Statamic\Facades\Blink::store($store)->flush();
        }
    }

    private function enabled(): bool
    {
        return (bool) config('silaseo.redirects.on_uri_change', true);
    }
}
