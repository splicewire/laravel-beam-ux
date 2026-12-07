<?php

namespace Splicewire\Beam\Ux\Particle\Backing;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Pagination\CursorPaginator as CursorPaginatorContract;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Pagination\CursorPaginator;
use Schemastud\Frame\Contracts\FrameNavContributor;
use Schemastud\Frame\Contracts\ResourceSummaryProvider;
use Schemastud\Frame\Data\SummaryResponseData;
use Schemastud\Frame\Registry\ResourceDefinition;
use Schemastud\Frame\Registry\WidgetContextProjector;
use Splicewire\Beam\Authorization\ActorPort;
use Splicewire\Beam\Authorization\AuthenticatedActor;
use Splicewire\Beam\Authorization\ResourceVisibility;
use Splicewire\Beam\Dashboard\DashboardParticipation;
use Splicewire\Beam\Dashboard\RailLeaves;
use Splicewire\Beam\Dashboard\RealmDashboard;
use Splicewire\Beam\Dashboard\SectionOverview;
use Splicewire\Beam\Nav\NavSection;
use Splicewire\Beam\Nav\NavSectionRegistry;
use Splicewire\Beam\Particle\Backing\Unpaged;
use Splicewire\Beam\Particle\ListRouteName;
use Splicewire\Beam\Particle\ParticleResourceRegistry;
use Splicewire\Beam\Particle\Registry\ResourceRegistryBacking;
use Splicewire\Beam\Realm\RealmRegistry;
use Splicewire\Beam\Ux\Data\DashboardCardRowData;
use Splicewire\Beam\Ux\Enums\DashboardCardContext;
use Splicewire\Beam\Ux\Frame\FrameResourcesInvocable;
use Splicewire\Beam\Ux\Frame\RouteContextProjector;
use Throwable;

/**
 * One realm's dashboard as a resource — the cards of the realm's rail-seated resources, then the realm's
 * remaining product rail destinations drawn as jump-to tiles, one {@see DashboardCardRowData} each (realm-dashboards ticket 04,
 * executing the otb-ui-frontier-sidebar DESIGN-01 ruling that a dashboard is a read-only resource).
 *
 * The template is {@see ResourceRegistryBacking}: model-less, streams-only, actor-filtered, in-memory
 * cursor. It carries the REALM, and that is why it is an instance backing: frame's resource socket is
 * mounted once and realm-blind, so the realm cannot be read off the request — it is derived from the
 * dashboard resource's own membership, which is exactly one realm.
 *
 * ## Which resources become cards
 *
 * For every registered resource in the realm ({@see ParticleResourceRegistry::keysForRealm()}), in this
 * order, each a reason to DROP the row rather than throw:
 *
 *  1. the actor may not LIST it ({@see ResourceVisibility::listable()} — `viewAny` for a model-backed
 *     resource with a policy, beam's read guard for a policy-less one, the declared read gate for a
 *     model-less one, never a null actor for a model-less one);
 *  2. the host does not mount its list route (its route name names no leaf in the realm's router
 *     projection) — a package cannot 500 a host's dashboard by naming a resource the host never placed;
 *  3. it is not ON the dashboard ({@see DashboardParticipation::contextFor()} — the ONE rule, shared with
 *     beam's `DashboardTierAudit`): it declares `summary`/`overview` or has a seated custom
 *     summary provider; rail presence alone makes a tile, and Developer leaves are excluded;
 *  4. its summary provider declines, or names no provider — an honest absence, never an invented zero.
 *
 * "The rail" is the PROJECTED navigation for this actor — the bound `FrameNavContributor::contributeNav()`, the
 * tree the rail renders — so a resource a host seats through a section's static children (the beam
 * starter's `users`/`teams`, which declare no `section:`) is on the dashboard exactly when it is in the
 * rail. The same walk yields the tiles, so a card and a tile cannot disagree about what the rail holds.
 *
 * ## Two gates, both written down
 *
 * The dashboard's OWN read gate is the realm gate's ability, declared as its `policy:`
 * ({@see RealmDashboard::abilityFor()}); frame's access gate asks it before this backing ever runs. The
 * SECOND gate is per row, above: a card exists only for a resource the actor may be shown in the rail,
 * so the dashboard cannot become the bypass around the visibility that hides a resource from the nav.
 * The realm gate is not re-asked per row — every row is a resource of the same realm the actor already
 * opened.
 *
 * ## One sort, one page
 *
 * Cards sort once by `navOrder` (nulls last) then label, exactly as the rail does; tiles follow every card
 * in the rail's own walk order (a tile's `navOrder` IS its rail index). A card whose resource declares NO
 * `navOrder` takes the rail index of the leaf that admitted it, so the cards read in the rail's order too
 * — the reference host's `users`/`teams` declare none, and a label fallback read them `teams, users` while
 * their own tiles read `Users, Teams`. The page is {@see Unpaged}: a
 * dashboard is one screen, its population is bounded by the realm's resource count, and the handler
 * envelopes it so neither the request's `perPage` nor frame's `per_page` can land a card on a second page.
 *
 * ## Never an empty page for a signed-in viewer
 *
 * When the viewer has no card and no tile, the page is ONE `welcome` row ({@see DashboardWelcome}): a
 * first-run panel for someone on no team, a softer "nothing here yet" otherwise. It is emitted only in
 * that absence, so a populated dashboard is byte-identical to what it was.
 *
 * ## No detail, by declaration
 *
 * The resource is `showable: false` and this backing resolves nothing: a card is a projection of ANOTHER
 * resource, whose own list is the place to open it. The handler refuses the detail read on the flag.
 *
 * ## Hrefs come from the router projection, not from the key
 *
 * A card's `href` is the leaf its resource's list route name names in {@see RouteContextProjector::hrefs()}
 * — the ONE derivation {@see FrameResourcesInvocable} also reads — so the card and the rail seat cannot
 * point at two different URLs. The summary payload itself carries no href (frame's socket is realm-blind).
 *
 * ## A section's overview is this same dashboard, confined (ADR-0222 decision 9)
 *
 * Carrying a `section`, it reads only that seat's subtree of the projected rail, under every rule above: a card exists only
 * for a resource whose leaf the host's own stages left in that subtree. With no seat on this reader's rail it is empty. A realm's dashboard instead draws each flagged seat as one tile and no cards from that section. With no
 * flagged seat in the realm both new branches are empty, so an unflagged dashboard's output does not change.
 */
