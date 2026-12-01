<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Headless;

use SilaSeo\Core\Cascade\DefaultsResolver;
use SilaSeo\Core\Meta\TitleFormatter;
use SilaSeo\Core\Render\HeadRenderer;
use SilaSeo\Laravel\MetaService;
use SilaSeo\Laravel\Routing\SeoRegistry;
use SilaSeo\Laravel\Settings\SettingsRepository;
use SilaSeo\Statamic\EntryMapper;
use SilaSeo\Statamic\EntrySeo;
use SilaSeo\Statamic\Gateway\StatamicGateway;
use SilaSeo\Statamic\Indexing\IndexingPolicy;
use SilaSeo\Statamic\Settings\SettingsReader;
use Statamic\Facades\Site;
use Throwable;

/**
 * The SEO of an entry as data, for a front end that renders the page itself
 * (Next.js, Nuxt, an app) and asks Statamic over GraphQL or an API.
 *
 * Built exactly like the head a Statamic-rendered page gets -- the site's SEO
 * Settings, the entry's fields through the profile, the indexing policy -- in a
 * MetaService of its own, so resolving many entries in one GraphQL query never
 * mixes them up, and in the entry's own site so each language gets its settings.
 */
final class PageSeoData
{
    /**
     * @return array{title: string, description: ?string, canonical: ?string, robots: ?string, image: ?string,
     *     og_type: ?string, alternates: list<array{hreflang: string, href: string}>, json_ld: ?string, head: string}
     */
    public static function forEntry(object $entry): array
    {
        return self::inSite(self::siteOf($entry), static function () use ($entry): array {
            $seo = self::meta();
            (new SettingsReader())->applyTo($seo);

            try {
                $url = method_exists($entry, 'absoluteUrl') ? (string) $entry->absoluteUrl() : '';
            } catch (Throwable) {
                $url = '';
            }

            if ($url !== '') {
                $seo->forUrl($url);
            }

            $site = Site::current();
            $seo->forLocale((string) ($site?->locale() ?? app()->getLocale()));

            (new EntrySeo(app(StatamicGateway::class), app(EntryMapper::class), $seo))
                ->apply($entry, self::schemaType($entry));

            $robots = IndexingPolicy::fromConfig()->robotsFor(
                (string) parse_url($url, PHP_URL_PATH),
                $site?->handle(),
            );

            if ($robots !== null) {
                $seo->robots($robots);
            }

            return self::present($seo);
        });
    }

    /**
     * Site-wide Organization / WebSite data for routes with no entry behind them
     * (404, search, pages served from a database).
     *
     * @return array<string,mixed>
     */
    public static function forSite(?string $site = null): array
    {
        return self::inSite($site, static function (): array {
            $seo = self::meta();
            $seo->forUrl((string) (Site::current()?->absoluteUrl() ?? url('/')));
            $seo->forLocale((string) (Site::current()?->locale() ?? app()->getLocale()));
            (new SettingsReader())->applyTo($seo);

            return self::present($seo);
        });
    }

    /**
     * @return array<string,mixed>
     */
    private static function present(MetaService $seo): array
    {
        $context = $seo->resolveContext();
        $noindex = in_array('noindex', $context->robots, true);

        return [
            'title' => (new TitleFormatter())->format($context->title, $context->titlePattern, $context->siteName),
            'description' => $context->description,
            'canonical' => $noindex ? null : $context->effectiveCanonical(),
            'robots' => $context->robots === [] ? null : implode(', ', $context->robots),
            'image' => $context->image,
            'og_type' => $context->ogType,
            'alternates' => self::alternates($context->alternates),
            'json_ld' => $seo->jsonLd() !== '' ? $seo->jsonLd() : null,
            'head' => $seo->headTag(),
        ];
    }

    /**
     * The same list the head prints: with an x-default (the first alternate)
     * when none was given.
     *
     * @param list<\SilaSeo\Core\Hreflang\Alternate> $alternates
     *
     * @return list<array{hreflang: string, href: string}>
     */
    private static function alternates(array $alternates): array
    {
        $list = array_map(static fn ($a): array => ['hreflang' => $a->hreflang, 'href' => $a->url], $alternates);

        if ($list !== [] && ! in_array('x-default', array_map('strtolower', array_column($list, 'hreflang')), true)) {
            $list[] = ['hreflang' => 'x-default', 'href' => $list[0]['href']];
        }

        return $list;
    }

    private static function meta(): MetaService
    {
        return new MetaService(
            new DefaultsResolver(),
            new HeadRenderer(),
            app(SeoRegistry::class),
            app(SettingsRepository::class),
            (array) config('silaseo', []),
        );
    }

    /**
     * @template T
     *
     * @param \Closure(): T $build
     *
     * @return T
     */
    private static function inSite(?string $handle, \Closure $build): mixed
    {
        $previous = Site::current()?->handle();

        if ($handle !== null && Site::get($handle) !== null) {
            Site::setCurrent($handle);
        }

        try {
            return $build();
        } finally {
            if ($previous !== null) {
                Site::setCurrent($previous);
            }
        }
    }

    private static function siteOf(object $entry): ?string
    {
        try {
            return method_exists($entry, 'locale') ? (string) $entry->locale() : null;
        } catch (Throwable) {
            return null;
        }
    }

    private static function schemaType(object $entry): string
    {
        $type = method_exists($entry, 'collectionHandle')
            ? ((array) config('silaseo.statamic.schema_types', []))[$entry->collectionHandle()] ?? null
            : null;

        return is_string($type) && $type !== '' ? $type : 'Article';
    }
}
