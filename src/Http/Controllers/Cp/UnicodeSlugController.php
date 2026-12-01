<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Http\Controllers\Cp;

use Illuminate\Http\Request;
use Statamic\Http\Controllers\CP\SlugController;
use Statamic\Support\Str;

/**
 * Statamic's CP slug endpoint, keeping Arabic letters: a slug typed in Arabic
 * or generated from an Arabic title stays "دورة-محاسبة" instead of becoming the
 * transliteration "dor-mhasb", which no reader (or searcher) recognises. Handles
 * (underscore separator) and Latin text are slugged exactly as before.
 *
 * Bound only when silaseo.slugs.unicode is on and Statamic has the endpoint
 * (5 and 6; Statamic 4 slugs in the browser).
 */
class UnicodeSlugController extends SlugController
{
    public function __invoke(Request $request)
    {
        $validated = $request->validate([
            'string' => ['required'],
            'separator' => ['required'],
            'language' => ['required'],
        ]);

        $keepsArabic = $validated['separator'] === '-' && preg_match('/\p{Arabic}/u', (string) $validated['string']) === 1;

        return Str::slug($validated['string'], $validated['separator'], $keepsArabic ? null : $validated['language']);
    }
}
