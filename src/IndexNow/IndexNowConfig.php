<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\IndexNow;

use SilaSeo\Statamic\Settings\SettingsGlobal;

/**
 * Reads the IndexNow key from the `seo_settings` global. An empty key means the
 * integration is disabled — nothing is served or submitted until a key is set.
 */
final class IndexNowConfig
{
    public function key(): string
    {
        $value = SettingsGlobal::values()['indexnow_key'] ?? null;

        // The documented config fallback, for sites that keep secrets out of content.
        if (! is_string($value) || trim($value) === '') {
            $value = config('silaseo.integrations.indexnow_key');
        }

        return is_string($value) ? trim($value) : '';
    }

    public function enabled(): bool
    {
        return $this->key() !== '';
    }
}