<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Fields;

use Statamic\Facades\AssetContainer;
use Statamic\Facades\Collection;
use Statamic\Facades\Fieldset;
use Statamic\Statamic;
use Symfony\Component\Yaml\Yaml;
use Throwable;
use WeakMap;

/**
 * Gives every collection that has pages on the site one "SEO" tab in the
 * Control Panel, without a line in the project's blueprints.
 *
 * As Statamic resolves an entry blueprint (EntryBlueprintFound), the project's
 * own SEO fields -- named by its field profile, so `description` on one site and
 * `seo_description` on another, with their language twins -- are taken from
 * wherever the blueprint keeps them (inline, the sidebar, an imported fieldset)
 * and put together in that tab. A field the profile maps but the blueprint lacks
 * is added from the package's fieldset under the project's own handle, and the
 * SEO Analysis panel is added where it is missing.
 *
 * Only the blueprint in memory changes: no file is written, and entry data is
 * stored by handle, so moving a field between tabs moves none of its content.
 * By default this runs on Control Panel requests only, so the front end, the
 * sitemap and GraphQL keep the blueprints exactly as the project wrote them.
 */
final class SeoTab
{
    public const TAB = 'seo';

    /**
     * Display order of the logical fields in the tab.
     */
    private const ORDER = [
        'focus_keyword',
        'title',
        'description',
        'image',
        'canonical',
        'robots',
        'nofollow',
        'schema_type',
        'schema_json',
    ];

    /**
     * The handle each logical field has in the package's own fieldset.
     */
    private const NATIVE = [
        'focus_keyword' => 'seo_focus_keyword',
        'title' => 'seo_title',
        'description' => 'seo_description',
        'image' => 'seo_image',
        'canonical' => 'seo_canonical',
        'robots' => 'seo_noindex',
        'nofollow' => 'seo_nofollow',
        'schema_type' => 'seo_schema_type',
        'schema_json' => 'seo_schema_json',
    ];

    private const REPORT = 'seo_report';

    /** @var WeakMap<object, true>|null */
    private static ?WeakMap $done = null;

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $packageFields = null;

    public function handle(object $event): void
    {
        $blueprint = $event->blueprint ?? null;

        if (! is_object($blueprint) || ! $this->enabled()) {
            return;
        }

        // Statamic hands the same blueprint instance to every entry of a request.
        self::$done ??= new WeakMap();

        if (isset(self::$done[$blueprint])) {
            return;
        }

        self::$done[$blueprint] = true;

        try {
            if (! $this->hasPages($blueprint)) {
                return;
            }

            $original = $blueprint->contents();
            $contents = $this->arrange($original, app(FieldMap::class));

            if ($contents === null) {
                return;
            }

            $blueprint->setContents($contents);

            try {
                // Resolving the fields throws on a duplicate handle or a broken import.
                $blueprint->fields()->all();
            } catch (Throwable) {
                $blueprint->setContents($original);
            }
        } catch (Throwable) {
            // A blueprint that cannot be arranged renders as the project wrote it.
        }
    }

