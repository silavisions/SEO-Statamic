<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use SilaSeo\Statamic\Schema\RawMetaParser;

/**
 * The "Schema JSON-LD override" field: empty, or something that yields at least
 * one schema.org node with an @type -- a JSON object, an array, a @graph, or a
 * pasted <script type="application/ld+json"> block.
 *
 * Without it a typo was saved happily and the override silently did nothing
 * (the page fell back to the automatic node), which looks exactly like the
 * field being broken.
 */
final class JsonLd implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_array($value)) {
            $value = $value['code'] ?? ''; // a `code` field stored with its mode
        }

        if (! is_string($value) && ! $value instanceof \Stringable) {
            return;
        }

        $value = trim((string) $value);

        if ($value === '') {
            return;
        }

        if ((new RawMetaParser())->parse($value)['schema'] === []) {
            $fail('This is not valid JSON-LD: paste a JSON object with an "@type" (or a <script type="application/ld+json"> block). Check it with Google\'s Rich Results Test.');
        }
    }
}
