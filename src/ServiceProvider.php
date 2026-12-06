<?php

declare(strict_types=1);

namespace SilaSeo\Statamic;

use Illuminate\Support\Facades\Event;
use SilaSeo\Laravel\MetaService;
use SilaSeo\Statamic\Fields\EntryValueReader;
use SilaSeo\Statamic\Fields\FieldMap;
use SilaSeo\Statamic\Fields\FieldResolver;
use SilaSeo\Statamic\Fields\ProfileFactory;
use SilaSeo\Statamic\Fields\ValueReader;
use SilaSeo\Statamic\Fieldtypes\SeoReport;
use SilaSeo\Statamic\Locale\LocaleStrategy;
use SilaSeo\Statamic\Gateway\StatamicGateway;
use SilaSeo\Statamic\Gateway\VersionGate;
use SilaSeo\Statamic\IndexNow\SubmitEntryToIndexNow;
use SilaSeo\Statamic\Link\EntryLinkCorpus;
use SilaSeo\Statamic\Support\AssetStrategy;
use SilaSeo\Statamic\Support\Icons;
use SilaSeo\Statamic\Tags\SeoTag;
use Statamic\Events\EntryDeleted;
use Statamic\Events\EntrySaved;
use Statamic\Facades\CP\Nav;
use Statamic\Providers\AddonServiceProvider;

class ServiceProvider extends AddonServiceProvider
{
    /**
     * @var list<class-string>
     */
    protected $tags = [
        SeoTag::class,
    ];

    /**
     * @var list<class-string>
     */
    protected $commands = [
        Console\InstallCommand::class,
        Console\DoctorCommand::class,
        Console\ImportRedirectsCommand::class,
        Console\MigrateFieldsCommand::class,
    ];

    /**
     * @var list<class-string>
     */
    protected $fieldtypes = [
        SeoReport::class,
    ];

    /**
     * Blueprints import the fieldset straight from the package as `silaseo::seo`
     * (Statamic 4/5/6 register every addon's resources/fieldsets under this
     * namespace), so a field added here reaches every site on `composer update`.
     * Publishing a copy into a project (`--tag=silaseo-fieldset`) freezes it there.
     *
     * @var string
     */
    protected $fieldsetNamespace = 'silaseo';

    /**
     * Assigned in {@see register()} rather than here: the committed bundle only
     * runs on Statamic 6, and AddonServiceProvider reads this property while
     * booting, which is after register().
     *
     * @var array{input: list<string>, publicDirectory: string}|null
     */
    protected $vite = null;

    /**
     * @var array<string,string>
     */
    protected $routes = [
        'cp' => __DIR__ . '/../routes/cp.php',
        'web' => __DIR__ . '/../routes/web.php',
    ];

    /**
     * @var array{input: list<string>, publicDirectory: string}
     */
    private const VITE_CONFIG = [
        'input' => [
            'resources/js/cp.js',
        ],
        'publicDirectory' => 'resources/dist',
    ];

    /**
     * Pre-built Vue 2.7 bundle for the Statamic 4/5 Control Panel. AddonServiceProvider
     * publishes it to public/vendor/seo/js/cp-legacy.js and emits it via Statamic::script().
     *
     * @var list<string>
     */
    private const LEGACY_SCRIPTS = [
        __DIR__ . '/../resources/dist-legacy/js/cp-legacy.js',
    ];

    public function register(): void
    {
        // The committed Vite bundle is compiled against Statamic 6 -- it reads the
        // __STATAMIC__ global and Vue 3 APIs, neither of which exists in the Vue 2.7
        // Control Panel of Statamic 4 and 5. There a separate pre-built Vue 2.7 bundle --
        // the same components compiled for the 2.7 CP -- ships as a plain script instead;
        // an undetermined version ships nothing.
        //
        // $fieldtypes is deliberately NOT gated the same way: an unregistered handle
        // makes FieldtypeRepository::find() throw, which would break the publish form
        // of every blueprint importing the SEO fieldset. SeoReport degrades to a
        // display-only component when nothing ships.
        $strategy = AssetStrategy::current();

        if ($strategy === AssetStrategy::Vite) {
            $this->vite = self::VITE_CONFIG;
        } elseif ($strategy === AssetStrategy::LegacyScript) {
            $this->scripts = self::LEGACY_SCRIPTS;
        }

        parent::register();

        $this->app->singleton(ValueReader::class, EntryValueReader::class);

        $this->app->singleton(ProfileFactory::class, static fn ($app): ProfileFactory => new ProfileFactory(
            (array) $app['config']->get('silaseo.statamic', []),
        ));

        $this->app->singleton(FieldMap::class, static fn ($app): FieldMap => $app->make(ProfileFactory::class)->map());

        // Request-scoped: the prefix strategy reads the locale off the current URL,
        // so it must not survive into the next request under Octane.
        $this->app->scoped(LocaleStrategy::class, static fn ($app): LocaleStrategy => $app
            ->make(ProfileFactory::class)
            ->localeStrategy($app->make(ValueReader::class)));

        $this->app->scoped(FieldResolver::class, static fn ($app): FieldResolver => new FieldResolver(
            $app->make(FieldMap::class),
            $app->make(ValueReader::class),
            $app->make(LocaleStrategy::class),
        ));

        // Scoped, not singleton: the reader carries the request's locale strategy.
        $this->app->scoped(StatamicGateway::class, static fn ($app): StatamicGateway => VersionGate::driver(
            $app->make(FieldResolver::class),
            $app->make(LocaleStrategy::class),
        ));
        $this->app->singleton(EntryMapper::class);
        $this->app->scoped(EntrySeo::class);

        // Before the head renders, apply the SEO Settings global and the entry being
        // viewed, unless the page already did -- so a layout needs only @seoHead.
        $this->app->afterResolving(MetaService::class, static function (MetaService $seo, $app): void {
            $seo->preparing(static fn (MetaService $seo) => $app->make(CurrentPageSeo::class)->prepare($seo));
        });
    }

