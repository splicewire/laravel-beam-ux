<?php

namespace Splicewire\Beam\Ux\Frame;

use Splicewire\Beam\Nav\NavSection;
use Splicewire\Beam\Nav\NavSectionRegistry;

/**
 * The route-relative first segments a prefixed realm console serves: `Route::beamRealmConsole()`'s
 * `{frameRoute}` constraint (see {@see \Splicewire\Beam\Ux\Concerns\WiresRealmConsole}).
 *
 * Two sources, both read at route-registration time:
 *  - {@see RouteContextProjector::hrefs()}, every leaf the realm's manifest projects (the same call the
 *    manifest's own hrefs come from, so a resource added to the realm is mounted by adding it there);
 *  - every nav seat DECLARED for the realm ({@see NavSectionRegistry::for()}), not the seats some viewer is
 *    shown. Routes are registered once, with no actor, so a gated projection here would be a guest's nav.
 *
 * Each href is stripped of the realm base (`/operator/users` → `users`) and cut to its first segment; a seat
 * href outside the base (`/calendars`, declared for every realm) keeps its own first segment. A projector
 * failure returns `[]`, so the console mounts nothing rather than everything.
 */
final class RealmConsoleSegments
{
    /**
     * @param  string  $base  the realm's route base without slashes (`operator`, `exec`)
     * @return list<string>
     */
    public static function for(string $realm, string $base): array
    {
        return self::segments(self::hrefs($realm), $base);
    }

    /** @return list<string> */
    private static function hrefs(string $realm): array
    {
        return rescue(function () use ($realm): array {
            $paths = array_values(app(RouteContextProjector::class)->hrefs($realm));

            $sections = array_map(
                fn (NavSection $seat): string => $seat->href,
                app(NavSectionRegistry::class)->for($realm)
            );

            return array_filter([...$paths, ...$sections]);
        }, [], false);
    }

    /**
     * @param list<string> $hrefs
     * @return list<string>
     */
    private static function segments(array $hrefs, string $base): array
    {
        $prefix = '/'.$base;

        return array_values(array_filter(array_unique(array_map(
            function (string $href) use ($prefix): string {
                $relative = $href === $prefix || str_starts_with($href, $prefix.'/')
                    ? substr($href, strlen($prefix))
                    : $href;

                return explode('/', ltrim($relative, '/'))[0];
            },
            $hrefs
        ))));
    }

    /**
     * Keep the historical first-segment + one floor, then admit only declared deeper paths.
     * A named :parameter consumes one segment, never an arbitrary descendant subtree.
     */
    public static function constraint(string $realm, string $base): ?string
    {
        $hrefs = self::hrefs($realm);
        $segments = self::segments($hrefs, $base);
        if ($segments === []) {
            return null;
        }

        $floor = '('.implode('|', array_map(fn (string $s): string => preg_quote($s, '/'), $segments)).')(\\/[^\\/]+)?';
        $deep = [];
        $prefix = '/'.trim($base, '/');
        foreach ($hrefs as $path) {
            // Manifest and declared-seat paths are internal and realm-relative; don't turn foreign hrefs into admission.
            if (! is_string($path) || ! str_starts_with($path, '/') || str_contains($path, '://')) {
                continue;
            }
            if ($base !== '' && ! str_starts_with($path, $prefix.'/')) {
                continue;
            }
            $relative = $base === '' ? ltrim($path, '/') : substr($path, strlen($prefix) + 1);
            $parts = explode('/', $relative);
            if (count($parts) <= 2 || in_array('', $parts, true) || in_array('*', $parts, true)) {
                continue;
            }
            $deep[] = implode('\\/', array_map(
                fn (string $part): string => preg_match('/^:[A-Za-z_][A-Za-z0-9_]*$/D', $part)
                    ? '[^\\/]+' : preg_quote($part, '/'),
                $parts,
            ));
        }

        return $deep === [] ? $floor : '(?:'.$floor.'|'.implode('|', array_unique($deep)).')';
    }
}
