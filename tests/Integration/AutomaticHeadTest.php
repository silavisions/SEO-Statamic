<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

/**
 * Statamic-rendered pages: a layout that contains nothing but {{ seo }} gets the
 * full SEO of the entry being viewed plus the site settings. Before v3 the Antlers
 * tag ignored the entry entirely.
 */
final class AutomaticHeadTest extends HeadTestCase
{
    public function test_antlers_tag_alone_renders_the_entry_seo_and_settings(): void
    {
        $this->makeEntry('about', [
            'title' => 'About us',
            'seo_title' => 'About Sila',
            'seo_description' => 'Who we are',
            'seo_noindex' => true,
        ]);

        $html = $this->get('/about')->assertOk()->getContent();

        self::assertStringContainsString('<title>About Sila', $html);
        self::assertStringContainsString('content="Who we are"', $html);
        self::assertMatchesRegularExpression('/name="robots" content="noindex/', $html);
        self::assertStringContainsString('google-site-verification" content="gsc-token"', $html);
        self::assertStringContainsString('Sila Org', $html);
        self::assertSame(1, substr_count($html, 'google-site-verification'), 'settings applied twice');
    }

    public function test_entry_title_is_the_fallback_when_seo_title_is_empty(): void
    {
        $this->makeEntry('contact', ['title' => 'Contact']);

        self::assertStringContainsString('<title>Contact', $this->get('/contact')->assertOk()->getContent());
    }

    public function test_automatic_steps_can_be_switched_off(): void
    {
        config(['silaseo.statamic.auto' => ['settings' => false, 'entry' => false]]);
        $this->makeEntry('team', ['title' => 'Team', 'seo_description' => 'Our team']);

        $html = $this->get('/team')->assertOk()->getContent();

        self::assertStringNotContainsString('Our team', $html);
        self::assertStringNotContainsString('gsc-token', $html);
    }
}
