<?php

declare(strict_types=1);

namespace SilaSeo\Laravel;

use SilaSeo\Core\Cascade\DefaultsResolver;
use SilaSeo\Core\Context\SeoContext;
use SilaSeo\Core\Context\SeoContextBuilder;
use SilaSeo\Core\Render\HeadRenderer;
use SilaSeo\Core\Render\SeoResult;
use SilaSeo\Core\Schema\Types\Organization;
use SilaSeo\Core\Schema\Types\WebSite;
use SilaSeo\Core\Support\TextDirection;
use SilaSeo\Laravel\Contracts\SeoSource;
use SilaSeo\Laravel\Routing\SeoRegistry;
use SilaSeo\Laravel\Settings\SettingsRepository;

/**
 * The request-scoped hub every page type writes into and one renderer reads
 * from, so Blade, Antlers, Livewire, and headless paths all emit identical SEO.
 *
 * Bound as a SCOPED service (reset per request) so it is Octane-safe.
 *
 * Cascade order (least to most specific):
 *   config defaults -> DB settings -> bridge defaults -> route registry
 *   -> page source -> runtime overrides.
 */
class MetaService
{
    /** @var array<string,mixed> */
    private array $bridgeDefaults = [];

    /** @var array<string,mixed> */
    private array $sourcePayload = [];

    /** @var array<string,mixed> */
    private array $overrides = [];

    /** @var list<array{hreflang:string,url:string}> */
    private array $alternates = [];

    /** @var list<array<string,mixed>> */
    private array $extraSchema = [];

    /** @var list<array{key:string,content:string,property:bool}> */
    private array $metaTags = [];

    /** @var array<string,mixed>|null */
    private ?array $organizationOverride = null;

    /** @var array<string,mixed>|null */
    private ?array $websiteOverride = null;

    private ?string $url = null;

    private ?string $locale = null;

    private ?SeoResult $rendered = null;

    /** @var list<callable(self):void> */
    private array $preparers = [];

    private bool $prepared = false;

    /** @var array<string,true> */
    private array $marks = [];

    /** Where custom code can be placed in the page. */
    public const SCRIPT_POSITIONS = ['head_start', 'head_end', 'body_start', 'body_end'];

    /** @var array<string,list<string>> position => HTML chunks */
    private array $scripts = [];

    /**
     * @param array<string,mixed> $config The full `silaseo` config array.
     */
    public function __construct(
        private readonly DefaultsResolver $resolver,
        private readonly HeadRenderer $renderer,
        private readonly SeoRegistry $registry,
        private readonly SettingsRepository $settings,
        private readonly array $config = [],
    ) {
    }

    /**
     * Set the primary page source: a SeoSource model, anything exposing
     * toSeoPayload(), a raw payload array, or a route-registry key.
     */
    public function for(mixed $source): self
    {
        $this->sourcePayload = match (true) {
            $source instanceof SeoSource => $source->toSeoPayload($this->locale),
            is_object($source) && method_exists($source, 'toSeoPayload') => (array) $source->toSeoPayload($this->locale),
            is_array($source) => $source,
            is_string($source) => $this->registry->payload($source),
            default => [],
        };

        return $this->invalidate();
    }

    /**
     * Merge collection/global defaults (used by the Statamic bridge).
     *
     * @param array<string,mixed> $payload
     */
    public function defaults(array $payload): self
    {
        $this->bridgeDefaults = [...$this->bridgeDefaults, ...$payload];

        return $this->invalidate();
    }

    /**
     * Override the site-wide Organization used for auto JSON-LD (e.g. fed from a
     * CMS "SEO Settings" global instead of config).
     *
     * @param array<string,mixed> $organization
     */
    public function organization(array $organization): self
    {
        $this->organizationOverride = $organization;

        return $this->invalidate();
    }

    /**
     * @param array<string,mixed> $website
     */
    public function website(array $website): self
    {
        $this->websiteOverride = $website;

        return $this->invalidate();
    }

