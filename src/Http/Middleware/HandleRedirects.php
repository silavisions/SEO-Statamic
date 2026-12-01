<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use SilaSeo\Core\Redirects\RedirectResolver;
use SilaSeo\Statamic\Redirects\GlobalRedirectStore;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies the redirects managed in SEO Settings (301/302/307/308, 410 Gone)
 * before the request reaches the front-end. Matching, loop and safety rules live
 * in {@see RedirectResolver}.
 */
final class HandleRedirects
{
    public function __construct(private readonly GlobalRedirectStore $store)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return $next($request);
        }

        $result = self::resolver($request)->resolve($request->path(), $request->query());

        if ($result === null) {
            return $next($request);
        }

        if ($result['status'] === 410) {
            abort(410);
        }

        $location = (string) $result['location'];
        if (! preg_match('#^https?://#i', $location)) {
            $location = rtrim(url('/'), '/') . $location;
        }

        return redirect()->to($location, $result['status']);
    }

    public static function resolver(?Request $request = null): RedirectResolver
    {
        $request ??= request();
        $store = app(GlobalRedirectStore::class);

        $hosts = array_filter([
            $request->getHost(),
            parse_url((string) config('app.url'), PHP_URL_HOST),
        ], 'is_string');

        $protected = [
            (string) config('statamic.cp.route', 'cp'),
            'api', 'livewire', '!', 'sitemap.xml', 'robots.txt',
            ...(array) config('silaseo.redirects.protected', []),
        ];

        return new RedirectResolver($store->all(), array_values($hosts), $protected);
    }
}