    /**
     * The blueprint contents with the SEO fields gathered into the SEO tab, or
     * null when nothing would change.
     *
     * @param array<string, mixed> $contents
     *
     * @return array<string, mixed>|null
     */
    public function arrange(array $contents, FieldMap $map): ?array
    {
        $tabs = is_array($contents['tabs'] ?? null) ? $contents['tabs'] : [];

        if ($tabs === []) {
            return null;
        }

        $wanted = $this->wantedHandles($map);
        $found = [];
        $present = [];

        // Pull every SEO field out of the tabs, keeping its definition as written.
        foreach ($tabs as $tabHandle => $tab) {
            foreach ((array) ($tab['sections'] ?? []) as $s => $section) {
                $kept = [];

                foreach ((array) ($section['fields'] ?? []) as $entry) {
                    foreach ($this->expandIfNeeded($entry, $wanted) as $field) {
                        $handle = is_array($field) ? ($field['handle'] ?? null) : null;

                        if (is_string($handle)) {
                            $present[$handle] = true;
                        }

                        if (is_string($handle) && $this->isSeoHandle($handle, $wanted) && ! isset($found[$handle])) {
                            $found[$handle] = $field;

                            continue;
                        }

                        $kept[] = $field;
                    }
                }

                $tabs[$tabHandle]['sections'][$s]['fields'] = $kept;
            }
        }

        $fields = [];

        foreach (self::ORDER as $key) {
            $primary = $map->primary($key);

            if ($primary === null) {
                continue;
            }

            foreach ($this->handlesFor($key, $primary, $map) as $handle => $locale) {
                if (isset($found[$handle])) {
                    $fields[] = $found[$handle];
                    unset($found[$handle]);
                } elseif (! isset($present[$handle]) && ($config = $this->newField($key, $locale)) !== null) {
                    $fields[] = ['handle' => $handle, 'field' => $config];
                }
            }
        }

        // Hand-written meta from before structured fields, then the project's
        // other seo_* fields, in the order the blueprint had them.
        $legacy = $map->legacyMetaHandle();

        foreach ($legacy === null ? [] : $this->twins($legacy, $map) as $handle) {
            if (isset($found[$handle])) {
                $fields[] = $found[$handle];
                unset($found[$handle]);
            }
        }

        $report = $found[self::REPORT] ?? null;
        unset($found[self::REPORT]);

        foreach ($found as $field) {
            $fields[] = $field;
        }

        if ($report !== null) {
            $fields[] = $report;
        } elseif (! isset($present[self::REPORT]) && ($config = $this->newField('report', null)) !== null) {
            $fields[] = ['handle' => self::REPORT, 'field' => $config];
        }

        if ($fields === []) {
            return null;
        }

        $target = $this->seoTab($tabs);

        if ($target === null) {
            $target = self::TAB;
            $tabs[$target] = ['display' => 'SEO', 'sections' => [['fields' => []]]];
        }

        $sections = array_values((array) ($tabs[$target]['sections'] ?? []));
        $sections[0] ??= ['fields' => []];
        $sections[0]['fields'] = [...$fields, ...array_values((array) ($sections[0]['fields'] ?? []))];
        $tabs[$target]['sections'] = $sections;

        $contents['tabs'] = $this->withoutEmpty($tabs, $target);

        return $contents;
    }

