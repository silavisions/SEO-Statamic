<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Support;

use Throwable;

/**
 * Alt text for an image, honouring the asset's "Decorative" switch
 * (silaseo::asset fieldset).
 *
 * A decorative image -- a divider, a background flourish, an icon next to a text
 * label -- must have an EMPTY alt so screen readers skip it and search engines do
 * not read it as content. Every other image gets its alt text, or the fallback
 * the template passes (usually the page or card title) when the editor left it
 * blank.
 *
 * Accepts whatever a template has at hand: an Asset, an augmented assets value
 * (single asset, query builder or collection), an augmented array, or a
 * Statamic Value wrapping any of those.
 */
final class ImageAlt
{
    public static function isDecorative(mixed $image): bool
    {
        return (bool) self::read(self::asset($image), 'decorative');
    }

    public static function text(mixed $image, string $fallback = ''): string
    {
        $asset = self::asset($image);

        if ((bool) self::read($asset, 'decorative')) {
            return '';
        }

        $alt = self::read($asset, 'alt');
        $alt = is_scalar($alt) || $alt instanceof \Stringable ? trim((string) $alt) : '';

        return $alt !== '' ? $alt : trim($fallback);
    }

    /**
     * Ready-to-print attributes: `alt="…"`, or `alt="" role="presentation"`.
     */
    public static function attributes(mixed $image, string $fallback = ''): string
    {
        if (self::isDecorative($image)) {
            return 'alt="" role="presentation"';
        }

        return 'alt="' . htmlspecialchars(self::text($image, $fallback), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
    }

    private static function asset(mixed $value): mixed
    {
        try {
            if ($value instanceof \Statamic\Fields\Value) {
                $value = $value->value();
            }

            if ($value instanceof \Statamic\Contracts\Query\Builder) {
                return $value->get()->first();
            }

            if ($value instanceof \Illuminate\Support\Enumerable) {
                return $value->first();
            }

            if (is_array($value) && array_is_list($value)) {
                return $value[0] ?? null;
            }
        } catch (Throwable) {
            return null;
        }

        return $value;
    }

    private static function read(mixed $asset, string $key): mixed
    {
        try {
            if ($asset instanceof \Statamic\Contracts\Assets\Asset) {
                $value = $asset->get($key);
            } elseif (is_array($asset) || $asset instanceof \ArrayAccess) {
                // Augmented arrays and Statamic Values (a replicator set, a global).
                $value = $asset[$key] ?? null;
            } elseif (is_object($asset) && method_exists($asset, 'get')) {
                $value = $asset->get($key);
            } elseif (is_object($asset)) {
                $value = $asset->{$key} ?? null;
            } else {
                return null;
            }

            return $value instanceof \Statamic\Fields\Value ? $value->value() : $value;
        } catch (Throwable) {
            return null;
        }
    }
}