    /**
     * Add a custom <meta> tag (e.g. google-site-verification). Pass $property=true
     * for an Open Graph-style property attribute.
     */
    public function meta(string $name, string $content, bool $property = false): self
    {
        $this->metaTags[] = ['key' => $name, 'content' => $content, 'property' => $property];

        return $this->invalidate();
    }

    public function forUrl(string $url): self
    {
        $this->url = $url;

        return $this->invalidate();
    }

    public function forLocale(string $locale): self
    {
        $this->locale = $locale;

        return $this->invalidate();
    }

    public function title(string $title): self
    {
        return $this->override('title', $title);
    }

    public function description(string $description): self
    {
        return $this->override('description', $description);
    }

    public function image(string $image): self
    {
        return $this->override('image', $image);
    }

    public function canonical(string $canonical): self
    {
        return $this->override('canonical', $canonical);
    }

    public function ogType(string $ogType): self
    {
        return $this->override('og_type', $ogType);
    }

    /**
     * @param list<string>|string $robots
     */
    public function robots(array|string $robots): self
    {
        return $this->override('robots', $robots);
    }

    public function noindex(bool $follow = true): self
    {
        return $this->override('robots', ['noindex', $follow ? 'follow' : 'nofollow']);
    }

    public function alternate(string $hreflang, string $url): self
    {
        $this->alternates[] = ['hreflang' => $hreflang, 'url' => $url];

        return $this->invalidate();
    }

    /**
     * Drop every hreflang alternate added so far.
     */
    public function withoutAlternates(): self
    {
        $this->alternates = [];

        return $this->invalidate();
    }

    /**
     * @param array<string,mixed> $node
     */
    public function schema(array $node): self
    {
        $this->extraSchema[] = $node;

        return $this->invalidate();
    }

    /**
     * Add custom markup (tag managers, pixels, chat widgets) at one of
     * {@see self::SCRIPT_POSITIONS}. JSON-LD inside it counts as the page's own
     * schema: an Organization there replaces the automatic one.
     */
    public function script(string $position, string $html): self
    {
        if (in_array($position, self::SCRIPT_POSITIONS, true) && trim($html) !== '') {
            $this->scripts[$position][] = $html;
        }

        return $this->invalidate();
    }

    /**
     * The markup added at a position, after the page was prepared (so settings
     * applied automatically are included).
     */
    public function scripts(string $position): string
    {
        $this->prepare();

        return implode("\n", $this->scripts[$position] ?? []);
    }

    /**
     * Everything that belongs in <head>: start scripts, the SEO tags, end scripts.
     * This is what @seoHead, <x-seo-head/> and {{ seo }} print.
     */
    public function headTag(): string
    {
        $head = $this->head();

        return implode("\n", array_filter([$this->scripts('head_start'), $head, $this->scripts('head_end')], static fn (string $p): bool => $p !== ''));
    }

    public function render(): SeoResult
    {
        $this->prepare();

        return $this->rendered ??= $this->renderer->render($this->resolveContext());
    }

    /**
     * Register a callback run once, right before the head is first rendered.
     * Integrations use it to fill in what the page did not set explicitly (the
     * Statamic bridge resolves the current entry and the SEO Settings global), so
     * a layout only needs to output the head.
     *
     * @param callable(self):void $callback
     */
    public function preparing(callable $callback): self
    {
        $this->preparers[] = $callback;

        return $this;
    }

    /**
     * True once a page source was set via {@see for()}.
     */
    public function hasSource(): bool
    {
        return $this->sourcePayload !== [];
    }

    /**
     * Remember that something was applied this request (e.g. "settings"), so an
     * automatic step does not apply it a second time.
     */
    public function mark(string $key): self
    {
        $this->marks[$key] = true;

        return $this;
    }

    public function marked(string $key): bool
    {
        return isset($this->marks[$key]);
    }

