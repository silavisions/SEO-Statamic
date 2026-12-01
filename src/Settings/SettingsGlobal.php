<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Settings;

use SilaSeo\Statamic\Fields\AssetUrl;
use Statamic\Facades\GlobalSet;
use Throwable;

/**
 * The one reader of the `seo_settings` Statamic global, shared by the settings,
 * redirects, robots.txt and IndexNow code.
 *
 * It reads `values()` rather than `data()`: on a multisite install a localization
 * only stores what was changed for that site, and `data()` drops everything
 * inherited from the origin -- so a second site saw no redirects, no robots.txt
 * and no Organization at all.
 */
final class SettingsGlobal
{
    public const HANDLE = 'seo_settings';

    /**
     * @return array<string,mixed>
     */
    public static function values(): array
    {
        try {
            $localized = GlobalSet::find(self::HANDLE)?->inCurrentSite();

            return $localized ? (array) $localized->values()->all() : [];
        } catch (Throwable) {
            return [];
        }
    }

    public static function exists(): bool
    {
        try {
            return GlobalSet::find(self::HANDLE) !== null;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * A URL for an image setting. Accepts what older installs stored (a full URL
     * typed into a text field) and what the shipped fieldset stores (an asset
     * path, resolved through the field's container to an absolute URL).
     */
    public static function imageUrl(string $handle): ?string
    {
        $raw = self::values()[$handle] ?? null;
        $raw = is_array($raw) ? (reset($raw) ?: null) : $raw;

        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        if (preg_match('#^(https?:)?//#i', trim($raw)) || str_starts_with(trim($raw), '/')) {
            return trim($raw);
        }

        try {
            $localized = GlobalSet::find(self::HANDLE)?->inCurrentSite();
            $url = $localized ? AssetUrl::from($localized->augmentedValue($handle)->value()) : null;

            if ($url !== null) {
                return $url;
            }
        } catch (Throwable) {
            // fall through
        }

        return null;
    }
}
