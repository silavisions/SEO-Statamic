<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\IndexNow;

use Throwable;

/**
 * Submits a saved or deleted entry's URL to IndexNow when a key is configured.
 * Disabled (no-op) until an IndexNow key is set in the SEO Settings global.
 */
final class SubmitEntryToIndexNow
{
    public function __construct(
        private readonly IndexNowConfig $config,
        private readonly IndexNowPinger $pinger,
    ) {
    }

    public function handle(object $event): void
    {
        $key = $this->config->key();

        if ($key === '') {
            return;
        }

        $entry = $event->entry ?? null;

        if (! is_object($entry) || ! method_exists($entry, 'absoluteUrl')) {
            return;
        }

        // A saved draft, scheduled or noindex page is not a URL search engines
        // should crawl. (A deletion is still announced: the URL is gone.)
        if (! $event instanceof \Statamic\Events\EntryDeleted && ! $this->indexable($entry)) {
            return;
        }

        try {
            $url = (string) $entry->absoluteUrl();
        } catch (Throwable) {
            return;
        }

        $target = IndexNowSubmission::for($url, $key);

        if ($target === null) {
            return;
        }

        // After the response is sent: the CP save must not wait up to 5 s on a
        // third-party API.
        $pinger = $this->pinger;
        app()->terminating(static function () use ($pinger, $target, $key): void {
            $pinger->submit([$target['url']], $key, $target['host'], $target['keyLocation']);
        });
    }

    private function indexable(object $entry): bool
    {
        try {
            if (method_exists($entry, 'status') && $entry->status() !== 'published') {
                return false;
            }

            if (! \SilaSeo\Statamic\Indexing\IndexingPolicy::fromConfig()->allowsEntry($entry)) {
                return false;
            }

            return ! app(\SilaSeo\Statamic\Fields\FieldResolver::class)->bool($entry, 'robots');
        } catch (Throwable) {
            return true;
        }
    }
}