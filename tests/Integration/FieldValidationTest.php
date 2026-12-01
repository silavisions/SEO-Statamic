<?php

declare(strict_types=1);

namespace SilaSeo\Integration\Tests;

use Illuminate\Validation\ValidationException;
use Statamic\Facades\Blueprint;

/**
 * What the CP refuses to save in the shipped SEO fields.
 */
final class FieldValidationTest extends HeadTestCase
{
    /**
     * @return array<string, list<string>> errors by field
     */
    private function errors(array $values): array
    {
        $fields = Blueprint::find('collections.pages.page')->fields()->addValues(['title' => 'T', ...$values]);

        try {
            $fields->validator()->validate();
        } catch (ValidationException $e) {
            return $e->errors();
        }

        return [];
    }

    public function test_canonical_must_be_a_url_or_a_root_path(): void
    {
        foreach (['', 'https://example.com', 'https://example.com/page', '/page', '/'] as $ok) {
            self::assertArrayNotHasKey('seo_canonical', $this->errors(['seo_canonical' => $ok]), "{$ok} rejected");
        }

        foreach (['page', 'www.example.com/page', '//evil.com/x', 'javascript:alert(1)'] as $bad) {
            self::assertArrayHasKey('seo_canonical', $this->errors(['seo_canonical' => $bad]), "{$bad} accepted");
        }
    }

    public function test_schema_override_must_be_json_ld(): void
    {
        $valid = [
            '',
            '{"@context":"https://schema.org","@type":"FAQPage","mainEntity":[]}',
            '[{"@type":"Course","name":"A"},{"@type":"Event","name":"B"}]',
            '<script type="application/ld+json">{"@type":"Course","name":"A"}</script>',
            ['code' => '{"@type":"Course","name":"A"}', 'mode' => 'javascript'],
        ];
        foreach ($valid as $ok) {
            self::assertArrayNotHasKey('seo_schema_json', $this->errors(['seo_schema_json' => $ok]), json_encode($ok));
        }

        foreach (['{"@type":"Course",}', '{"name":"no type"}', 'FAQ about our courses'] as $bad) {
            self::assertArrayHasKey('seo_schema_json', $this->errors(['seo_schema_json' => $bad]), "{$bad} accepted");
        }
    }
}