class DashboardBacking implements Unpaged
{
    public function __construct(
        public readonly string $realm,
        public readonly ?string $section = null,
    ) {}

    /**
     * Every row, one page. `$filters` is ignored (the backing declares no filter vocabulary) and `$perPage` by the
     * {@see Unpaged} contract. A cursor is accepted only so the contract is honoured: any cursor restarts
     * the single page.
     */
    public function records(array $filters, ?string $cursor, int $perPage): CursorPaginatorContract
    {
        $rows = $this->rows();

        return new CursorPaginator($rows, max(1, count($rows)), null, ['parameters' => ['id']]);
    }

    /**
     * The realm's card rows then its tile rows, in the one sorted order.
     *
     * ⚠️ Deliberately NOT memoized on this object. Unlike a class-string backing, which the resolver
     * constructs per request, this INSTANCE lives inside the registry's declaration for the life of the
     * process — a memo here would serve the first actor's rows to every later request (a long-running
     * worker, or one test's staff actor to the next test's member). Every call reads the actor afresh.
     *
     * @return list<DashboardCardRowData>
     */
    public function rows(): array
    {
        $container = Container::getInstance();

        if ($container->make(RealmRegistry::class)->tryResolve($this->realm) === null) {
            return [];
        }

        $items = $this->navItems($container);
        $rail = RailLeaves::fromNavItems($this->scopedItems($container, $items));
        $cards = $this->cards($container, $rail, $items);
        $rows = [...$cards, ...$this->tiles($rail, array_column($cards, 'href'))];

        // Nothing for this viewer: the one welcome row instead of an empty list — see DashboardWelcome.
        // A guest gets nothing (the dashboard's own gate refuses one before the socket reaches here).
        if ($rows === []) {
            // The first-run panel is the realm's front door. An overview is one section's page, and empty means this
            // reader's rail holds nothing in that section, so it offers no panel.
            if ($this->section !== null) {
                return [];
            }

            $actor = $this->actor($container);

            return $actor === null ? [] : [$container->make(DashboardWelcome::class)->row($actor)];
        }

        // ONE sort: tiles after every card, then navOrder (undeclared trails), then label. Stable, so
        // rows tied on all three keep their build order.
        usort($rows, fn (DashboardCardRowData $a, DashboardCardRowData $b): int => [
            $a->isTile(),
            $a->navOrder ?? PHP_INT_MAX,
            mb_strtolower($a->label),
        ] <=> [
            $b->isTile(),
            $b->navOrder ?? PHP_INT_MAX,
            mb_strtolower($b->label),
        ]);

        return $rows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items  the realm's whole projected nav tree
     * @return list<DashboardCardRowData>
     */
    private function cards(Container $container, RailLeaves $rail, array $items): array
    {
        $particles = $container->make(ParticleResourceRegistry::class);
        $visibility = $container->make(ResourceVisibility::class);
        // frame-foundation 89: frame's projector is GIVEN to the participation rule, taken from the container like every
        // other collaborator here (this backing is a boot-time value object, so its constructor cannot receive it).
        $projector = $container->make(WidgetContextProjector::class);
        $actor = $this->actor($container);
        $hrefs = $this->hrefs($container);
        $confined = $this->confinedSections($container, $items, $hrefs);

        $cards = [];
        $seen = [];

        foreach ($particles->keysForRealm($this->realm) as $key) {
            if (RealmDashboard::isKey($key, $this->realm) || isset($confined['overviews'][$key]) || ! $particles->find($key)?->isPresented()) {
                continue;
            }

            try {
                $definition = $particles->definition($key, $this->realm);
            } catch (Throwable) {
                continue; // a declaration this request cannot project is a row it must not show
            }

            if (! $visibility->listable($definition, $actor)) {
                continue;
            }

            $href = $hrefs[ListRouteName::of($definition)] ?? null;

            if ($href === null || isset($seen[$href])) {
                continue; // the host mounts no list route for it — drop, never throw
            }

            if (! $this->inScope($definition, $href, $confined)) {
                continue;
            }

            $context = DashboardParticipation::contextFor($definition, $rail, $href, $seat, $projector);

            if ($context === null) {
                continue;
            }

            $summary = $this->summarize($container, $definition);

            if ($summary === null) {
                continue;
            }

            $seen[$href] = true;
            $cards[] = new DashboardCardRowData(
                id: $context.':'.$key,
                context: DashboardCardContext::from($context),
                label: $summary->label,
                icon: $summary->icon ?? $definition->nav->icon,
                href: $href,
                // A declared `navOrder` wins. With none declared, the card takes the index of the rail
                // leaf that admitted it — the SAME leaf the tile is drawn from — so a card and its tile
                // cannot read in two different orders. Null only for a resource on the dashboard by
                // declaration alone, which sits in no leaf and therefore has no rail position.
                navOrder: $definition->nav->navOrder ?? $seat?->index,
                resource: $key,
                summary: $summary,
            );
        }

        return $cards;
    }

    /**
     * The resource's summary through its declared provider — resolved exactly as frame's
     * {@see \Schemastud\Frame\Summary\ResourceSummaries} resolves it, minus the HTTP aborts: a resource
     * naming no provider, a provider that declines, or one that throws is a dropped row. A throwing
     * provider is reported, not swallowed silently — the dashboard stays up and the host's log says why a
     * card is missing.
     *
     * "Stays up" includes the request's open database transactions. On PostgreSQL a failed statement
     * aborts the enclosing transaction, so a provider whose query throws, caught here, used to leave every
     * later query of the request refused with `25P02 current transaction is aborted` — the dashboard 500ed
     * on the NEXT card or gate check instead of dropping one row. Measured at laravel-tower-starter, whose
     * operator rail seats `conduits`, a tenant table its central test schema does not carry. Each provider
     * therefore runs inside a savepoint on every connection that already has a transaction open, and a
     * throw rolls back to it. With no transaction open (an ordinary request) nothing is issued.
     */
    private function summarize(Container $container, ResourceDefinition $definition): ?SummaryResponseData
    {
        if ($definition->summaryProvider === null) {
            return null;
        }

        try {
            $provider = $container->make($definition->summaryProvider);

            if (! $provider instanceof ResourceSummaryProvider) {
                return null;
            }

            return $this->withinSavepoints($container, fn (): ?SummaryResponseData => $provider->summary($definition));
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function withinSavepoints(Container $container, Closure $callback): mixed
    {
        $open = array_values(array_filter(
            $container->make('db')->getConnections(),
            fn (ConnectionInterface $connection): bool => $connection->transactionLevel() > 0,
        ));

        foreach ($open as $connection) {
            $connection->beginTransaction();
        }

        try {
            $result = $callback();
        } catch (Throwable $e) {
            foreach (array_reverse($open) as $connection) {
                $connection->rollBack();
            }

            throw $e;
        }

        foreach (array_reverse($open) as $connection) {
            $connection->commit();
        }

        return $result;
    }

    /**
     * The realm's navigation for this actor — the contributed, gated, pruned tree, in walk order. Read through the same
     * contributor the manifest uses, so a tile exists exactly where a rail entry does, and a card's "seated" reading is the
     * rail the actor sees. Empty when the realm has no navigation or it cannot be built (reported, not thrown: the cards
     * that declare themselves survive).
     *
     * @return array<int, array<string, mixed>>
     */
    private function navItems(Container $container): array
    {
        // A host with frame nav switched off binds no contributor: no rail, and nothing to report on every render (build.qa).
        if (! $container->bound(FrameNavContributor::class)) {
            return [];
        }

        try {
            $nav = $container->make(FrameNavContributor::class)->contributeNav($this->realm);
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        return $nav['nav']['items'] ?? [];
    }

    /**
     * What this page's rail is read from: an overview's seat's children, or, for a realm's dashboard, the tree with each
     * flagged seat cut down to its own leaf, which draws it as one tile.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function scopedItems(Container $container, array $items): array
    {
        if ($this->section !== null) {
            return $this->seatSubtree($items, SectionOverview::routeNameFor($this->realm, $this->section));
        }

        // A flagged seat is at most one destination on the realm's dashboard, under either of its names. A soft-locked
        // seat keeps `{key}.section` and its children stay in the tree: collapsed it would be a tile linking past the lock,
        // so a locked one draws nothing here and the rail alone shows the lock (review 03r2 Spec F1; charter ruling A2).
        $routes = [];
        foreach ($this->flagged($container) as $section) {
            $routes[SectionOverview::routeNameFor($this->realm, $section)] = true;
            $routes[$section.'.section'] = true;
        }

        return $routes === [] ? $items : $this->collapsed($items, $routes);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<string, true>  $routes  a flagged seat's names: each collapses to its own leaf, or goes when locked
     * @return array<int, array<string, mixed>>
     */
    private function collapsed(array $items, array $routes): array
    {
        $kept = [];

        foreach ($items as $node) {
            $flagged = isset($routes[$node['routeName'] ?? '']);

            if ($flagged && ($node['locked'] ?? null) !== null) {
                continue;
            }

            $children = is_array($node['children'] ?? null) ? $node['children'] : [];
            $kept[] = [...$node, 'children' => $flagged ? [] : $this->collapsed($children, $routes)];
        }

        return $kept;
    }

    /**
     * The seat bound to this route with everything under it, and the path of ancestors down to it, or nothing.
     *
     * The ancestors are kept, each holding only that path, because a leaf's classification is inherited: a seat drawn in
     * the Developer zone sits under `developer.section`, and {@see RailLeaves::fromNavItems()} marks its leaves Developer
     * only by walking down from there. Selecting the bare children would make them product leaves on the overview
     * (review 03r2, Standards F1). Ancestors and the seat have children, so none of them is a leaf. A seat with no
     * children is one, and it is this overview's own route, which {@see tiles()} already leaves out.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function seatSubtree(array $items, string $route): array
    {
        foreach ($items as $node) {
            if (($node['routeName'] ?? null) === $route) {
                return [$node];
            }

            $path = $this->seatSubtree(is_array($node['children'] ?? null) ? $node['children'] : [], $route);

            if ($path !== []) {
                return [[...$node, 'children' => $path]];
            }
        }

        return [];
    }

    /**
     * The realm's flagged sections, as what a card must be checked against: each one's own rail and the overview keys,
     * which draw no card on any page.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<string, string>  $hrefs  routeName => leaf href, from {@see RouteContextProjector::hrefs()}
     * @return array{overviews: array<string, true>, rails: array<string, RailLeaves>, statics: array<string, list<array{routeName: ?string, href: ?string}>>}
     */
    private function confinedSections(Container $container, array $items, array $hrefs): array
    {
        $confined = ['overviews' => [], 'rails' => [], 'statics' => []];

        foreach ($this->flaggedSeats($container) as $section) {
            $confined['overviews'][SectionOverview::keyFor($this->realm, $section->key)] = true;
            $confined['rails'][$section->key] = RailLeaves::fromNavItems($this->seatSubtree($items, SectionOverview::routeNameFor($this->realm, $section->key)));
            $confined['statics'][$section->key] = array_map(fn (array $row): array => [
                'routeName' => $row['routeName'] ?? null,
                // The collector's rule: the mounted leaf of a named route, else the authored href. A stale fallback beside a
                // mounted route names nothing this row seats (review 03r2, Spec F2).
                'href' => (isset($row['routeName']) ? $hrefs[$row['routeName']] ?? null : null) ?? ($row['href'] ?? null),
            ], $section->static);
        }

        return $confined;
    }

    /**
     * Whether a resource may draw a card on this page (owner ruling 2026-11-09).
     *
     * - **On an overview,** only a resource whose leaf the real projected rail put in this seat's subtree. A resource that
     *   declares the section but whose leaf a host stage removed draws nothing, so the page shows exactly what the reader's
     *   rail shows, and nothing here re-asks a stage.
     * - **On a realm's dashboard,** anything outside a flagged section. A resource belongs to one by declaring it, by being
     *   named in the seat's own static rows, or by sitting in the seat's projected subtree. The first two are declarations,
     *   so a resource a stage took off the rail still stays off this page rather than reappearing as a loose card.
     *
     * @param  array{rails: array<string, RailLeaves>, statics: array<string, list<array{routeName: ?string, href: ?string}>>}  $confined
     */
    private function inScope(ResourceDefinition $definition, string $href, array $confined): bool
    {
        $routeName = ListRouteName::of($definition);

        if ($this->section !== null) {
            return ($confined['rails'][$this->section] ?? null)?->find($routeName, $href) !== null;
        }

        foreach ($confined['rails'] as $section => $rail) {
            if ($definition->nav->section === $section || $rail->find($routeName, $href) !== null) {
                return false;
            }

            foreach ($confined['statics'][$section] ?? [] as $row) {
                if ($row['routeName'] === $routeName || ($row['href'] !== null && '/'.trim((string) $row['href'], '/') === '/'.trim($href, '/'))) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @return list<string> the keys of the realm's flagged seats; empty on most hosts, which is what leaves them unchanged */
    private function flagged(Container $container): array
    {
        return array_map(fn (NavSection $section): string => $section->key, $this->flaggedSeats($container));
    }

    /** @return list<NavSection> the realm's flagged seats */
    private function flaggedSeats(Container $container): array
    {
        if (! $container->bound(NavSectionRegistry::class)) {
            return [];
        }

        return SectionOverview::flagged($this->realm, $container->make(NavSectionRegistry::class));
    }

    /**
     * The remaining product rail as tiles — excluding card hrefs and the dashboard's own, `navOrder` stamped with the leaf's walk
     * index so the tiles read in the rail's order. The seats themselves are headers, not destinations,
     * so they draw no tile.
     *
     * @param  list<string>  $cardHrefs
     * @return list<DashboardCardRowData>
     */
    private function tiles(RailLeaves $rail, array $cardHrefs): array
    {
        $own = $this->section === null
            ? RealmDashboard::routeNameFor($this->realm)
            : SectionOverview::routeNameFor($this->realm, $this->section);
        $tiles = [];
        $seen = array_fill_keys($cardHrefs, true);

        foreach ($rail->leaves as $leaf) {
            if ($leaf->routeName === $own || $leaf->developer || isset($seen[$leaf->href])) {
                continue;
            }

            $seen[$leaf->href] = true;
            $tiles[] = new DashboardCardRowData(
                id: DashboardCardRowData::CONTEXT_NAV.':'.($leaf->routeName ?? $leaf->href),
                context: DashboardCardContext::Nav,
                label: $leaf->title,
                icon: $leaf->icon,
                href: $leaf->href,
                navOrder: $leaf->index,
            );
        }

        return $tiles;
    }

    /**
     * `routeName => href` for the realm's leaves — the same join {@see FrameResourcesInvocable} reads. An
     * empty map when the projection cannot be built (frame's registry port unbound at a host that never
     * mounts the manifest): every card then drops as unmounted, which is the honest reading.
     *
     * @return array<string, string>
     */
    private function hrefs(Container $container): array
    {
        try {
            return $container->make(RouteContextProjector::class)->hrefs($this->realm);
        } catch (Throwable) {
            return [];
        }
    }

    private function actor(Container $container): ?Authenticatable
    {
        return AuthenticatedActor::from($container->make(ActorPort::class));
    }
}
