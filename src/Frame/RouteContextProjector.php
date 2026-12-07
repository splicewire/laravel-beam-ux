<?php

namespace Splicewire\Beam\Ux\Frame;

use Rushing\DataNav\NavContext;
use Schemastud\Frame\Contracts\ResourceRegistry;
use Schemastud\Frame\Registry\ResourceDefinition;
use Schemastud\Frame\Registry\RouteContextEntry;
use Splicewire\Beam\Authorization\ResourceVisibility;
use Splicewire\Beam\Authorization\SeatGate;
use Splicewire\Beam\Dashboard\RealmDashboard;
use Splicewire\Beam\Dashboard\SectionOverview;
use Splicewire\Beam\Nav\NavSectionRegistry;
use Splicewire\Beam\Particle\ParticleResourceRegistry;
use Splicewire\Beam\Realm\RealmRegistry;
use Throwable;

/**
 * Builds the router half of the frame manifest: the flat {@see RouteContextEntry}[] a client
 * expands into router leaves, plus the `routeName => href` join a nav seat resolves its URL through.
 *
 * ## Why this is a package and used not to be
 *
 * This engine was host code at exactly one host, and that is the whole finding behind the
 * promotion: `nav` and `routeContext` reached the wire at ONE root in the estate, because that
 * root had written its own copy of frame's manifest controller. Every host cut from the starter
 * inherited `resources` + `contexts` and nothing else.
 *
 * Nothing about the derivation was host-specific — the derivation is *"a realm's resources become
 * a list leaf, an independent create leaf, an edit/widget/detail twin where declared, plus the
 * resource-less pages the host names."* What was host-specific is the nine LISTS it reads, and
 * those stay host-owned in {@see RouteContextPlan} (api-surface-coherence 141/142: the host still
 * spells out its realms and mounts). **The list is host code; the projection is package code.**
 *
 * ## HARD GUARDRAIL — flat only
 *
 * Every entry carries per-route properties and nothing that encodes parent/child nesting.
 * Record-nested sub-routes and pre-auth/public routes stay
 * HAND-WRITTEN in the host's own router; this projector never emits them.
 * {@see RouteContextValidator} enforces it at emit.
 *
 * ## What it deliberately does NOT do
 *
 * ## The realm boundary: this class throws, {@see FrameNavContribution} does not
 *
 * Both entry points open `$this->realms->resolve($realm)`, which throws on a realm this host has
 * never registered. That is deliberate and it is where the estate's *"a check whose answer depends
 * on the host must not throw"* rule lands: the HOST-facing entry is the contributor, which asks
 * `tryResolve()` first and DECLINES; this class is the internal engine, called with a realm the
 * caller has already resolved, and a bad realm there is a programming error rather than a fact
 * about the deployment. Call the contributor, not this, from anything a host's request reaches —
 * and if you call this directly, resolve the realm yourself first.
 *
 * `routeContext()` is the actor-facing projection and applies the same admission decision as the
 * manifest. `hrefs()` is deliberately structural: hosts call it while registering routes, before a
 * request actor exists, so filtering it would remove guarded routes from the application entirely.
 *
 * ## It does not discover, contribute or auto-mount anything. A resource reaches a realm only by the
 * host's own realm membership list (`config('frame.realms')`, read through
 * {@see ParticleResourceRegistry::keysForRealm()}), and a resource-less page exists only because a
 * host wrote it into its plan. Auto-mount retired as vocabulary (141) and this does not revive it.
 */
class RouteContextProjector
{
    public function __construct(
        protected ResourceRegistry $registry,
        protected ParticleResourceRegistry $particles,
        protected RealmRegistry $realms,
        protected RouteContextPlan $plan,
    ) {
        // Fail closed on a plan that contradicts itself before any realm is projected: a key cannot be
        // both a both-leaves and an edit-only heavyweight editor (pe17). {@see RouteContextValidator::assertPlan}.
        RouteContextValidator::assertPlan($plan);
    }

