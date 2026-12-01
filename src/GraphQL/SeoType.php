<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\GraphQL;

use Rebing\GraphQL\Support\Type;
use Statamic\Facades\GraphQL;

/**
 * `seo { ... }` on every entry (and on the SEO Settings global): the page's SEO
 * as data for a front end that renders its own <head>.
 */
class SeoType extends Type
{
    public const NAME = 'SilaSeo';

    protected $attributes = [
        'name' => self::NAME,
        'description' => 'SEO for this page, built the same way as for a Statamic-rendered page.',
    ];

    public function fields(): array
    {
        return [
            'title' => ['type' => GraphQL::string(), 'description' => 'Finished <title> text, site name pattern applied.'],
            'description' => ['type' => GraphQL::string()],
            'canonical' => ['type' => GraphQL::string(), 'description' => 'Null on noindex pages: print no canonical then.'],
            'robots' => ['type' => GraphQL::string(), 'description' => 'Content of the robots meta tag, or null (indexable).'],
            'image' => ['type' => GraphQL::string(), 'description' => 'Absolute share image URL.'],
            'og_type' => ['type' => GraphQL::string()],
            'alternates' => ['type' => GraphQL::listOf(GraphQL::type(HreflangType::NAME))],
            'json_ld' => ['type' => GraphQL::string(), 'description' => 'Finished JSON-LD; print verbatim inside <script type="application/ld+json">. Do not parse and re-encode.'],
            'head' => ['type' => GraphQL::string(), 'description' => 'The whole <head> block as HTML, for front ends that just print it.'],
        ];
    }
}
