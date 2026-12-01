<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Settings;

use SilaSeo\Laravel\MetaService;

/**
 * Reads the `seo_settings` Statamic global (per current site) and applies it to
 * the request-scoped {@see MetaService}: cascade defaults + the site-wide
 * Organization/WebSite used for JSON-LD. Degrades silently if the global is
 * absent, so projects without it fall back to config.
 */
final class SettingsReader
{
    /** Marked on the MetaService once the settings were applied this request. */
    public const MARK = 'statamic.settings';

    /** seo_settings handle => page position (the handles the fleet's script_seo globals used). */
    public const SCRIPTS = [
        'first_head' => 'head_start',
        'last_head' => 'head_end',
        'first_body' => 'body_start',
        'last_body' => 'body_end',
    ];

    public function applyTo(MetaService $seo): void
    {
        // Applied once per request: silaseo_settings() in a layout and the automatic
        // step must not add the verification tags twice.
        if ($seo->marked(self::MARK)) {
            return;
        }
        $seo->mark(self::MARK);

        $data = $this->data();

        if ($data === []) {
            return;
        }

        foreach (self::SCRIPTS as $handle => $position) {
            $seo->script($position, $this->code($data[$handle] ?? null));
        }

        $defaults = array_filter([
            'site_name' => $this->string($data, 'org_name'),
            'title_pattern' => $this->string($data, 'title_pattern'),
            'image' => (string) SettingsGlobal::imageUrl('default_og_image'),
            'twitter_site' => $this->string($data, 'twitter_handle'),
        ], static fn (string $value): bool => $value !== '');

        if ($defaults !== []) {
            $seo->defaults($defaults);
        }

        if (($gsc = $this->string($data, 'gsc_verification')) !== '') {
            $seo->meta('google-site-verification', $gsc);
        }

        if (($bing = $this->string($data, 'bing_verification')) !== '') {
            $seo->meta('msvalidate.01', $bing);
        }

        $name = $this->string($data, 'org_name');

        if ($name === '') {
            return;
        }

        $seo->organization(array_filter([
            'name' => $name,
            'type' => $this->string($data, 'org_type'),
            'url' => self::organizationUrl() ?? rtrim((string) config('app.url'), '/'),
            'logo' => (string) SettingsGlobal::imageUrl('org_logo'),
            'email' => $this->string($data, 'org_email'),
            'telephone' => $this->string($data, 'org_phone'),
            'same_as' => $this->list($data, 'same_as'),
        ], static fn (mixed $value): bool => $value !== '' && $value !== [] && $value !== null));

        $seo->website(['enabled' => true, 'search_url' => $this->string($data, 'search_url') ?: null]);
    }

    /**
     * The Organization's URL as the head will emit it (its @id is this + "/#organization"):
     * the settings value, else -- when the settings name an organization -- the app URL,
     * else the config organization.
     */
    public static function organizationUrl(): ?string
    {
        $values = SettingsGlobal::values();
        $url = is_string($values['org_url'] ?? null) ? trim($values['org_url']) : '';

        if ($url !== '') {
            return rtrim($url, '/');
        }

        if (is_string($values['org_name'] ?? null) && trim($values['org_name']) !== '') {
            $app = rtrim((string) config('app.url'), '/');

            return $app !== '' ? $app : null;
        }

        $configured = config('silaseo.organization.url');

        return is_string($configured) && $configured !== '' ? rtrim($configured, '/') : null;
    }

    /**
     * @return array<string,mixed>
     */
    private function data(): array
    {
        return SettingsGlobal::values();
    }

    /**
     * A code field's text. Content pasted through older fields was sometimes
     * saved entity-encoded (&lt;script&gt;); that is decoded, real markup is not.
     */
    private function code(mixed $value): string
    {
        if (is_array($value)) {
            $value = $value['code'] ?? '';
        }

        $value = is_string($value) || $value instanceof \Stringable ? trim((string) $value) : '';

        if ($value !== '' && ! str_contains($value, '<') && str_contains($value, '&lt;')) {
            $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return $value;
    }

    /**
     * @param array<string,mixed> $data
     */
    private function string(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? trim($data[$key]) : '';
    }

    /**
     * @param array<string,mixed> $data
     *
     * @return list<string>
     */
    private function list(array $data, string $key): array
    {
        if (! is_array($data[$key] ?? null)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (mixed $v): string => is_string($v) ? trim($v) : '',
            $data[$key],
        )));
    }
}