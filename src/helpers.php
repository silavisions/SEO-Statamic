<?php

declare(strict_types=1);

use SilaSeo\Laravel\MetaService;
use SilaSeo\Statamic\EntrySeo;
use SilaSeo\Statamic\Settings\SettingsReader;

if (! function_exists('silaseo_entry')) {
    /**
     * Apply a Statamic entry's SEO (meta + JSON-LD + hreflang) to the current
     * request, then return the entry for convenience.
     *
     * @template T of object
     *
     * @param T $entry
     *
     * @return T
     */
    function silaseo_entry(object $entry, string $schemaType = 'Article'): object
    {
        app(EntrySeo::class)->apply($entry, $schemaType);

        return $entry;
    }
}

if (! function_exists('silaseo_settings')) {
    /**
     * Apply the site-wide SEO Settings global (defaults + Organization) to the
     * current request's meta service. Call once in the site layout's <head>.
     */
    function silaseo_settings(): void
    {
        app(SettingsReader::class)->applyTo(app(MetaService::class));
    }
}

if (! function_exists('silaseo_alt')) {
    /**
     * Alt text for an image: empty when the asset is marked decorative, else its
     * alt, else $fallback (e.g. the card title).
     */
    function silaseo_alt(mixed $image, string $fallback = ''): string
    {
        return \SilaSeo\Statamic\Support\ImageAlt::text($image, $fallback);
    }
}

if (! function_exists('silaseo_img_attrs')) {
    /**
     * `alt="…"` for an image, or `alt="" role="presentation"` when it is
     * decorative. Print unescaped: {!! silaseo_img_attrs($image, $title) !!}
     */
    function silaseo_img_attrs(mixed $image, string $fallback = ''): string
    {
        return \SilaSeo\Statamic\Support\ImageAlt::attributes($image, $fallback);
    }
}
