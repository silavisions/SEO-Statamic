<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use SilaSeo\Statamic\Fields\SeoTab;
use SilaSeo\Statamic\Migration\FieldMigration;
use Statamic\Facades\Entry;
use Throwable;

/**
 * php artisan silaseo:migrate-fields [--from=PROFILE] [--to=native] [--drop=KEY]... [--apply]
 * php artisan silaseo:migrate-fields --restore=STAMP
 *
 * Moves entry content from a project's own SEO handles (the `fields` of a
 * profile, its `meta_tags`-style legacy field) to the package's handles, in
 * every collection that has pages (the ones with the SEO tab).
 *
 *  - A dry run by default: it prints what it would do and writes nothing.
 *  - --apply copies every entry file it changes to
 *    storage/app/silaseo/migrations/STAMP first; --restore=STAMP puts them back.
 *  - A filled target is never overwritten; the entry is reported instead.
 *  - An entry is changed only when its head reads the same before and after
 *    (see FieldMigration); otherwise it is reported and left alone.
 *  - Running it again finds nothing left to move.
 *
 * Run it where editors edit (the live server), right after deploying the
 * profile and templates that read the new handles.
 */
final class MigrateFieldsCommand extends Command
{
    protected $signature = 'silaseo:migrate-fields
        {--from= : Profile the content was written for (default: the active profile)}
        {--to=native : Profile whose handles the content moves to}
        {--drop=* : A stray top-level key to delete from every entry}
        {--collection=* : Only these collections}
        {--apply : Write the changes (after a backup)}
        {--restore= : Put back the entry files of an earlier --apply}';

    protected $description = 'Move entry SEO content from a site\'s own field names to the package\'s';

    private const NATIVE = [
        'title' => 'seo_title',
        'description' => 'seo_description',
        'image' => 'seo_image',
        'canonical' => 'seo_canonical',
        'robots' => 'seo_noindex',
        'nofollow' => 'seo_nofollow',
        'focus_keyword' => 'seo_focus_keyword',
        'content' => null,
        'schema_type' => 'seo_schema_type',
        'schema_json' => 'seo_schema_json',
    ];

    public function handle(): int
    {
        if (is_string($this->option('restore')) && $this->option('restore') !== '') {
            return $this->restore($this->option('restore'));
        }

        $profiles = (array) config('silaseo.statamic.profiles', []);
        $fromName = (string) ($this->option('from') ?: config('silaseo.statamic.profile', 'native'));
        $toName = (string) $this->option('to');

        if (! is_array($profiles[$fromName] ?? null)) {
            $this->error("No profile named '{$fromName}' in config/silaseo.php.");

            return self::FAILURE;
        }

        $toFields = is_array($profiles[$toName]['fields'] ?? null)
            ? $profiles[$toName]['fields']
            : ($toName === 'native' ? self::NATIVE : null);

        if ($toFields === null) {
            $this->error("No profile named '{$toName}' in config/silaseo.php.");

            return self::FAILURE;
        }

        $drop = array_values(array_filter(array_map('strval', (array) $this->option('drop'))));
        $migration = new FieldMigration($profiles[$fromName], $toFields, $drop);

        $this->line("From profile <info>{$fromName}</info> to <info>{$toName}</info>.");

        if (! $migration->hasWork()) {
            $this->info('Nothing to migrate: the profile already uses these handles and has no legacy meta field.');

            return self::SUCCESS;
        }

        $this->plan($migration, $drop);

        $apply = (bool) $this->option('apply');
        $collections = array_values(array_filter(array_map('strval', (array) $this->option('collection'))));
        $results = [];
        $hasPages = [];

        foreach (Entry::all() as $entry) {
            $collection = (string) $entry->collectionHandle();

            if ($collections !== [] && ! in_array($collection, $collections, true)) {
                continue;
            }

            // Only collections with pages: elsewhere `description` is content.
            if (! ($hasPages[$collection] ??= SeoTab::collectionHasPages($collection))) {
                continue;
            }

            $result = $migration->migrate($entry->data()->all());
            $results[] = ['entry' => $entry, 'collection' => $collection, 'result' => $result];
        }

        $this->summary($results);
        $this->details($results);

        $pending = array_values(array_filter($results, static fn (array $r): bool => $r['result']['status'] === 'migrate'));

        if (! $apply) {
            $this->newLine();
            $this->comment('Dry run: nothing was written. Add --apply to migrate ' . count($pending) . ' entries (a backup is taken first).');

            return self::SUCCESS;
        }

        if ($pending === []) {
            $this->info('Nothing to write.');

            return self::SUCCESS;
        }

        return $this->write($pending, $fromName, $toName, $migration);
    }

    /**
     * @param list<string> $drop
     */
    private function plan(FieldMigration $migration, array $drop): void
    {
        $this->newLine();
        $this->line('<comment>Moves</comment>');

        foreach ($migration->moves() as $move) {
            $this->line("  {$move['from']} -> {$move['to']}");
        }

        if ($migration->moves() === []) {
            $this->line('  (none)');
        }

        if ($migration->legacyHandle() !== null) {
            $this->line("<comment>Legacy field</comment> {$migration->legacyHandle()}: JSON-LD -> schema field, description -> description field (if empty), robots -> toggles, keywords and copies of rendered tags dropped, anything else kept.");
        }

        if ($drop !== []) {
            $this->line('<comment>Removed keys</comment> ' . implode(', ', $drop));
        }

        $this->newLine();
        $this->line('<comment>Profile to run afterwards</comment> (fields / suffixable):');
        $after = $migration->afterProfile();
        $this->line('  fields: ' . json_encode($after['fields'] ?? [], JSON_UNESCAPED_SLASHES));

        if (isset($after['suffixable'])) {
            $this->line('  suffixable: ' . json_encode($after['suffixable']));
        }
    }

