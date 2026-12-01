<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Locale;

use SilaSeo\Statamic\Fields\FieldMap;
use Throwable;

/**
 * One Statamic site whose language is switched per visitor (session or cookie)
 * on the SAME URL, with each language's content in twin handles on the entry
 * (`seo_title` / `seo_title_ar`).
 *
 * The locale is the application locale the site's own middleware set for this
 * request, mapped onto the configured locales ('ar_SA' and 'ar' both read as
 * `ar`). Statamic's site config is not consulted: on these projects it holds a
 * single site whatever the visitor chose.
 *
 * There are never alternates. Every language lives at the same address, so an
 * hreflang pair would point a crawler at one URL twice; search engines index
 * whichever language they are served, which is the honest limit of this setup.
 */
final class SessionLocaleStrategy implements LocaleStrategy
{
    /**
     * @param list<string> $locales configured locale keys, the first being the default
     */
    public function __construct(private readonly array $locales = [])
    {
    }

    public function name(): string
    {
        return 'session';
    }

    public function current(): string
    {
        try {
            $app = strtolower(str_replace('_', '-', (string) app()->getLocale()));
        } catch (Throwable) {
            $app = '';
        }

        if ($this->locales === []) {
            return $app !== '' ? $app : 'en';
        }

        foreach ([$app, explode('-', $app)[0]] as $candidate) {
            foreach ($this->locales as $locale) {
                if (strtolower($locale) === $candidate) {
                    return $locale;
                }
            }
        }

        return $this->locales[0];
    }

    /**
     * @return list<string>
     */
    public function locales(): array
    {
        return $this->locales !== [] ? $this->locales : [$this->current()];
    }

    /**
     * @return list<array{hreflang: string, url: string}>
     */
    public function alternatesFor(object $entry, FieldMap $map): array
    {
        return [];
    }
}
