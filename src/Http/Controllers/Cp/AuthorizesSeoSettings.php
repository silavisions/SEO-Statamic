<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Http\Controllers\Cp;

use SilaSeo\Statamic\Settings\SettingsGlobal;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\User;

/**
 * The SEO screens act on the `seo_settings` global, so they use its permissions:
 * "view seo_settings globals" to look, "edit seo_settings globals" to change
 * (super users and "configure globals" pass both, via GlobalSetPolicy::before).
 * Before the global exists only super users get in.
 */
trait AuthorizesSeoSettings
{
    protected function authorizeSeo(string $ability): void
    {
        $set = GlobalSet::find(SettingsGlobal::HANDLE);

        if ($set !== null) {
            $this->authorize($ability, $set);

            return;
        }

        abort_unless(User::current()?->isSuper(), 403);
    }
}
