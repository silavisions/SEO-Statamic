<?php

declare(strict_types=1);

namespace SilaSeo\Statamic;

use SilaSeo\Laravel\MetaService;
use SilaSeo\Statamic\Gateway\StatamicGateway;

/**
 * Applies a Statamic entry's SEO (fields + JSON-LD + hreflang) to the
 * request-scoped {@see MetaService}, so a Blade- or Antlers-rendered entry page
 * gets the same head as any other page type.
 */
final class EntrySeo
{
    /** Marked on the MetaService once an entry was applied this request. */
    public const MARK = 'statamic.entry';

    public function __construct(
        private readonly StatamicGateway $gateway,
        private readonly EntryMapper $mapper,
        private readonly MetaService $seo,
    ) {
    }

    public function apply(object $entry, string $schemaType = 'Article'): void
    {
        $this->seo->mark(self::MARK);

        // A structured collection hands out a Page that forwards most calls to its
        // entry through __call, which method_exists() cannot see: localizations,
        // and so every hreflang alternate, went missing. Work on the entry itself.
        if (is_a($entry, 'Statamic\Structures\Page') && method_exists($entry, 'entry') && is_object($entry->entry())) {
            $entry = $entry->entry();
        }

        $data = $this->gateway->extract($entry, $schemaType);

        $this->seo->for($this->mapper->toPayload($data['fields'], $data['context']));

        foreach ($data['alternates'] as $alternate) {
            $this->seo->alternate($alternate['hreflang'], $alternate['url']);
        }
    }
}