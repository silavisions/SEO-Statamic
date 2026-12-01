<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

use Statamic\Facades\Blueprint;
use Statamic\Facades\Fieldset;

final class FieldsetNamespaceTest extends IntegrationTestCase
{
    public function test_the_package_fieldset_resolves_by_namespace(): void
    {
        $fieldset = Fieldset::find('silaseo::seo');

        self::assertNotNull($fieldset);
        self::assertContains('seo_noindex', array_column($fieldset->contents()['fields'], 'handle'));
    }

    public function test_a_blueprint_importing_it_gets_every_field(): void
    {
        $blueprint = Blueprint::make('article')->setNamespace('collections.articles')->setContents([
            'tabs' => ['seo' => ['sections' => [['fields' => [['import' => 'silaseo::seo']]]]]],
        ]);

        $handles = $blueprint->fields()->all()->keys()->all();

        foreach (['seo_title', 'seo_description', 'seo_noindex', 'seo_schema_json'] as $handle) {
            self::assertContains($handle, $handles);
        }
        self::assertTrue($blueprint->field('seo_noindex')->isVisibleOnListing());
    }
}
