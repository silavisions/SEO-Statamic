<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Fields;

use Throwable;

/**
 * Gives the package's image fields (share image, default share image, logo) the
 * project's asset container.
 *
 * The shipped fieldsets cannot name a container: Statamic picks the only one a
 * site has, but on a site with several (images + CVs, say) every page whose
 * blueprint holds such a field throws "An asset container has not been
 * configured". `silaseo.statamic.asset_container` names it once, and it is set
 * on the blueprint as Statamic resolves it (the *BlueprintFound events), so the
 * fieldsets stay imported rather than copied.
 */
final class AssetContainerConfig
{
    public const FIELDS = ['seo_image', 'default_og_image', 'org_logo'];

    public function handle(object $event): void
    {
        $container = config('silaseo.statamic.asset_container');

        if (! is_string($container) || $container === '' || ! isset($event->blueprint)) {
            return;
        }

        try {
            foreach (self::FIELDS as $handle) {
                $field = $event->blueprint->hasField($handle) ? $event->blueprint->field($handle) : null;

                if ($field !== null && $field->type() === 'assets' && ! $field->get('container')) {
                    $event->blueprint->ensureFieldHasConfig($handle, ['container' => $container]);
                }
            }
        } catch (Throwable) {
            // A blueprint that cannot be adjusted renders as Statamic decides.
        }
    }
}
