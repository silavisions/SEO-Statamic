<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Console;

use Illuminate\Console\Command;
use SilaSeo\Statamic\Fields\FieldMap;
use SilaSeo\Statamic\Settings\SettingsGlobal;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\GlobalSet;
use Throwable;

/**
 * php artisan silaseo:doctor
 *
 * Read-only health check of how completely a site is managed by SilaSEO. Every
 * line is something seen on a real site in the fleet: a missing settings global
 * (CP redirects silently not saved), a frozen fieldset copy, collections with no
 * SEO fields, static files shadowing the package routes, layouts that never
 * render the head. Exits 1 when an error is found, so it can gate a deploy.
 */
final class DoctorCommand extends Command
{
    protected $signature = 'silaseo:doctor';

    protected $description = 'Check how completely this site is managed by SilaSEO';

    private int $errors = 0;

    private int $warnings = 0;

    public function handle(FieldMap $map): int
    {
        $this->line('<options=bold>SilaSEO doctor</>  profile: ' . config('silaseo.statamic.profile', 'native') . ', locale strategy: ' . $map->localeStrategy());
        $this->newLine();

        $this->checkSettingsGlobal();
        $this->checkFieldsetSource();
        $this->checkCollections($map);
        $this->checkAssetContainers();
        $this->checkHeadRendering();
        $this->checkShadowedRoutes();
        $this->checkFeatures();

        $this->newLine();
        $this->line(sprintf('%d error(s), %d warning(s).', $this->errors, $this->warnings));

        return $this->errors > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function checkSettingsGlobal(): void
    {
        if (! SettingsGlobal::exists()) {
            $this->error('seo_settings global is missing: CP redirects, robots.txt, verification and Organization cannot be managed. Run: php artisan silaseo:install');

            return;
        }
        $this->ok('seo_settings global exists');

        $blueprint = GlobalSet::find(SettingsGlobal::HANDLE)?->blueprint();
        $have = $blueprint ? $blueprint->fields()->all()->keys()->all() : [];
        $missing = array_diff(InstallCommand::packageHandles(), $have);

        $missing === []
            ? $this->ok('seo_settings blueprint has every package setting')
            : $this->warn('seo_settings blueprint is missing: ' . implode(', ', $missing) . ' (php artisan silaseo:install --force)');
    }

    private function checkFieldsetSource(): void
    {
        if (is_file(resource_path('fieldsets/seo.yaml'))) {
            $this->warn('resources/fieldsets/seo.yaml is a published copy: package updates to the SEO fields never reach it. Import silaseo::seo instead and delete the copy.');
        }
    }

    private function checkCollections(FieldMap $map): void
    {
        $required = array_merge($map->handles('title'), $map->handles('description'));

        foreach (Collection::all() as $collection) {
            if (! $collection->route(\Statamic\Facades\Site::default()->handle())) {
                continue; // no public URL, no SEO needed
            }

            foreach ($collection->entryBlueprints() as $blueprint) {
                $handles = $blueprint->fields()->all()->keys()->all();
                $label = $collection->handle() . '/' . $blueprint->handle();

                if ($required !== [] && array_intersect($required, $handles) === []) {
                    $this->warn("{$label}: no SEO fields (add  - import: 'silaseo::seo')");

                    continue;
                }

                $imports = $this->imports($blueprint->contents());
                if (in_array('seo', $imports, true)) {
                    $this->warn("{$label}: imports the published copy 'seo'; switch to 'silaseo::seo'");
                } else {
                    $this->ok("{$label}: SEO fields present");
                }
            }
        }
    }

    private function checkAssetContainers(): void
    {
        try {
            $containers = \Statamic\Facades\AssetContainer::all();
        } catch (Throwable) {
            return;
        }

        $configured = config('silaseo.statamic.asset_container');

        if (count($containers) > 1) {
            if (! is_string($configured) || $configured === '') {
                $this->error('several asset containers and no silaseo.statamic.asset_container: pages with an SEO image field fail to render');
            } elseif ($containers->first(static fn ($c) => $c->handle() === $configured) === null) {
                $this->error("silaseo.statamic.asset_container '{$configured}' is not an asset container");
            } else {
                $this->ok("SEO image fields use the '{$configured}' container");
            }
        }

        foreach ($containers as $container) {
            $fields = $container->blueprint()->fields()->all();

            $fields->has('decorative')
                ? $this->ok("assets/{$container->handle()}: images can be marked decorative")
                : $this->warn("assets/{$container->handle()}: no Decorative switch (replace its alt field with  - import: 'silaseo::asset')");
        }
    }

    private function checkHeadRendering(): void
    {
        $views = resource_path('views');
        if (! is_dir($views)) {
            return;
        }

        $uses = 0;
        $ownHeads = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($views, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $name = $file->getFilename();
            if (! str_ends_with($name, '.blade.php') && ! str_ends_with($name, '.antlers.html')) {
                continue;
            }
            $path = $file->getPathname();
            if (str_contains($path, DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR) || str_contains($path, DIRECTORY_SEPARATOR . 'emails' . DIRECTORY_SEPARATOR)) {
                continue;
            }
            $source = (string) file_get_contents($path);
            // The directive, the component, the Antlers tag, or MetaService's
            // headTag()/head() called directly (a layout that prints the tracking
            // scripts elsewhere uses head()).
            if (preg_match('/@seoHead|<x-seo-head|\{\{\s*seo(:head)?\s*\}\}|->headTag\(\)/', $source)
                || (preg_match('/->head\(\)/', $source) && preg_match('/MetaService|seo\(\)/', $source))) {
                $uses++;
            } elseif (preg_match('/<head[\s>]/i', $source) && preg_match('/<title|rel=["\']canonical|name=["\']description/i', $source)) {
                $ownHeads[] = ltrim(str_replace($views, '', $path), '\\/');
            }
        }

        if ((bool) config('silaseo.headless', false)) {
            $this->ok('headless: the frontend renders the head from GraphQL');
        } else {
            $uses > 0
                ? $this->ok("the SEO head is rendered in {$uses} view(s)")
                : $this->error('no view renders the SEO head (@seoHead / <x-seo-head /> / {{ seo }})');
        }

        foreach ($ownHeads as $view) {
            $this->warn("{$view}: builds its own <head> with SEO tags, bypassing the package");
        }
    }

    private function checkShadowedRoutes(): void
    {
        foreach (['robots.txt' => 'robots.txt from the SEO Settings', 'sitemap.xml' => 'the package sitemap'] as $file => $what) {
            if (is_file(public_path($file))) {
                $this->warn("public/{$file} exists: the web server serves it instead of {$what}");
            }
        }
    }

    private function checkFeatures(): void
    {
        config('silaseo.sitemap.enabled')
            ? $this->ok('sitemap route /sitemap.xml is on')
            : $this->warn("sitemap route is off (config silaseo.sitemap.enabled)");

        $values = SettingsGlobal::values();
        ($values['org_name'] ?? null) || config('silaseo.organization.name')
            ? $this->ok('Organization structured data is configured')
            : $this->warn('no Organization name (SEO Settings > Organization)');
    }

    /**
     * @param array<mixed> $contents
     *
     * @return list<string>
     */
    private function imports(array $contents): array
    {
        $found = [];
        array_walk_recursive($contents, static function ($value, $key) use (&$found): void {
            if ($key === 'import' && is_string($value)) {
                $found[] = $value;
            }
        });

        return $found;
    }

    private function ok(string $message): void
    {
        $this->line("<info>✓</info> {$message}");
    }

    public function warn($string, $verbosity = null): void
    {
        $this->warnings++;
        $this->line("<comment>!</comment> {$string}");
    }

    public function error($string, $verbosity = null): void
    {
        $this->errors++;
        $this->line("<error>✗</error> {$string}");
    }
}