    /**
     * The flat RouteContext for one realm: a list leaf for every resource the host's membership
     * list places in that realm, its Frame-owned create leaf and declared single-record twin, plus the
     * realm's resource-less standalone pages. Leaves inherit the realm's guard unless a standalone
     * entry pins its own.
     *
     * @return array<int, RouteContextEntry>
     */
    public function routeContext(string $realm, ?NavContext $context = null): array
    {
        $context ??= new NavContext(
            user: request()->user(),
            request: request(),
            attributes: ['realm' => $realm],
        );

        return $this->admittedRoutes($this->structuralRouteContext($realm), $realm, $context);
    }

    /**
     * Project the router through the same listability and seat decisions as the manifest. A resource
     * the manifest refuses must not retain a client route that can only issue the refused request.
     *
     * @param  array<int, RouteContextEntry>  $entries
     * @return array<int, RouteContextEntry>
     */
    private function admittedRoutes(array $entries, string $realm, NavContext $context): array
    {
        $admitted = [];
        $standalone = [];
        $gates = app(SeatGate::class);
        $visibility = app(ResourceVisibility::class);
        $mountedRealm = $context->request?->route('realm');
        $mountedRealm = is_string($mountedRealm) && $mountedRealm !== '' ? $mountedRealm : null;

        try {
            $definitions = $this->particles->currentRealmProjection($realm)?->byKey
                ?? collect($this->particles->definitions($realm))->keyBy('key')->all();
        } catch (Throwable) {
            $definitions = [];
        }

        foreach ($entries as $entry) {
            if ($entry->resource === null) {
                try {
                    $resolution = $gates->resolve($entry->routeName, $realm);
                    if ($resolution !== null) {
                        $standalone[$entry->routeName] = $gates->allows($resolution, $context->user, $realm);
                    }
                } catch (Throwable) {
                    $standalone[$entry->routeName] = false;
                }

                continue;
            }

            if ($entry->mounts !== 'list') {
                continue;
            }

            $resource = $definitions[$entry->resource] ?? null;
            if ($resource !== null) {
                try {
                    $admitted[$entry->resource] = $visibility->listable($resource, $context->user, $mountedRealm);
                } catch (Throwable) {
                    $admitted[$entry->resource] = false;
                }

                continue;
            }

            try {
                $resolution = $gates->resolve($entry->routeName, $realm);
                if ($resolution !== null) {
                    $admitted[$entry->resource] = $gates->allows($resolution, $context->user, $realm);
                }
            } catch (Throwable) {
                $admitted[$entry->resource] = false;
            }
        }

        return array_values(array_filter(
            $entries,
            fn (RouteContextEntry $entry): bool => $entry->resource === null
                ? ($standalone[$entry->routeName] ?? true)
                : ($admitted[$entry->resource] ?? true),
        ));
    }

    /**
     * The URL each of a realm's leaves actually lives at, keyed by `routeName` — so a nav
     * seat's `href` and the route it points at come from ONE derivation instead of two.
     *
     * ## The shell contributes a segment only in a NON-CENTRAL realm
     *
     * A central realm's mount component registers no shell registry, so its leaves mount FLAT at
     * the realm base whatever they declare; a scoped realm's mount filters the routeContext by
     * shell and nests each leaf under {@see RouteContextPlan::$shellBases}. Deriving that from
     * {@see \Schemastud\Frame\Realm\RealmDefinition::$central} keeps ONE rule instead of a branch
     * per realm — but it is a statement about how two mount components are wired, so a realm that
     * starts (or stops) passing a shell registry must be re-measured here.
     *
     * @return array<string, string> routeName => absolute client path
     */
    public function hrefs(string $realm): array
    {
        $definition = $this->realms->resolve($realm);
        $base = trim($definition->routeBase, '/');

        $hrefs = [];

        foreach ($this->structuralRouteContext($realm) as $entry) {
            $shell = $definition->central ? '' : ($this->plan->shellBases[$entry->shell] ?? '');

            $segments = array_filter(
                [$base, $shell, trim($entry->path, '/')],
                fn (string $segment): bool => $segment !== ''
            );

            $hrefs[$entry->routeName] = '/'.implode('/', $segments);
        }

        return $hrefs;
    }

