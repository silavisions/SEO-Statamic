<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Console;

use Illuminate\Console\Command;
use SilaSeo\Statamic\Redirects\GlobalRedirectStore;
use SilaSeo\Statamic\Redirects\RedirectCsv;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Throwable;

/**
 * php artisan silaseo:import-redirects --global=redirect --config=seo_legacy_slugs ...
 *
 * Moves a site's own redirects into SEO Settings > Redirects, where the package
 * serves them. Sources, any combination:
 *
 *  --global=HANDLE      a global whose replicator / grid rows carry old_url/new_url
 *                       (or from/to), with optional redirect_type/status, match
 *                       and enabled -- the `redirect` global every site has.
 *  --gone=HANDLE.FIELD  URL(s) in a global field to answer 410 Gone.
 *  --config=KEY         a config array of old => new paths.
 *  --csv=PATH           from,to,status[,match,enabled].
 *
 * Rules are merged by their `from` path, so running it twice changes nothing.
 * A row marked disabled stays disabled unless --enable-disabled is given (for a
 * site whose old code ignored the flag and applied them anyway).
 */
final class ImportRedirectsCommand extends Command
{
    protected $signature = 'silaseo:import-redirects
        {--global=* : Global handle holding redirect rows}
        {--gone=* : GLOBAL.FIELD holding URL(s) that are gone (410)}
        {--config=* : Config key of an old => new array}
        {--csv= : CSV file path}
        {--enable-disabled : Import rows marked disabled as enabled}
        {--dry-run : Show what would be imported without saving}';

    protected $description = 'Import a site\'s existing redirects into SEO Settings > Redirects';

    private const FROM = ['old_url', 'from', 'source', 'old'];

    private const TO = ['new_url', 'to', 'target', 'destination', 'new'];

    private const STATUS = ['redirect_type', 'status', 'code', 'status_code'];

    public function handle(): int
    {
        $rows = [];

        foreach ((array) $this->option('global') as $handle) {
            $rows = [...$rows, ...$this->fromGlobal((string) $handle)];
        }

        foreach ((array) $this->option('gone') as $source) {
            $rows = [...$rows, ...$this->goneFromGlobal((string) $source)];
        }

        foreach ((array) $this->option('config') as $key) {
            $rows = [...$rows, ...$this->fromConfig((string) $key)];
        }

        if (is_string($csv = $this->option('csv')) && $csv !== '') {
            if (! is_readable($csv)) {
                $this->error("Cannot read {$csv}");

                return self::FAILURE;
            }
            $rows = [...$rows, ...(new RedirectCsv())->import((string) file_get_contents($csv))];
        }

        if ($rows === []) {
            $this->warn('Nothing to import. Give --global, --gone, --config or --csv.');

            return self::SUCCESS;
        }

        $disabled = count(array_filter($rows, static fn (array $r): bool => ($r['enabled'] ?? true) === false));

        $this->table(['from', 'to', 'status', 'match', 'enabled'], array_map(static fn (array $r): array => [
            $r['from'], $r['to'] !== '' ? $r['to'] : '—', $r['status'], $r['match'] ?? 'exact', ($r['enabled'] ?? true) ? 'yes' : 'no',
        ], $rows));

        if ($this->option('dry-run')) {
            $this->info(count($rows) . ' rule(s) found; nothing saved (--dry-run).');

            return self::SUCCESS;
        }

        try {
            $added = (new GlobalRedirectStore())->merge($rows);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf('Imported %d rule(s): %d new, %d updated.', count($rows), $added, count($rows) - $added));

        if ($disabled > 0) {
            $this->warn("{$disabled} rule(s) are disabled. If the old site applied them anyway, re-run with --enable-disabled.");
        }

        return self::SUCCESS;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function fromGlobal(string $handle): array
    {
        $rows = [];

        foreach ($this->globalValues($handle) as $value) {
            if (! is_array($value)) {
                continue;
            }

            // A replicator / grid field is a list of rows; take every list of arrays.
            $list = array_is_list($value) ? $value : [$value];

            foreach ($list as $row) {
                if (is_array($row) && ($rule = $this->rule($row)) !== null) {
                    $rows[] = $rule;
                }
            }
        }

        if ($rows === []) {
            $this->warn("No redirect rows found in the [{$handle}] global.");
        }

        return $rows;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function goneFromGlobal(string $source): array
    {
        [$handle, $field] = array_pad(explode('.', $source, 2), 2, '');
        $value = $this->globalValues($handle)[$field] ?? null;
        $rows = [];

        // A single URL, a list of URLs, or grid rows ({url: ..., enabled: ...}),
        // e.g. elnokhba's "Spam URLs" global.
        foreach (is_array($value) ? $value : [$value] as $url) {
            if (is_array($url)) {
                if (array_key_exists('enabled', $url) && $url['enabled'] === false) {
                    continue;
                }
                $url = $url['url'] ?? self::first($url, self::FROM);
            }

            if (is_string($url) && trim($url) !== '') {
                // A full URL of this site is matched by its path.
                $path = preg_match('#^https?://#i', trim($url)) ? (string) parse_url(trim($url), PHP_URL_PATH) : $url;

                if (trim($path, '/') !== '') {
                    $rows[] = ['from' => self::path($path), 'to' => '', 'status' => 410];
                }
            }
        }

        return $rows;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function fromConfig(string $key): array
    {
        $rows = [];

        foreach ((array) config($key, []) as $from => $to) {
            if (is_string($from) && is_string($to) && trim($from) !== '' && trim($to) !== '') {
                $rows[] = ['from' => self::path($from), 'to' => self::path($to), 'status' => 301];
            }
        }

        if ($rows === []) {
            $this->warn("No old => new pairs in config [{$key}].");
        }

        return $rows;
    }

    /**
     * @param array<string,mixed> $row
     *
     * @return array<string,mixed>|null
     */
    private function rule(array $row): ?array
    {
        $from = self::first($row, self::FROM);

        if ($from === null) {
            return null;
        }

        $status = (int) (self::first($row, self::STATUS) ?? 301);
        $status = in_array($status, [301, 302, 307, 308, 410], true) ? $status : 301;
        $to = self::first($row, self::TO) ?? '';

        if ($to === '' && $status !== 410) {
            return null;
        }

        $rule = ['from' => self::path($from), 'to' => $to === '' ? '' : self::path($to), 'status' => $status];

        if (self::first($row, ['match']) === 'prefix') {
            $rule['match'] = 'prefix';
        }

        if (array_key_exists('enabled', $row) && ! $row['enabled'] && ! $this->option('enable-disabled')) {
            $rule['enabled'] = false;
        }

        return $rule;
    }

    /**
     * @return array<string,mixed>
     */
    private function globalValues(string $handle): array
    {
        try {
            $set = GlobalSet::find($handle);
            $localized = $set?->in(Site::default()->handle());

            return $localized ? $localized->data()->all() : [];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param array<string,mixed> $row
     * @param list<string>        $keys
     */
    private static function first(array $row, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $row[$key] ?? null;

            if ((is_string($value) || is_int($value)) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return null;
    }

    /**
     * Old rules were often typed without the leading slash ("kids-pro-camp").
     */
    private static function path(string $url): string
    {
        $url = trim($url);

        return preg_match('#^https?://#i', $url) ? $url : '/' . ltrim($url, '/');
    }
}