    /**
     * @param list<array{entry: mixed, collection: string, result: array{status: string, data: array<string, mixed>, notes: list<string>, problems: list<string>}}> $results
     */
    private function summary(array $results): void
    {
        $rows = [];

        foreach ($results as $r) {
            $row = &$rows[$r['collection']];
            $row ??= ['collection' => $r['collection'], 'entries' => 0, 'migrate' => 0, 'unchanged' => 0, 'skipped' => 0];
            $row['entries']++;
            $row[$r['result']['status']]++;
            unset($row);
        }

        ksort($rows);
        $this->newLine();
        $this->table(['Collection', 'Entries', 'To migrate', 'Unchanged', 'Skipped'], array_values($rows));
    }

    /**
     * Every skipped entry and every entry that needs a person's look, with the
     * reasons; with -v, every change too.
     *
     * @param list<array{entry: mixed, collection: string, result: array{status: string, data: array<string, mixed>, notes: list<string>, problems: list<string>, attention: list<string>}}> $results
     */
    private function details(array $results): void
    {
        foreach ($results as $r) {
            $status = $r['result']['status'];
            $attention = $r['result']['attention'];

            if ($attention === [] && ($status === 'unchanged' || ($status === 'migrate' && ! $this->output->isVerbose()))) {
                continue;
            }

            $this->newLine();
            $label = match (true) {
                $status === 'skipped' => '<error> SKIPPED </error>',
                $attention !== [] => '<comment>NEEDS A LOOK</comment>' . ($status === 'migrate' ? ' (migrate)' : ''),
                default => '<info>migrate</info>',
            };
            $this->line("{$label} {$r['collection']}/{$this->slug($r['entry'])} ({$r['entry']->id()})");

            foreach ($r['result']['problems'] as $problem) {
                $this->line("  ! {$problem}");
            }

            foreach ($attention as $item) {
                $this->line("  ? {$item}");
            }

            if ($status === 'migrate' && $this->output->isVerbose()) {
                foreach ($r['result']['notes'] as $note) {
                    $this->line("  - {$note}");
                }
            }
        }
    }

    /**
     * @param list<array{entry: mixed, collection: string, result: array{status: string, data: array<string, mixed>, notes: list<string>, problems: list<string>}}> $pending
     */
    private function write(array $pending, string $fromName, string $toName, FieldMigration $migration): int
    {
        $stamp = date('Ymd-His');
        $dir = storage_path('app/silaseo/migrations/' . $stamp);
        $base = rtrim(str_replace('\\', '/', base_path()), '/') . '/';
        $files = [];

        // Back up every file first: nothing is written unless all copies succeed.
        foreach ($pending as $p) {
            $path = (string) $p['entry']->path();
            $normal = str_replace('\\', '/', $path);

            if (! is_file($path) || ! str_starts_with($normal, $base)) {
                $this->error("Cannot back up {$path}; nothing was written.");

                return self::FAILURE;
            }

            $relative = substr($normal, strlen($base));
            $copy = $dir . '/files/' . $relative;

            if (! is_dir(dirname($copy)) && ! mkdir(dirname($copy), 0775, true) && ! is_dir(dirname($copy))) {
                $this->error("Cannot create {$copy}; nothing was written.");

                return self::FAILURE;
            }

            if (! copy($path, $copy)) {
                $this->error("Cannot copy {$path}; nothing was written.");

                return self::FAILURE;
            }

            $files[] = $relative;
        }

        file_put_contents($dir . '/manifest.json', (string) json_encode([
            'created' => date(DATE_ATOM),
            'from' => $fromName,
            'to' => $toName,
            'moves' => $migration->moves(),
            'files' => $files,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $written = 0;

        foreach ($pending as $p) {
            try {
                $p['entry']->data($p['result']['data']);
                $p['entry']->saveQuietly();
                $written++;
            } catch (Throwable $e) {
                $this->error("Failed to save {$p['entry']->id()}: {$e->getMessage()}");
            }
        }

        $this->newLine();
        $this->info("Migrated {$written} of " . count($pending) . ' entries.');
        $this->line("Backup: {$dir}");
        $this->line("Undo:   php artisan silaseo:migrate-fields --restore={$stamp}");

        return $written === count($pending) ? self::SUCCESS : self::FAILURE;
    }

    private function restore(string $stamp): int
    {
        $dir = storage_path('app/silaseo/migrations/' . basename($stamp));
        $manifest = json_decode((string) @file_get_contents($dir . '/manifest.json'), true);

        if (! is_array($manifest) || ! is_array($manifest['files'] ?? null)) {
            $this->error("No backup '{$stamp}'. Backups:");

            foreach (glob(storage_path('app/silaseo/migrations/*'), GLOB_ONLYDIR) ?: [] as $found) {
                $this->line('  ' . basename($found));
            }

            return self::FAILURE;
        }

        $restored = 0;

        foreach ($manifest['files'] as $relative) {
            $relative = (string) $relative;

            if (str_contains($relative, '..')) {
                continue;
            }

            $target = base_path($relative);

            if (! is_dir(dirname($target))) {
                mkdir(dirname($target), 0775, true);
            }

            if (copy($dir . '/files/' . $relative, $target)) {
                $restored++;
            } else {
                $this->error("Could not restore {$relative}");
            }
        }

        Artisan::call('statamic:stache:clear');

        $this->info("Restored {$restored} of " . count($manifest['files']) . ' entry files; the Stache was cleared.');

        return $restored === count($manifest['files']) ? self::SUCCESS : self::FAILURE;
    }

    private function slug(mixed $entry): string
    {
        try {
            return (string) ($entry->slug() ?? $entry->id());
        } catch (Throwable) {
            return (string) $entry->id();
        }
    }
}