    /**
     * Build the realm's structural route entries without consulting an actor. Hosts consume this
     * list during route registration, before an HTTP request exists; actor admission belongs only
     * to {@see routeContext()} when the manifest is projected for a viewer.
     *
     * @return array<int, RouteContextEntry>
     */
    public function structuralRouteContext(string $realm): array
    {
        $definition = $this->realms->resolve($realm);
        $guard = $definition->guard;
        $keys = $this->particles->keysForRealm($realm);
        $entries = [];

        // The realm is forwarded explicitly (herd-frame-convergence 17 Q1b). all() is the ADDRESSABLE set, so the
        // presentation filter is ours: an unlabelled typed resource is reachable through Frame's socket but owns no
        // generated page leaf.
        foreach ($this->registry->all($realm) as $resource) {
            if (! $resource->isPresented() || ! in_array($resource->key, $keys, true)) {
                continue;
            }

            array_push($entries, ...$this->resourceLeaves($resource, $guard, $realm));
        }

        foreach ($this->plan->standaloneFor($definition) as $page) {
            $entries[] = new RouteContextEntry(
                routeName: $page['routeName'],
                path: $page['path'],
                shell: $page['shell'] ?? 'app',
                // A standalone page inherits the realm's default guard unless it pins its own.
                guard: $page['guard'] ?? $guard,
                mounts: $page['mounts'],
            );
        }

        return $entries;
    }

    /**
     * The shell keys this projector can emit, and the path segment each mounts at — exposed so a
     * test can pin the emitted shell set against the map {@see hrefs()} derives from, rather than a
     * new shell silently dropping its segment from every href built off it.
     *
     * @return array<string, string>
     */
    public function shells(): array
    {
        return $this->plan->shellBases;
    }

