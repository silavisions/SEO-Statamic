<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Redirects;

use SilaSeo\Statamic\Settings\SettingsGlobal;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Throwable;

/**
 * Reads redirect rules and the robots.txt body from the `seo_settings` Statamic
 * global (flat-file, CP-editable via the grid field). Statamic's Stache caches
 * the global, so no extra caching is needed here.
 */
final class GlobalRedirectStore
{
    /**
     * @return array{to: string|null, status: int}|null
     */
    public function find(string $path): ?array
    {
        $needle = $this->normalize($path);

        foreach ($this->rows() as $row) {
            $from = is_string($row['from'] ?? null) ? $row['from'] : '';

            if ($from !== '' && $this->normalize($from) === $needle) {
                return [
                    'to' => is_string($row['to'] ?? null) ? $row['to'] : null,
                    'status' => (int) ($row['status'] ?? 301),
                ];
            }
        }

        return null;
    }

    public function robotsTxt(): ?string
    {
        $value = $this->global()['robots_txt'] ?? null;

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * All redirect rules, normalized.
     *
     * @return list<array{from: string, to: string, status: int}>
     */
    public function all(): array
    {
        $rows = [];

        foreach ($this->rows() as $row) {
            $from = is_string($row['from'] ?? null) ? trim($row['from']) : '';

            if ($from === '') {
                continue;
            }

            $rows[] = array_filter([
                'from' => $from,
                'to' => is_string($row['to'] ?? null) ? trim($row['to']) : '',
                'status' => (int) ($row['status'] ?? 301),
                // Optional per-rule settings, passed through to the resolver.
                'match' => is_string($row['match'] ?? null) ? $row['match'] : null,
                'enabled' => array_key_exists('enabled', $row) ? (bool) $row['enabled'] : null,
            ], static fn ($v): bool => $v !== null);
        }

        return $rows;
    }

    /**
     * Merge incoming rules into the stored set, keyed by normalized `from` so a
     * re-import updates rather than duplicates. Returns the number of new rules.
     *
     * @param list<array{from: string, to: string, status: int}> $incoming
     */
    public function merge(array $incoming): int
    {
        $byKey = [];

        foreach ($this->all() as $row) {
            $byKey[$this->normalize($row['from'])] = $row;
        }

        $added = 0;

        foreach ($incoming as $row) {
            $key = $this->normalize($row['from']);

            if (! isset($byKey[$key])) {
                $added++;
            }

            // An import row without match/enabled keeps the stored rule's values.
            $byKey[$key] = [...($byKey[$key] ?? []), ...$row];
        }

        $this->save(array_values($byKey));

        return $added;
    }

    /**
     * Record pages that moved (old path => new path) as 301s, keeping the set
     * clean: rules that pointed at an old path now point at its new one (no
     * chains), and a rule redirecting AWAY from a new path is dropped -- it would
     * otherwise hijack the page that now lives there (renaming a page back).
     *
     * @param array<string, string> $moves
     */
    public function moved(array $moves): void
    {
        $rows = $this->all();

        foreach ($moves as $from => $to) {
            $fromKey = $this->normalize((string) parse_url($from, PHP_URL_PATH));
            $toKey = $this->normalize((string) parse_url($to, PHP_URL_PATH));

            if ($fromKey === $toKey) {
                continue;
            }

            $rows = array_values(array_filter($rows, fn (array $row): bool => ! in_array($this->normalize($row['from']), [$toKey, $fromKey], true)));

            foreach ($rows as $i => $row) {
                if (($row['match'] ?? 'exact') !== 'prefix' && $row['to'] !== '' && $this->normalize((string) parse_url($row['to'], PHP_URL_PATH)) === $fromKey) {
                    $rows[$i]['to'] = $to;
                }
            }

            $rows[] = ['from' => $from, 'to' => $to, 'status' => 301];
        }

        $this->save($rows);
    }

    /**
     * @param list<array{from: string, to: string, status: int, match?: string, enabled?: bool}> $rows
     */
    public function save(array $rows): void
    {
        $set = GlobalSet::find(SettingsGlobal::HANDLE);

        if ($set === null) {
            // Without the global there is nowhere to persist; say so instead of
            // pretending the save worked. `php artisan silaseo:install` creates it.
            throw new \RuntimeException('The seo_settings global is missing. Run: php artisan silaseo:install');
        }

        try {
            // match/enabled are written only when they differ from the defaults,
            // so a plain rule stays a plain from/to/status row.
            $grid = array_map(static fn (array $row): array => array_filter([
                'from' => $row['from'],
                'to' => $row['to'],
                'status' => (string) $row['status'],
                'match' => ($row['match'] ?? 'exact') === 'prefix' ? 'prefix' : null,
                'enabled' => array_key_exists('enabled', $row) && ! $row['enabled'] ? false : null,
            ], static fn ($v): bool => $v !== null), $rows);

            $localized = $set->in(Site::default()->handle());
            $localized->set('redirects', $grid);
            $localized->save();
        } catch (Throwable) {
            // Persisting is best-effort; surface no fatal error to the CP.
        }
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function rows(): array
    {
        $redirects = $this->global()['redirects'] ?? null;

        return is_array($redirects) ? array_values(array_filter($redirects, 'is_array')) : [];
    }

    /**
     * @return array<string,mixed>
     */
    /**
     * Redirects belong to the whole domain, not to a language: they are saved on
     * the default site (save()), so they are read from it too. Reading the current
     * site's settings left every other site of a multisite without them whenever
     * its localization does not inherit from the default one.
     */
    private function global(): array
    {
        try {
            $localized = GlobalSet::find(SettingsGlobal::HANDLE)?->in(Site::default()->handle());

            return $localized ? (array) $localized->values()->all() : [];
        } catch (Throwable) {
            return SettingsGlobal::values();
        }
    }

    private function normalize(string $path): string
    {
        return '/' . trim($path, '/');
    }
}