    private function prepare(): void
    {
        if ($this->prepared) {
            return;
        }
        $this->prepared = true;

        foreach ($this->preparers as $preparer) {
            $preparer($this);
        }
    }

    public function head(): string
    {
        return $this->render()->headHtml;
    }

    public function jsonLd(): string
    {
        return $this->render()->jsonLd;
    }

    /**
     * @return array<string,string>
     */
    public function httpHeaders(): array
    {
        return $this->render()->httpHeaders;
    }

    /**
     * Clear all per-request state. Useful in tests and long-lived workers.
     */
    public function reset(): self
    {
        $this->bridgeDefaults = [];
        $this->sourcePayload = [];
        $this->overrides = [];
        $this->alternates = [];
        $this->extraSchema = [];
        $this->metaTags = [];
        $this->url = null;
        $this->locale = null;
        $this->marks = [];
        $this->scripts = [];
        $this->prepared = false;

        return $this->invalidate();
    }

    public function resolveContext(): SeoContext
    {
        $url = $this->url ?? $this->currentUrl();
        $locale = $this->locale ?? $this->currentLocale();

        $payload = $this->resolver->resolve(...array_values(array_filter([
            $this->configDefaults(),
            $this->settings->all(),
            $this->bridgeDefaults,
            $this->routePayload(),
            $this->sourcePayload,
            $this->overrides,
        ])));

        // Site-wide nodes the page already supplies itself (hand-written JSON-LD)
        // are not generated a second time.
        $pageTypes = $this->topLevelTypes([...(array) ($payload['schema'] ?? []), ...$this->extraSchema, ...$this->scriptSchema()]);
        $payload['schema'] = $this->adoptOrganizationId((array) ($payload['schema'] ?? []), $pageTypes);
        $extraSchema = $this->adoptOrganizationId($this->extraSchema, $pageTypes);

        $builder = SeoContextBuilder::for($url, $locale, $this->directionFor($locale))
            ->applyPayload($payload);

        foreach ($this->alternates as $alternate) {
            $builder->alternate($alternate['hreflang'], $alternate['url']);
        }

        foreach ($this->autoSchema($pageTypes) as $node) {
            $builder->schema($node);
        }

        foreach ($extraSchema as $node) {
            $builder->schema($node);
        }

        foreach ($this->metaTags as $meta) {
            $builder->metaTag($meta['key'], $meta['content'], $meta['property']);
        }

        return $builder->build();
    }

    private function override(string $key, mixed $value): self
    {
        $this->overrides[$key] = $value;

        return $this->invalidate();
    }

    private function invalidate(): self
    {
        $this->rendered = null;

        return $this;
    }

    /**
     * @return array<string,mixed>
     */
    private function configDefaults(): array
    {
        return (array) ($this->config['defaults'] ?? []);
    }

    /**
     * @return array<string,mixed>
     */
    private function routePayload(): array
    {
        if (! function_exists('request') || ! app()->bound('request')) {
            return [];
        }

        return $this->registry->payloadForRequest(request());
    }

    /**
     * Site-wide Organization (+ WebSite) JSON-LD built from config, de-duplicated
     * by @id against any page-level schema in {@see \SilaSeo\Core\Schema\Graph}.
     *
     * @return list<array<string,mixed>>
     */
    private function autoSchema(array $pageTypes = []): array
    {
        if (($this->config['auto_schema'] ?? false) !== true) {
            return [];
        }

        $hasOrganization = array_intersect($pageTypes, self::ORGANIZATION_TYPES) !== [];

        $organization = $this->organizationOverride ?? (array) ($this->config['organization'] ?? []);
        $name = $organization['name'] ?? null;
        $url = $organization['url'] ?? null;

        if (! is_string($name) || ! is_string($url) || $name === '' || $url === '') {
            return [];
        }

        $base = rtrim($url, '/');
        $nodes = [];

        if (! $hasOrganization) {
            $nodes[] = (new Organization($name, $url))
                ->ofType(is_string($organization['type'] ?? null) ? $organization['type'] : null)
                ->withId($base . '/#organization')
                ->logo($organization['logo'] ?? null)
                ->sameAs((array) ($organization['same_as'] ?? []))
                ->telephone($organization['telephone'] ?? null)
                ->email($organization['email'] ?? null)
                ->toArray();
        }

        $website = $this->websiteOverride ?? (array) ($this->config['website'] ?? []);

        if (($website['enabled'] ?? false) === true && ! in_array('WebSite', $pageTypes, true)) {
            $site = (new WebSite($name, $url))
                ->withId($base . '/#website')
                ->publisherId($base . '/#organization');

            if (is_string($website['search_url'] ?? null) && $website['search_url'] !== '') {
                $site->searchAction($website['search_url']);
            }

            $nodes[] = $site->toArray();
        }

        return $nodes;
    }