    private function enabled(): bool
    {
        $setting = config('silaseo.statamic.cp_tab', true);

        if ($setting === 'always') {
            return true;
        }

        if (! filter_var($setting, FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }

        try {
            return Statamic::isCpRoute();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Collections whose entries are pages on the site: they have a route. Lists
     * of data shown inside other pages (quiz questions, ratings) get no SEO tab.
     */
    private function hasPages(object $blueprint): bool
    {
        $namespace = method_exists($blueprint, 'namespace') ? (string) $blueprint->namespace() : '';

        if (! str_starts_with($namespace, 'collections.')) {
            return false;
        }

        return self::collectionHasPages(substr($namespace, strlen('collections.')));
    }

    /**
     * Whether a collection has pages on the site (a route). Collections without
     * one hold data -- a quiz, a category -- whose fields are not SEO fields.
     */
    public static function collectionHasPages(string $handle): bool
    {
        $collection = Collection::findByHandle($handle);

        if ($collection === null) {
            return false;
        }

        foreach ($collection->routes() as $route) {
            if (is_string($route) && trim($route) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Every handle the profile names, with its language twins.
     *
     * @return array<string, true>
     */
    private function wantedHandles(FieldMap $map): array
    {
        $wanted = [self::REPORT => true];

        foreach (self::ORDER as $key) {
            if (($primary = $map->primary($key)) !== null) {
                foreach (array_keys($this->handlesFor($key, $primary, $map)) as $handle) {
                    $wanted[$handle] = true;
                }
            }
        }

        if (($legacy = $map->legacyMetaHandle()) !== null) {
            foreach ($this->twins($legacy, $map) as $handle) {
                $wanted[$handle] = true;
            }
        }

        return $wanted;
    }

    /**
     * @param array<string, true> $wanted
     */
    private function isSeoHandle(string $handle, array $wanted): bool
    {
        return isset($wanted[$handle]) || str_starts_with($handle, 'seo_');
    }

    /**
     * The handles of one logical field, each with the language it holds: the bare
     * handle, then its twins. null language on a project without twins.
     *
     * @return array<string, string|null>
     */
    private function handlesFor(string $key, string $primary, FieldMap $map): array
    {
        $suffixes = $map->suffixes();

        if (! $map->isSuffixable($key) || $suffixes === [] || $map->localeStrategy() === 'multisite') {
            return [$primary => null];
        }

        $bare = array_search('', $suffixes, true);
        $handles = [$primary => is_string($bare) ? $bare : null];

        foreach ($suffixes as $locale => $suffix) {
            if ($suffix !== '') {
                $handles[$primary . $suffix] = (string) $locale;
            }
        }

        return $handles;
    }

    /**
     * @return list<string>
     */
    private function twins(string $handle, FieldMap $map): array
    {
        $all = [$handle];

        foreach ($map->suffixes() as $suffix) {
            if ($suffix !== '') {
                $all[] = $handle . $suffix;
            }
        }

        return $all;
    }

    /**
     * An imported fieldset holding an SEO field is replaced by its fields, so
     * that field can move on its own. Any other entry is returned as it is.
     *
     * @param array<string, true> $wanted
     *
     * @return list<mixed>
     */
    private function expandIfNeeded(mixed $entry, array $wanted, int $depth = 0): array
    {
        if (! is_array($entry) || ! isset($entry['import']) || ! is_string($entry['import']) || $depth > 5) {
            return [$entry];
        }

        $fieldset = Fieldset::find($entry['import']);

        if ($fieldset === null) {
            return [$entry];
        }

        $prefix = is_string($entry['prefix'] ?? null) ? $entry['prefix'] : '';
        $expanded = [];
        $hasSeo = false;

        foreach ((array) ($fieldset->contents()['fields'] ?? []) as $field) {
            foreach ($this->expandIfNeeded($field, $wanted, $depth + 1) as $inner) {
                if (is_array($inner) && is_string($inner['handle'] ?? null)) {
                    $inner['handle'] = $prefix . $inner['handle'];
                    $hasSeo = $hasSeo || $this->isSeoHandle($inner['handle'], $wanted);
                } elseif (is_array($inner) && isset($inner['import']) && $prefix !== '') {
                    $inner['prefix'] = $prefix . ($inner['prefix'] ?? '');
                }

                $expanded[] = $inner;
            }
        }

        return $hasSeo ? $expanded : [$entry];
    }

    /**
     * @param array<string, mixed> $tabs
     */
    private function seoTab(array $tabs): ?string
    {
        foreach ($tabs as $handle => $tab) {
            $display = is_array($tab) && is_string($tab['display'] ?? null) ? $tab['display'] : '';

            if (strcasecmp((string) $handle, self::TAB) === 0 || strcasecmp(trim($display), 'SEO') === 0) {
                return (string) $handle;
            }
        }

        return null;
    }

    /**
     * Drops the sections and tabs that moving the SEO fields left empty.
     *
     * @param array<string, mixed> $tabs
     *
     * @return array<string, mixed>
     */
    private function withoutEmpty(array $tabs, string $target): array
    {
        foreach ($tabs as $handle => $tab) {
            $sections = array_values(array_filter(
                (array) ($tab['sections'] ?? []),
                static fn ($section): bool => ! empty($section['fields']),
            ));

            if ($sections === [] && $handle !== $target) {
                unset($tabs[$handle]);

                continue;
            }

            $tabs[$handle]['sections'] = $sections;
        }

        return $tabs;
    }

    /**
     * A field the project lacks, as the package's fieldset defines it, labelled
     * with its language on a project that keeps both languages in one entry.
     *
     * @return array<string, mixed>|null
     */
    private function newField(string $key, ?string $locale): ?array
    {
        $native = $key === 'report' ? self::REPORT : (self::NATIVE[$key] ?? null);
        $config = $native === null ? null : (self::packageFields()[$native] ?? null);

        if (! is_array($config)) {
            return null;
        }

        if (($config['type'] ?? null) === 'assets' && ! $this->assetsUsable($config)) {
            return null;
        }

        if ($locale !== null && is_string($config['display'] ?? null)) {
            $config['display'] .= ' (' . strtoupper($locale) . ')';
        }

        return $config;
    }

    /**
     * An image field needs an asset container. On a site with one, Statamic picks
     * it; on a site with several, only `silaseo.statamic.asset_container` can
     * name it, and without it the field would break the whole form.
     *
     * @param array<string, mixed> $config
     */
    private function assetsUsable(array &$config): bool
    {
        $container = config('silaseo.statamic.asset_container');

        if (is_string($container) && $container !== '') {
            $config['container'] = $container;

            return true;
        }

        try {
            return AssetContainer::all()->count() === 1;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function packageFields(): array
    {
        if (self::$packageFields !== null) {
            return self::$packageFields;
        }

        $fields = [];

        try {
            $yaml = Yaml::parseFile(__DIR__ . '/../../resources/fieldsets/seo.yaml');

            foreach ((array) ($yaml['fields'] ?? []) as $field) {
                if (is_string($field['handle'] ?? null) && is_array($field['field'] ?? null)) {
                    $fields[$field['handle']] = $field['field'];
                }
            }
        } catch (Throwable) {
            // No definitions: missing fields are simply not added.
        }

        return self::$packageFields = $fields;
    }
}
