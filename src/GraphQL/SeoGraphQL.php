<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\GraphQL;

use SilaSeo\Statamic\Headless\PageSeoData;
use Statamic\Facades\GraphQL;
use Statamic\GraphQL\Types\EntryInterface;
use Throwable;

/**
 * Adds `seo` to every entry type and to the SEO Settings global in Statamic's
 * GraphQL API:
 *
 *   entry(uri: "/about", site: "ar") { title seo { title description canonical robots alternates { hreflang href } json_ld } }
 *   globalSet(handle: "seo_settings", site: "ar") { ... on GlobalSet_SeoSettings { seo { json_ld } } }
 *
 * The global's `seo` carries only the site-wide nodes, for routes with no entry.
 * Config: silaseo.graphql (default true; inert while Statamic's GraphQL is off).
 */
final class SeoGraphQL
{
    public static function register(): void
    {
        GraphQL::addType(HreflangType::class);
        GraphQL::addType(SeoType::class);

        GraphQL::addField(EntryInterface::NAME, 'seo', static fn (): array => [
            'type' => GraphQL::type(SeoType::NAME),
            'resolve' => static fn ($entry): ?array => self::safely(static fn (): array => PageSeoData::forEntry($entry)),
        ]);

        GraphQL::addField('GlobalSet_SeoSettings', 'seo', static fn (): array => [
            'type' => GraphQL::type(SeoType::NAME),
            'resolve' => static fn ($globals): ?array => self::safely(static fn (): array => PageSeoData::forSite(
                is_object($globals) && method_exists($globals, 'locale') ? (string) $globals->locale() : null,
            )),
        ]);
    }

    private static function safely(\Closure $build): ?array
    {
        try {
            return $build();
        } catch (Throwable) {
            return null; // a broken entry must not fail the whole query
        }
    }
}