    /**
     * JSON-LD nodes inside the custom scripts, for de-duplication only (they are
     * printed as written).
     *
     * @return list<array<string,mixed>>
     */
    private function scriptSchema(): array
    {
        $nodes = [];
        $html = implode("\n", array_merge(...array_values($this->scripts ?: [[]])));

        if (! preg_match_all('#<script\b[^>]*application/ld\+json[^>]*>(.*?)</script\s*>#is', $html, $matches)) {
            return [];
        }

        foreach ($matches[1] as $json) {
            $decoded = json_decode(trim($json), true);

            if (! is_array($decoded)) {
                continue;
            }

            $decoded = $decoded['@graph'] ?? $decoded;

            foreach (array_is_list($decoded) ? $decoded : [$decoded] as $node) {
                if (is_array($node)) {
                    $nodes[] = $node;
                }
            }
        }

        return $nodes;
    }

    /** Top-level types that stand for the site's own organization. */
    private const ORGANIZATION_TYPES = Organization::TYPES;

    /**
     * The @type values of top-level nodes only: a Course's nested `provider`
     * Organization is not the site's Organization node.
     *
     * @param array<int,mixed> $nodes
     *
     * @return list<string>
     */
    private function topLevelTypes(array $nodes): array
    {
        $types = [];

        foreach ($nodes as $node) {
            foreach (is_array($node) ? (array) ($node['@type'] ?? []) : [] as $type) {
                if (is_string($type)) {
                    $types[] = $type;
                }
            }
        }

        return array_values(array_unique($types));
    }

    /**
     * A hand-written Organization without an @id takes the one the automatic
     * node would have had, so the publisher references other nodes carry still
     * resolve.
     *
     * @param array<int,mixed> $nodes
     * @param list<string>     $pageTypes
     *
     * @return array<int,mixed>
     */
    private function adoptOrganizationId(array $nodes, array $pageTypes): array
    {
        $url = ($this->organizationOverride ?? (array) ($this->config['organization'] ?? []))['url'] ?? null;

        if (! is_string($url) || $url === '' || array_intersect($pageTypes, self::ORGANIZATION_TYPES) === []) {
            return $nodes;
        }

        foreach ($nodes as $i => $node) {
            if (is_array($node) && ! isset($node['@id'])
                && array_intersect((array) ($node['@type'] ?? []), self::ORGANIZATION_TYPES) !== []) {
                $nodes[$i]['@id'] = rtrim($url, '/') . '/#organization';

                break;
            }
        }

        return $nodes;
    }

    private function directionFor(string $locale): TextDirection
    {
        $rtl = (array) ($this->config['rtl_locales'] ?? []);
        $primary = strtolower(explode('-', str_replace('_', '-', $locale))[0]);

        if (in_array($primary, array_map('strtolower', $rtl), true)) {
            return TextDirection::Rtl;
        }

        return TextDirection::forLocale($locale);
    }

    private function currentUrl(): string
    {
        if (function_exists('url') && app()->bound('request')) {
            return url()->current();
        }

        return '';
    }

    private function currentLocale(): string
    {
        return app()->getLocale();
    }
}