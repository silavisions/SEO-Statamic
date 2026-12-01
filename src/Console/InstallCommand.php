<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Console;

use Illuminate\Console\Command;
use SilaSeo\Statamic\Settings\SettingsGlobal;
use Statamic\Facades\Blueprint;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Symfony\Component\Yaml\Yaml;

/**
 * php artisan silaseo:install
 *
 * Creates what a site needs to be managed by SilaSEO and is safe to re-run:
 * the `seo_settings` global (every site, inheriting from the default one) and its
 * blueprint, which only imports the package's settings fieldsets so new settings
 * arrive with `composer update`. An existing blueprint is never overwritten unless
 * --force is passed (the old one is kept as a backup).
 */
final class InstallCommand extends Command
{
    protected $signature = 'silaseo:install {--force : Replace an existing seo_settings blueprint with the package one (keeps a backup)}';

    protected $description = 'Create the SEO Settings global and its blueprint for SilaSEO';

    public function handle(): int
    {
        $this->installGlobal();
        $this->installBlueprint();

        $this->newLine();
        $this->line('Next steps:');
        $this->line('  1. Add the SEO fields to each public collection blueprint:   - import: \'silaseo::seo\'');
        $this->line('  2. Render the head in your layout:  @seoHead  (Blade)  or  {{ seo }}  (Antlers)');
        $this->line('  3. Check the setup:                 php artisan silaseo:doctor');

        return self::SUCCESS;
    }

    private function installGlobal(): void
    {
        if (GlobalSet::find(SettingsGlobal::HANDLE)) {
            $this->line('<info>✓</info> seo_settings global already exists');

            return;
        }

        $default = Site::default()->handle();
        $others = Site::all()->keys()->reject(fn ($handle) => $handle === $default)->values()->all();

        $set = GlobalSet::make(SettingsGlobal::HANDLE)->title('SEO Settings');

        if (method_exists($set, 'addLocalization')) {
            // Statamic 4 / 5: localizations live on the set and are saved with it.
            $origin = $set->makeLocalization($default);
            $set->addLocalization($origin);
            foreach ($others as $site) {
                $set->addLocalization($set->makeLocalization($site)->origin($origin));
            }
            $set->save();
        } else {
            // Statamic 6: the set declares its sites; each localization is saved on its own.
            $set->sites([$default => null, ...array_fill_keys($others, $default)]);
            $set->save();
            foreach ([$default, ...$others] as $site) {
                $set->in($site)?->save();
            }
        }

        $this->line('<info>✓</info> created the seo_settings global' . ($others ? ' (sites: ' . implode(', ', [$default, ...$others]) . ')' : ''));
    }

    private function installBlueprint(): void
    {
        $stub = Yaml::parseFile(dirname(__DIR__, 2) . '/resources/stubs/seo_settings.yaml');
        $existing = Blueprint::find('globals.' . SettingsGlobal::HANDLE);

        if ($existing && ! $this->option('force')) {
            $missing = array_diff(self::packageHandles(), $existing->fields()->all()->keys()->all());

            if ($missing === []) {
                $this->line('<info>✓</info> seo_settings blueprint already has every package setting');
            } else {
                $this->warn('! seo_settings blueprint exists but is missing: ' . implode(', ', $missing));
                $this->line('  Re-run with --force to replace it with the package blueprint (a backup is kept).');
            }

            return;
        }

        if ($existing) {
            $backup = Blueprint::make(SettingsGlobal::HANDLE . '_backup_' . date('Ymd_His'))
                ->setNamespace('globals')
                ->setContents($existing->contents());
            $backup->save();
            $this->line('<comment>•</comment> kept the old blueprint as globals/' . $backup->handle() . '.yaml');
        }

        Blueprint::make(SettingsGlobal::HANDLE)->setNamespace('globals')->setContents($stub)->save();

        $this->line('<info>✓</info> wrote the seo_settings blueprint (imports silaseo::settings_*)');
    }

    /**
     * Every handle the package reads from the settings global.
     *
     * @return list<string>
     */
    public static function packageHandles(): array
    {
        $handles = [];
        foreach (glob(dirname(__DIR__, 2) . '/resources/fieldsets/settings_*.yaml') ?: [] as $file) {
            foreach ((array) (Yaml::parseFile($file)['fields'] ?? []) as $field) {
                if (isset($field['handle'])) {
                    $handles[] = (string) $field['handle'];
                }
            }
        }

        return $handles;
    }
}
