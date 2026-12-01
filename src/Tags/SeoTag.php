<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Tags;

use SilaSeo\Laravel\MetaService;
use SilaSeo\Statamic\Support\ImageAlt;
use Statamic\Tags\Tags;

/**
 * Antlers tag: {{ seo:head }} (or {{ seo }}) renders the resolved SEO <head>
 * block for the current page; {{ seo:alt }} / {{ seo:img_attrs }} give an image's
 * alt text, honouring the asset's Decorative switch.
 */
class SeoTag extends Tags
{
    protected static $handle = 'seo';

    public function index(): string
    {
        return $this->head();
    }

    public function head(): string
    {
        return app(MetaService::class)->headTag();
    }

    /** {{ seo:body_start }} right after <body>. */
    public function bodyStart(): string
    {
        return app(MetaService::class)->scripts('body_start');
    }

    /** {{ seo:body_end }} right before </body>. */
    public function bodyEnd(): string
    {
        return app(MetaService::class)->scripts('body_end');
    }

    /**
     * {{ seo:alt :image="hero" fallback="{title}" }} -- the image's alt text, or
     * nothing when the asset is marked decorative.
     */
    public function alt(): string
    {
        return htmlspecialchars(
            ImageAlt::text($this->params->get('image'), (string) $this->params->get('fallback', '')),
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8',
        );
    }

    /**
     * <img src="{{ url }}" {{ seo:img_attrs :image="hero" fallback="{title}" }}>
     */
    public function imgAttrs(): string
    {
        return ImageAlt::attributes($this->params->get('image'), (string) $this->params->get('fallback', ''));
    }
}