    /**
     * The flat leaves for one resource: its list route, an independent Frame-owned create route,
     * and at most one single-record twin — a heavyweight `widget`, `edit` form, or `detail`.
     * Creation uses an `edit` form (or the declared heavyweight widget) with no record parameter.
     * The resolved create affordance owns that decision independently of show/edit capabilities.
     *
     * The list `routeName` is the resource's DECLARED one (the nav join key); the twin suffixes
     * `.edit` to stay unique. That suffix is POSITIONAL, not a verb — it names "the per-record twin
     * of the list leaf" and is deliberately not derived from `mounts`. `routeName` is documented on
     * {@see RouteContextEntry} as *"stable identity; the RouteRegistry + nav join key"*; deriving it
     * from a capability flag would silently RENAME a route and orphan its binding every time a
     * resource gained or lost `editable`. What renders is `mounts`, which is the slot that varies.
     *
     * The twin is gated on `editable` / `showable`, never on `creatable`: `editable` is documented
     * as governing in-place edit independently of `creatable`, and the generic handler already 405s
     * `update` off it — so gating on `creatable` hands a resource an edit shell whose save the
     * server refuses.
     *
     * The realm's own dashboard resource (`{realm}-dashboard`, realm-dashboards ticket 04) is the one
     * key whose path does NOT follow its stem: the stem would mount the operator dashboard at
     * `/operator/operator-dashboard`, and the realm base already says which realm it is. It mounts at
     * {@see RealmDashboard::PATH} under the realm base unless the host's plan pins a path, and — being
     * `showable: false`, `editable: false` — emits no `:id` twin.
     *
     * @return array<int, RouteContextEntry>
     */
    protected function resourceLeaves(ResourceDefinition $definition, ?string $guard, string $realm = ''): array
    {
        $key = $definition->key;

        // A folded resource contributes no route leaf — its surface is another resource's page.
        if (in_array($key, $this->plan->foldedResources, true)) {
            return [];
        }

        $listRoute = $definition->nav->routeName ?? $key.'.index';

        // The in-shell route STEM — the path segment and the `<stem>.create` and `<stem>.edit` leaves — follows the
        // DECLARED list route, not the resource key. For most resources they are the same word and
        // the fallback keeps it that way; where a registry key normalises differently from the
        // surface it has always lived at, the key and the path are genuinely two facts and
        // deriving the path from the key silently moves the page.
        $stem = str_ends_with($listRoute, '.index')
            ? substr($listRoute, 0, -strlen('.index'))
            : $key;

        // A shelled resource nests its LIST leaf under a hand-written layout at a real path, and
        // does NOT emit create or record leaves — those routes stay hand-written.
        if (isset($this->plan->shelledResources[$key])) {
            $shelled = $this->plan->shelledResources[$key];

            return [new RouteContextEntry(
                routeName: $listRoute,
                path: $shelled['path'],
                shell: $shelled['shell'],
                guard: $guard,
                mounts: 'list',
                resource: $key,
            )];
        }

        // The path may be pinned by host IA while the routeName stays the stem's — `routeName` is
        // documented as stable identity, so only the URL half moves.
        $path = $this->plan->resourcePaths[$key]
            ?? ($realm !== '' && RealmDashboard::isKey($key, $realm) ? RealmDashboard::PATH : $this->sectionOverviewPath($key, $realm) ?? $stem);

        $entries = [new RouteContextEntry(
            routeName: $listRoute,
            path: $path,
            shell: 'app',
            guard: $guard,
            mounts: 'list',
            resource: $key,
        )];

        $widget = $this->plan->heavyweightEditors[$key] ?? null;
        // The create leaf is driven by $widget (both-leaves bindings only). An EDIT-ONLY binding leaves
        // $widget null — so its create leaf keeps the manifest's Frame form — and mounts the heavyweight
        // widget on the `.edit` twin alone, via $editWidget. A both-leaves binding has $editWidget === $widget.
        $editWidget = $widget ?? ($this->plan->editOnlyHeavyweightEditors[$key] ?? null);

        if ($definition->resolvedCreateAffordance() === 'frame') {
            $entries[] = new RouteContextEntry(
                routeName: $stem.'.create',
                path: $path.'/new',
                shell: 'app',
                lazy: $widget !== null,
                guard: $guard,
                mounts: $widget !== null ? 'widget' : 'edit',
                widget: $widget,
                resource: $key,
            );
        }

        if ($editWidget !== null) {
            $entries[] = new RouteContextEntry(
                routeName: $stem.'.edit',
                path: $path.'/:id',
                shell: 'app',
                lazy: true,
                guard: $guard,
                mounts: 'widget',
                widget: $editWidget,
                resource: $key,
            );
        } elseif ($definition->editable) {
            $entries[] = new RouteContextEntry(
                routeName: $stem.'.edit',
                path: $path.'/:id',
                shell: 'app',
                guard: $guard,
                mounts: 'edit',
                resource: $key,
            );
        } elseif ($definition->showable && ! in_array($key, $this->plan->detaillessResources, true)) {
            // `showable` is the server saying `records/{id}` answers even for a read-only INSPECT
            // resource. Without this arm the server answered the record endpoint while the client had
            // no route to ask from.
            //
            // ⚠️ Suppressions live in {@see RouteContextPlan::$detaillessResources}, and adding one
            // is load-bearing rather than cosmetic. Whether an UNBOUND leaf renders generically is
            // realm-asymmetric: a mount component wired with a `mounts` fallback degrades to a
            // read-only shell, while one asserting its route context with the default `unbound:
            // 'throw'` takes the WHOLE realm down at boot — every page, not just this one.
            $entries[] = new RouteContextEntry(
                routeName: $stem.'.edit',
                path: $path.'/:id',
                shell: 'app',
                guard: $guard,
                mounts: 'detail',
                resource: $key,
            );
        }

        return $entries;
    }

    /** A section overview's leaf mounts at its seat's own path (ADR-0222 decision 9); any other key has no answer here. */
    private function sectionOverviewPath(string $key, string $realm): ?string
    {
        if ($realm === '' || ! str_ends_with($key, '-overview') || ! app()->bound(NavSectionRegistry::class)) {
            return null;
        }

        $section = SectionOverview::sectionFor($key, $realm, app(NavSectionRegistry::class));

        return $section === null ? null : SectionOverview::pathFor($section, $this->realms->resolve($realm)->routeBase);
    }
}
