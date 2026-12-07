<?php

namespace Splicewire\Beam\Ux\Concerns;

use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use Rushing\Popcorn\Concerns\Chained;
use Schemastud\Frame\Routing\FrameRoutes;
use Splicewire\Beam\Realm\RealmGateAbility;
use Splicewire\Beam\Realm\RealmRegistry;
use Splicewire\Beam\Ux\BeamUxServiceProvider;
use Splicewire\Beam\Ux\Routing\SiteCatchAll;

/**
 * One concern of {@see BeamUxServiceProvider}: the `Route::beamRealmSocket()` macro, which mounts a realm's own
 * frame resource socket with one host line, composed on frame's realm-blind {@see FrameRoutes::socket()}.
 *
 *   Route::beamRealmSocket('site');
 *
 *     GET frame/site/manifest, frame/site/resources/{resource}[/schema|/summary|/records/{id}|/actions/…/schema]
 *
 *  - **The prefix is fixed at `frame/{realm}`.** A realm's `routeBase` cannot place it: the site realm is rooted at
 *    `/`, so `{routeBase}/frame` would be the staff socket's own `/frame`.
 *  - **Every route carries `->defaults('realm', $realm)`.** Beam's realm gate reads it off the matched route, so
 *    this socket serves only the resources mapped into the realm, and the manifest lists only those.
 *  - **The door is derived from the realm, never passed.** A guarded realm adds `auth:{guard}`; a realm whose
 *    {@see RealmGateAbility::for()} is an ability adds `can:{ability}`. A realm that guards and gates nothing
 *    gets neither: its readers are guests, and each resource's Public Read declaration is the boundary.
 *  - **A guest realm (`guard: null`) is read-only, with no filter sub-routes, and neither can be overridden.**
 *    No write verb exists to reach, and filter metadata is not yet intersected with Public Read, so its routes
 *    stay unregistered (fail-closed) until a later unit bounds them.
 *
 * Call it before `Route::beamUxSite()`, whose `{path}` catch-all would otherwise take `frame/{realm}/…`, and on
 * the application router (the `Route` facade): frame's primitive registers there.
 */
trait WiresRealmSocket
{
    #[Chained('boot', order: 54)]
    protected function bootRealmSocketMacro(): void
    {
        if (Route::hasMacro('beamRealmSocket')) {
            return;
        }

        Route::macro('beamRealmSocket', function (
            string $realm,
            array $middleware = ['web'],
            ?bool $readOnly = null,
            ?bool $filters = null,
        ): void {
            $mount = "Route::beamRealmSocket('{$realm}')";
            if (app(Router::class) !== $this) {
                throw new InvalidArgumentException("{$mount}: mount it on the application router (the Route facade); frame's socket registers there.");
            }

            $realms = app(RealmRegistry::class);
            $definition = $realms->resolve($realm);
            $guest = $definition->guard === null;

            if ($guest && $readOnly === false) {
                throw new InvalidArgumentException("{$mount}: a guest realm (guard: null) is read-only; it cannot mount write routes.");
            }
            if ($guest && $filters === true) {
                throw new InvalidArgumentException("{$mount}: a guest realm mounts no filter routes until filter metadata is bounded by Public Read.");
            }

            if ($definition->guard !== null && ! in_array("auth:{$definition->guard}", $middleware, true)) {
                $middleware[] = "auth:{$definition->guard}";
            }
            $ability = RealmGateAbility::for($realm, $realms);
            if ($ability !== null && ! in_array("can:{$ability}", $middleware, true)) {
                $middleware[] = "can:{$ability}";
            }

            SiteCatchAll::refuseAfter($this, $mount);

            FrameRoutes::socket(
                prefix: "frame/{$realm}",
                names: "frame.{$realm}.",
                defaults: ['realm' => $realm],
                middleware: $middleware,
                readOnly: $guest || ($readOnly ?? false),
                filters: ! $guest && ($filters ?? true),
            );
        });
    }
}