    public function bootAddon(): void
    {
        // `seo { ... }` on entries in Statamic's GraphQL API, for headless front ends.
        if ((bool) $this->app['config']->get('silaseo.graphql', true)) {
            \SilaSeo\Statamic\GraphQL\SeoGraphQL::register();
        }

        // Arabic slugs in the CP instead of transliterated ones (opt-in; Statamic 5+).
        if ((bool) $this->app['config']->get('silaseo.slugs.unicode', false)
            && class_exists(\Statamic\Http\Controllers\CP\SlugController::class)) {
            $this->app->bind(
                \Statamic\Http\Controllers\CP\SlugController::class,
                \SilaSeo\Statamic\Http\Controllers\Cp\UnicodeSlugController::class,
            );
        }

        $this->loadTranslationsFrom(__DIR__ . '/../resources/lang', 'silaseo');
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'silaseo');

        $router = $this->app['router'];
        $router->pushMiddlewareToGroup('web', \SilaSeo\Statamic\Http\Middleware\HandleRedirects::class);
        $router->pushMiddlewareToGroup('web', \SilaSeo\Statamic\Http\Middleware\LogNotFound::class);

        // One "SEO" tab in the Control Panel for every collection with pages,
        // holding the project's own SEO fields plus the SEO Analysis panel.
        if (class_exists(\Statamic\Events\EntryBlueprintFound::class)) {
            Event::listen(\Statamic\Events\EntryBlueprintFound::class, \SilaSeo\Statamic\Fields\SeoTab::class . '@handle');
        }

        // The package's image fields take the project's asset container
        // (silaseo.statamic.asset_container) on sites with more than one.
        Event::listen(array_values(array_filter([
            \Statamic\Events\EntryBlueprintFound::class,
            \Statamic\Events\TermBlueprintFound::class,
            \Statamic\Events\GlobalVariablesBlueprintFound::class,
        ], 'class_exists')), \SilaSeo\Statamic\Fields\AssetContainerConfig::class . '@handle');

        Event::listen([EntrySaved::class, EntryDeleted::class], static function (): void {
            EntryLinkCorpus::flush();
            \SilaSeo\Statamic\Http\Controllers\SitemapController::flush();
        });

        // Moving a page in a structured collection changes its URL without saving it;
        // saving SEO Settings can add redirects that drop URLs from the sitemap.
        Event::listen([
            \Statamic\Events\CollectionTreeSaved::class,
            \Statamic\Events\GlobalVariablesSaved::class,
            \Statamic\Events\TermSaved::class,
            \Statamic\Events\TermDeleted::class,
        ], static function (): void {
            \SilaSeo\Statamic\Http\Controllers\SitemapController::flush();
        });

        Event::listen([EntrySaved::class, EntryDeleted::class], SubmitEntryToIndexNow::class . '@handle');

        // A renamed or moved page keeps its old URL alive as a 301.
        Event::listen(\Statamic\Events\EntrySaving::class, \SilaSeo\Statamic\Redirects\UriChangeRedirects::class . '@saving');
        Event::listen(EntrySaved::class, \SilaSeo\Statamic\Redirects\UriChangeRedirects::class . '@saved');

        $this->bootNav();

        $this->publishes([
            __DIR__ . '/../resources/fieldsets/seo.yaml' => resource_path('fieldsets/seo.yaml'),
        ], 'silaseo-fieldset');
    }

    private function bootNav(): void
    {
        Nav::extend(static function ($nav): void {
            $nav->create(__('silaseo::messages.redirects_title'))
                ->section('SEO')
                ->route('silaseo.redirects')
                ->icon(Icons::REDIRECTS);

            $nav->create(__('silaseo::messages.notfound_title'))
                ->section('SEO')
                ->route('silaseo.404-log')
                ->icon(Icons::NOT_FOUND);
        });
    }
}