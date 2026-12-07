<?php

namespace Splicewire\Beam\Ux\Tests;

use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Pagination\CursorPaginator as Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Rushing\PermissionCascade\Contracts\EntitlementResolver;
use Rushing\PermissionCascade\PermissionCascadeServiceProvider;
use Schemastud\Frame\Attributes\Overview;
use Schemastud\Frame\Attributes\Summary;
use Schemastud\Frame\Contracts\ResourceSummaryProvider;
use Schemastud\Frame\Data\SummaryFigureData;
use Schemastud\Frame\Data\SummaryResponseData;
use Schemastud\Frame\FrameServiceProvider;
use Schemastud\Frame\Registry\ResourceDefinition;
use Spatie\LaravelData\Data;
use Splicewire\Beam\Authorization\SeatGate;
use Splicewire\Beam\Dashboard\RealmDashboard;
use Splicewire\Beam\Nav\NavAudience;
use Splicewire\Beam\Nav\NavSection;
use Splicewire\Beam\Nav\NavSectionRegistry;
use Splicewire\Beam\Particle\Backing\StreamsRecords;
use Splicewire\Beam\Particle\ParticleResource;
use Splicewire\Beam\Particle\ParticleResourceRegistry;
use Splicewire\Beam\Realm\RealmRegistry;
use Splicewire\Beam\Ux\Data\DashboardCardRowData;
use Splicewire\Beam\Ux\Data\DashboardWelcomeData;
use Splicewire\Beam\Ux\Frame\RouteContextPlan;
use Splicewire\Beam\Ux\Particle\Backing\DashboardBacking;
use Splicewire\Beam\Ux\Particle\Backing\DashboardWelcome;
use Splicewire\Beam\Ux\Tests\Fixtures\FakeEntitlementResolver;

/**
 * The `{realm}-dashboard` resource beam-ux registers per realm (realm-dashboards ticket 04), asserted
 * at the highest seam: the frame socket's rows for a given actor, and the manifest that carries the
 * resource, its router leaf, its nav leaf and its render contexts.
 *
 * ⚠️ **Every drop rule has a fixture that would be a row without it.** `declined` is seated and mounted
 * but its provider declines; `hidden` is seated and would count but opts out; `orphan` is seated and
 * summarizable but the host folds its route; `unseated` is summarizable, mounted and undeclared. A
 * backing that skipped any one rule shows one extra card, and the exact-key assertion catches it.
 */
class RealmDashboardTest extends TestCase
{
    private FakeEntitlementResolver $entitlements;

    /**
     * Frame's provider is APPENDED, as the other frame-aware suites here do — the order that used to turn
     * the member's 403 below into a 200 over a green suite, because frame's register() bound its
     * permit-everything `OpenResourceAccessGate` after beam's realm gate. Beam now re-binds on `booted()`
     * when frame's default won ({@see RealmDashboardRegistrationTest} pins it), so this suite deliberately
     * runs in the order that was the trap.
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), FrameServiceProvider::class, PermissionCascadeServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:']);
        $app['config']->set('frame.middleware', []);

        // The operator realm is central: with no declared gate its resources — and so its dashboard —
        // are gated on `entitlement:os.operate`, an ability beam defines at boot from the known key
        // universe against whatever resolver is bound. The fake is bound BEFORE boot so the ability
        // exists; which keys it answers is set per test.
        $app['config']->set('app.entitlements', ['os.operate' => [], 'ux.site.author' => []]);
        $app->instance(EntitlementResolver::class, $this->entitlements = new FakeEntitlementResolver);

        // The manifest is realm-blind at this host (no per-realm mount), so the contributor reads the
        // realm off this default — asserted on the manifest below.
        $app['config']->set('beam.ux.frame_nav.default_realm', 'operator');
        $app['config']->set('frame.realms', [
            'operator' => ['gizmos', 'streams', 'declined', 'hidden', 'orphan', 'unseated', 'optin', 'members', 'saved-filters'],
            'tenant' => ['saved-filters'],
        ]);
    }

    /**
     * The operator surface, mounted as a host mounts its SPA shell: one GET answering every path under the realm.
     * The nav's leaves are SPA routes, and the IA invariants' I4 (UX-06) asks the router whether each one is served.
     */
    protected function defineRoutes($router): void
    {
        $router->get('operator/{path?}', fn () => 'operator shell')->where('path', '.*')
            ->defaults(SeatGate::OPEN_TO_MEMBERS, true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('dash_gizmos', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        DashGizmo::create(['name' => 'a']);
        DashGizmo::create(['name' => 'b']);
        DashGizmo::create(['name' => 'c']);

        // A seat for `platform` in the operator realm, so "nav-seated" has something to be true of.
        $this->app->make(NavSectionRegistry::class)->register(
            new NavSection(key: 'platform', realm: 'operator', label: 'Platform', icon: 'Server', href: '/platform', order: 10, entitlement: null, permission: null, audience: NavAudience::Product),
            by: self::class,
        );

        // The reference host's shape: a seat whose STATIC child names a resource declaring no `section:`.
        // "Nav-seated" means "a leaf of the rail resolves to it", so `members` is on the dashboard.
        $this->app->make(NavSectionRegistry::class)->register(
            new NavSection(
                key: 'people', realm: 'operator', label: 'People', icon: 'Users', href: '/people', order: 20,
                entitlement: null, permission: null,
                audience: NavAudience::Product,
                static: [['title' => 'Members', 'href' => '/operator/members', 'routeName' => 'members.index']],
            ),
            by: self::class,
        );

        // `orphan` is FOLDED out of the router: it is seated and summarizable, and the host mounts no
        // route for it — the drop that must not be a throw.
        $this->app->bind(RouteContextPlan::class, fn (): RouteContextPlan => new RouteContextPlan(foldedResources: ['orphan']));

        $registry = $this->app->make(ParticleResourceRegistry::class);

        // Seated, model-backed, default provider: one `total` figure counted through the index query.
        $registry->register(new ParticleResource(
            key: 'gizmos', backing: DashGizmo::class, data: DashGizmoData::class, label: 'Gizmos', icon: 'box', section: 'platform', navOrder: 2, readOnly: true,
        ), by: self::class);

        // Seated, streams-only, CUSTOM provider: figures the default could never count.
        $registry->register(new ParticleResource(
            key: 'streams', backing: DashFeed::class, data: DashGizmoData::class, label: 'Streams', icon: 'radio', section: 'platform', navOrder: 1, readOnly: true,
            summaryProvider: DashFeedSummaryProvider::class,
        ), by: self::class);

        // Seated, streams-only, DEFAULT provider: declines — an honest absence, not a zero card.
        $registry->register(new ParticleResource(
            key: 'declined', backing: DashFeed::class, data: DashGizmoData::class, label: 'Declined', section: 'platform', navOrder: 3, readOnly: true,
        ), by: self::class);

        // Seated and countable, but the Data class says `#[Summary(false)]`.
        $registry->register(new ParticleResource(
            key: 'hidden', backing: DashGizmo::class, data: DashOptedOutData::class, label: 'Hidden', section: 'platform', navOrder: 4, readOnly: true,
        ), by: self::class);

        // Seated and countable; the host folds its route.
        $registry->register(new ParticleResource(
            key: 'orphan', backing: DashGizmo::class, data: DashGizmoData::class, label: 'Orphan', section: 'platform', navOrder: 5, readOnly: true,
        ), by: self::class);

        // Countable and mounted, but neither seated nor declared: not on the dashboard.
        $registry->register(new ParticleResource(
            key: 'unseated', backing: DashGizmo::class, data: DashPlainData::class, label: 'Unseated', navOrder: 0, readOnly: true,
        ), by: self::class);

        // Unseated but declares `overview`: opted in, and drawn in the overview context.
        $registry->register(new ParticleResource(
            key: 'optin', backing: DashGizmo::class, data: DashOverviewData::class, label: 'Opted in', icon: 'eye', readOnly: true,
        ), by: self::class);

        // No `section:`, no declaration, no navOrder — in the rail only through the `people` seat's static
        // child above. The same shape as `unseated`, minus the static: the static is what seats it.
        $registry->register(new ParticleResource(
            key: 'members', backing: DashGizmo::class, data: DashGizmoData::class, label: 'Members', icon: 'user', readOnly: true,
        ), by: self::class);
    }

    private function staff(): User
    {
        $this->entitlements->keys = ['os.operate'];

        return (new User)->forceFill(['id' => 7]);
    }

    private function member(): User
    {
        $this->entitlements->keys = [];

        return (new User)->forceFill(['id' => 8]);
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $query = ''): array
    {
        return $this->getJson('frame/resources/operator-dashboard'.$query)->assertOk()->json('data');
    }

    // ---------------------------------------------------------------- registration

    public function test_every_registered_realm_gets_a_dashboard_resource_that_is_a_member_of_that_realm_only(): void
    {
        $registry = $this->app->make(ParticleResourceRegistry::class);

        foreach (array_keys($this->app->make(RealmRegistry::class)->all()) as $realm) {
            $key = RealmDashboard::keyFor($realm);

            $this->assertTrue($registry->has($key), "no dashboard registered for realm [{$realm}]");
            $this->assertSame([$realm], $registry->realmsFor($key));
            $this->assertInstanceOf(DashboardBacking::class, $registry->find($key)->backing);
            $this->assertSame($realm, $registry->find($key)->backing->realm);
        }

        // The read gate is the realm gate's ability, written on the declaration: `entitlement:os.operate`
        // for the central realm and a realm-specific ability for a realm that declares no entitlement.
        $this->assertSame('entitlement:os.operate', $registry->find('operator-dashboard')->policy);
        $this->assertSame(RealmDashboard::openAbilityFor('tenant'), $registry->find('tenant-dashboard')->policy);
    }

    public function test_the_open_realm_abilities_keep_tenant_and_site_scoped_while_user_is_actor_scoped(): void
    {
        $actor = $this->member();
        $otherTeam = new DashTeam(seats: [99]);
        $this->app['config']->set('beam.accounts.teams.resolver', fn () => $otherTeam);

        $this->actingAs($actor);
        Gate::define('ux.site.author', fn (?User $user = null): bool => $user !== null);

        $this->getJson('frame/resources/tenant-dashboard')->assertForbidden();
        $this->getJson('frame/resources/site-dashboard')->assertForbidden();
        $this->getJson('frame/resources/user-dashboard')->assertOk();

        $actorsTeam = new DashTeam(seats: [8]);
        $this->app['config']->set('beam.accounts.teams.resolver', fn () => $actorsTeam);

        $this->getJson('frame/resources/tenant-dashboard')->assertOk();
        $this->getJson('frame/resources/site-dashboard')->assertOk();

        Gate::define('ux.site.author', fn (): bool => false);
        $this->getJson('frame/resources/site-dashboard')->assertForbidden();
    }

    public function test_dashboard_destinations_are_unique_and_undeclared_resources_are_tiles(): void
    {
        $this->app->make(ParticleResourceRegistry::class)->register(new ParticleResource(
            key: 'gizmos', backing: DashGizmo::class, data: DashPlainData::class, label: 'Gizmos',
            section: 'platform', navOrder: 2, readOnly: true,
        ), by: self::class);
        $this->actingAs($this->staff());
        $rows = $this->rows();
        $hrefs = array_column($rows, 'href');
        $this->assertSame($hrefs, array_values(array_unique($hrefs)));
        $gizmos = array_values(array_filter($rows, fn ($row) => $row['href'] === '/operator/gizmos'));
        $this->assertCount(1, $gizmos);
        $this->assertSame('nav', $gizmos[0]['context']);
    }

    public function test_developer_destinations_never_become_cards_or_tiles_and_duplicate_links_collapse(): void
    {
        $this->app->instance(\Schemastud\Frame\Contracts\FrameNavContributor::class, new class implements \Schemastud\Frame\Contracts\FrameNavContributor
        {
            public function contributeNav(?string $realm = null): array
            {
                return ['nav' => ['items' => [
                    ['title' => 'Developer', 'routeName' => 'developer.section', 'zone' => 'meta', 'children' => [
                        ['title' => 'Overview', 'href' => '/operator/optin', 'routeName' => 'optin.index'],
                        ['title' => 'Gizmos', 'href' => '/operator/gizmos', 'routeName' => 'gizmos.index'],
                        ['title' => 'Tool', 'href' => '/dev-tool'],
                    ]],
                    ['title' => 'Guide', 'href' => '/guide'],
                    ['title' => 'Same guide', 'href' => '/guide'],
                ]]];
            }
        });
        $this->actingAs($this->staff());
        $hrefs = array_column($this->rows(), 'href');
        $this->assertNotContains('/operator/optin', $hrefs);
        $this->assertNotContains('/operator/gizmos', $hrefs);
        $this->assertNotContains('/dev-tool', $hrefs);
        $this->assertSame(1, count(array_filter($hrefs, fn ($href) => $href === '/guide')));
    }

    // ---------------------------------------------------------------- rows per actor

    public function test_a_staff_actor_sees_one_card_per_seated_or_opted_in_resource_in_nav_order_then_the_tiles(): void
    {
        $this->actingAs($this->staff());

        $rows = $this->rows();

        // Cards: streams (1), gizmos (2), then members and opted in (undeclared ⇒ last, by label). Not
        // declined (provider declines), hidden (opt-out), orphan (unmounted), unseated (undeclared, in no
        // rail leaf).
        $this->assertSame(
            ['streams', 'gizmos', 'members', 'optin'],
            array_column(array_filter($rows, fn (array $row): bool => $row['context'] !== 'nav'), 'resource'),
        );

        $byResource = array_column($rows, null, 'resource');

        $this->assertSame('summary', $byResource['gizmos']['context']);
        $this->assertSame('/operator/gizmos', $byResource['gizmos']['href']);
        $this->assertSame(2, $byResource['gizmos']['navOrder']);
        $this->assertSame('Gizmos', $byResource['gizmos']['label']);
        $this->assertSame('box', $byResource['gizmos']['icon']);
        $this->assertSame([['key' => 'total', 'label' => 'Gizmos', 'value' => 3, 'tone' => null]], $byResource['gizmos']['summary']['figures']);
        $this->assertArrayNotHasKey('href', $byResource['gizmos']['summary'], 'the summary payload is realm-blind; the href is the row\'s');

        $this->assertSame('summary', $byResource['streams']['context']);
        $this->assertSame('open', $byResource['streams']['summary']['figures'][0]['key']);

        // `overview` is chosen when declared, and only then.
        $this->assertSame('overview', $byResource['optin']['context']);

        // The static-child resource: a summary card, href from the router leaf its route name names. It
        // declares no `navOrder`, so the card takes the index of the rail leaf that admitted it — 5, the
        // same number its own tile carries below.
        $this->assertSame('summary', $byResource['members']['context']);
        $this->assertSame('/operator/members', $byResource['members']['href']);
        $this->assertSame(5, $byResource['members']['navOrder']);

        // Tiles follow every card, in the RAIL's order (platform at 10: streams 1, gizmos 2, declined 3,
        // hidden 4; then people at 20: Members) — not alphabetical. Minus the dashboard's own leaf.
        $tiles = array_values(array_filter($rows, fn (array $row): bool => $row['context'] === 'nav'));
        $this->assertNotEmpty($tiles);
        $this->assertSame(count($rows) - 4, count($tiles));
        $this->assertSame(array_slice($rows, 4), $tiles, 'every tile is after every card');
        $this->assertSame(['Declined', 'Hidden'], array_column($tiles, 'label'));
        // Index 0 of the walk is the dashboard's own leaf, which draws no tile.
        $this->assertSame([3, 4], array_column($tiles, 'navOrder'), 'a tile\'s navOrder is its rail index');
        $this->assertSame('/operator/declined', array_column($tiles, 'href', 'label')['Declined']);
        $this->assertNull($tiles[0]['summary']);
        $this->assertNull($tiles[0]['resource']);
        $this->assertNotContains('/operator/dashboard', array_column($tiles, 'href'));
    }

    /**
     * The order a card with NO declared `navOrder` sorts at is the rail's, not the label's — measured at
     * the beam starter, where `users` and `teams` declare none and reach the rail as a seat's static
     * children: the cards read `teams, users` while the tiles for the SAME two resources read
     * `Users, Teams`. The fixture reproduces that shape deliberately anti-alphabetically (rail `Zulu`
     * then `Alpha`), and `charlie` is last in the rail while declaring `navOrder: 0`, so a declared
     * order still wins over the seat it sits in.
     */
    public function test_cards_with_no_declared_nav_order_follow_the_rail_and_a_declared_nav_order_still_wins(): void
    {
        $this->app->make(NavSectionRegistry::class)->register(
            new NavSection(
                key: 'vault', realm: 'operator', label: 'Vault', icon: 'Archive', href: '/vault', order: 30,
                entitlement: null, permission: null,
                audience: NavAudience::Product,
                static: [
                    ['title' => 'Zulu', 'href' => '/operator/zulu', 'routeName' => 'zulu.index'],
                    ['title' => 'Alpha', 'href' => '/operator/alpha', 'routeName' => 'alpha.index'],
                    ['title' => 'Charlie', 'href' => '/operator/charlie', 'routeName' => 'charlie.index'],
                ],
            ),
            by: self::class,
        );

        $registry = $this->app->make(ParticleResourceRegistry::class);

        foreach ([['zulu', 'Zulu', null], ['alpha', 'Alpha', null], ['charlie', 'Charlie', 0]] as [$key, $label, $navOrder]) {
            $registry->register(new ParticleResource(
                key: $key, backing: DashGizmo::class, data: DashGizmoData::class, label: $label, navOrder: $navOrder, readOnly: true,
            ), ['operator'], by: self::class);
        }

        $this->actingAs($this->staff());

        $rows = $this->rows();
        $cards = array_values(array_filter($rows, fn (array $row): bool => $row['context'] !== 'nav'));

        // charlie 0 (declared, though last in the rail), streams 1, gizmos 2 (declared), then the
        // undeclared three in RAIL order — members 5, zulu 6, alpha 7 — then optin, in no leaf at all.
        $this->assertSame(
            ['charlie', 'streams', 'gizmos', 'members', 'zulu', 'alpha', 'optin'],
            array_column($cards, 'resource'),
        );
        $this->assertSame([0, 1, 2, 5, 6, 7, null], array_column($cards, 'navOrder'));

        // The proof that this is the rail's order and not the label's: alphabetically `alpha` leads.
        $this->assertLessThan(
            array_search('alpha', array_column($cards, 'resource'), true),
            array_search('zulu', array_column($cards, 'resource'), true),
        );

        // And a card's number is the number its own tile carries — one rail position, read once.
        $byLabel = array_column(array_filter($rows, fn (array $row): bool => $row['context'] === 'nav'), 'navOrder', 'label');
        $this->assertSame([], array_intersect_key($byLabel, array_flip(['Zulu', 'Alpha', 'Charlie'])));
    }

    /**
     * ux-walkthrough UX-13 (T1 dashboard-backing-concrete): the dashboard reads the rail through the FrameNavContributor
     * PORT, the decorated (IA-checked) one the manifest serves, not the concrete contribution. A host that binds its own
     * contributor gets dashboard tiles from it.
     */
    public function test_the_tiles_come_from_the_bound_frame_nav_contributor_port(): void
    {
        // The host's section is a declared task section, which an operator row needs (I3).
        $this->app->make(NavSectionRegistry::class)->register(new NavSection(
            key: 'host', realm: 'operator', label: 'Host rail', icon: 'Square', href: '/operator/host', order: 10,
            entitlement: null, permission: null, audience: NavAudience::Product,
        ), by: 'test');
        $this->app->bind(\Schemastud\Frame\Contracts\FrameNavContributor::class, fn () => new class implements \Schemastud\Frame\Contracts\FrameNavContributor
        {
            public function contributeNav(?string $realm): ?array
            {
                return ['nav' => ['items' => [['title' => 'Host rail', 'href' => '/operator/host', 'routeName' => 'host.section', 'children' => [
                    ['title' => 'From the port', 'href' => '/operator/from-the-port', 'routeName' => null, 'children' => []],
                ]]]], 'routeContext' => []];
            }
        });

        $this->actingAs($this->staff());
        $tiles = array_values(array_filter($this->rows(), fn (array $row): bool => $row['context'] === 'nav'));

        $this->assertSame(['From the port'], array_column($tiles, 'label'));
    }

    public function test_a_member_without_the_realm_entitlement_is_refused_by_the_realm_gate(): void
    {
        $this->actingAs($this->member());

        $this->getJson('frame/resources/operator-dashboard')->assertForbidden();
    }

    public function test_the_per_row_gate_drops_a_resource_the_actor_may_not_list(): void
    {
        // A seated, countable resource behind a declared ability the actor does not hold: absent for
        // that actor, present for one holding it — so a backing that skipped `listable()` fails here.
        \Illuminate\Support\Facades\Gate::define('gizmos.read', fn (User $user): bool => $user->getAuthIdentifier() === 7);
        $this->app->make(ParticleResourceRegistry::class)->register(new ParticleResource(
            key: 'gated', backing: DashFeed::class, data: DashGizmoData::class, label: 'Gated', section: 'platform', navOrder: 0, readOnly: true, policy: 'gizmos.read',
            summaryProvider: DashFeedSummaryProvider::class,
        ), ['operator'], by: self::class);

        $this->actingAs($this->staff());
        $this->assertSame('gated', $this->rows()[0]['resource']);

        $this->entitlements->keys = ['os.operate'];
        $this->actingAs((new User)->forceFill(['id' => 9]));
        $this->assertNotContains('gated', array_column($this->rows(), 'resource'));
    }

    /**
     * A throwing provider drops its card WITHOUT taking the request's open transaction with it. On
     * PostgreSQL the failed statement aborts that transaction, so every later query of the request is
     * refused (`25P02`) and the dashboard 500s instead of dropping one row — measured at
     * laravel-tower-starter. sqlite does not abort, so this pins the mechanism instead: the provider writes
     * a row before it throws, and only a rollback to a savepoint around the provider removes that row while
     * leaving the enclosing transaction open.
     */
    public function test_a_throwing_provider_is_rolled_back_to_a_savepoint_and_the_open_transaction_survives(): void
    {
        $this->app->make(ParticleResourceRegistry::class)->register(new ParticleResource(
            key: 'broken', backing: DashFeed::class, data: DashGizmoData::class,
            label: 'Broken', section: 'platform', navOrder: 0, readOnly: true,
            summaryProvider: DashWritesThenThrowsSummaryProvider::class,
        ), ['operator'], by: self::class);

        $this->actingAs($this->staff());

        DB::beginTransaction();

        try {
            $rows = $this->rows();

            $this->assertSame(['streams', 'gizmos', 'members', 'optin'], array_values(array_filter(
                array_column(array_filter($rows, fn (array $row): bool => $row['context'] !== 'nav'), 'resource'),
            )), 'the throwing provider drops only its own card');
            $this->assertSame(1, DB::transactionLevel(), 'the enclosing transaction is still open');
            $this->assertSame(3, DashGizmo::query()->count(), 'the provider\'s write was rolled back to its savepoint');
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Frame's controller re-slices a flat list by `per_page` (its own name for the page size, not the
     * handler's `perPage`) — the cut the first version of this test never sent. The backing is
     * {@see \Splicewire\Beam\Particle\Backing\Unpaged}, so the handler envelopes the whole page itself.
     */
    public function test_every_card_is_in_one_page_whatever_per_page_the_request_asks_for(): void
    {
        $this->actingAs($this->staff());

        $all = $this->getJson('frame/resources/operator-dashboard')->assertOk()->json();
        $cut = $this->getJson('frame/resources/operator-dashboard?per_page=1&perPage=1')->assertOk()->json();

        $this->assertGreaterThan(1, count($all['data']));
        $this->assertSame(array_column($all['data'], 'id'), array_column($cut['data'], 'id'));
        $this->assertSame(['streams', 'gizmos', 'members', 'optin'], array_values(array_filter(array_column($cut['data'], 'resource'))));
        $this->assertSame(count($all['data']), $cut['total']);
        $this->assertSame(1, $cut['page']);
        $this->assertSame(count($all['data']), $cut['perPage']);
    }

    public function test_a_card_has_no_detail_read(): void
    {
        $this->actingAs($this->staff());

        // `showable: false`, and the backing resolves nothing: refused on the flag, never a 500.
        $this->getJson('frame/resources/operator-dashboard/records/summary:gizmos')->assertStatus(405);
    }

    public function test_the_backing_yields_nothing_for_a_realm_this_host_does_not_have(): void
    {
        $this->assertSame([], (new DashboardBacking('no-such-realm'))->rows());
    }

    /**
     * The null-actor reading of the SECOND gate
     * ({@see \Splicewire\Beam\Authorization\ResourceVisibility::listable()}): a guest is shown no card
     * for a resource the read boundary refuses it. A model-less resource is never shown to a guest, and
     * neither is the policy-less, unscoped, model-backed `gizmos` — {@see \Splicewire\Beam\Authorization\ResourceReadGuard}
     * refuses its reads to anyone without a policy, tenancy, a row predicate or the realm's entitlement
     * (laravel-beam 473fbfd, 49a7612), and `listable()` now asks that guard rather than a parallel rule.
     * The dashboard's OWN gate refuses the guest before this backing runs on the socket; this pins the
     * per-row rule in isolation.
     */
    public function test_a_null_actor_is_shown_no_card_for_a_resource_the_read_boundary_refuses(): void
    {
        $resources = array_map(
            fn ($row) => $row->resource,
            array_filter((new DashboardBacking('operator'))->rows(), fn ($row) => ! $row->isTile()),
        );

        $this->assertNotContains('streams', $resources);
        $this->assertNotContains('gizmos', $resources);
    }

    // ---------------------------------------------------------------- the welcome row

    /**
     * The first-run reading (ux-demo-convergence replay 9): a signed-in viewer on no team whose realm has
     * no card and no tile for them gets ONE `welcome` row, not an empty page. This host mounts the
     * settings page and neither a create-team page nor an invitation-accept route, so the panel offers
     * the settings link only and carries no invitation hint — no affordance the host does not route.
     */
    public function test_a_teamless_viewer_with_nothing_to_see_gets_one_first_run_welcome_row(): void
    {
        $this->app['config']->set('beam.accounts.teams.resolver', fn () => null);
        $this->app['router']->get('settings/profile', fn () => 'ok')->name(DashboardWelcome::SETTINGS_ROUTE);
        $this->app['router']->getRoutes()->refreshNameLookups();

        $this->actingAs($this->member()->forceFill(['name' => 'Probe User']));

        $rows = $this->getJson('frame/resources/user-dashboard')->assertOk()->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame('welcome', $rows[0]['id']);
        $this->assertSame(DashboardCardRowData::CONTEXT_WELCOME, $rows[0]['context']);
        $this->assertSame('Welcome, Probe User', $rows[0]['label']);
        $this->assertNull($rows[0]['resource']);
        $this->assertNull($rows[0]['summary']);
        $this->assertSame([
            'state' => DashboardWelcomeData::STATE_FIRST_RUN,
            'heading' => 'Welcome, Probe User',
            'body' => "You aren't on a team yet, so there's nothing to show here.",
            'actions' => [['key' => 'settings', 'label' => 'Account settings', 'href' => '/settings/profile']],
            'hint' => null,
        ], $rows[0]['welcome']);
    }

    public function test_the_first_run_panel_offers_team_creation_and_the_invitation_hint_only_where_the_host_routes_them(): void
    {
        $this->app['config']->set('beam.accounts.teams.resolver', fn () => null);
        $this->app['router']->get('teams/create', fn () => 'ok')->name(DashboardWelcome::CREATE_TEAM_ROUTE);
        $this->app['router']->get('invitations/{token}', fn () => 'ok')->name(DashboardWelcome::ACCEPT_INVITATION_ROUTE);
        $this->app['router']->getRoutes()->refreshNameLookups();

        $this->actingAs($this->member());

        $welcome = $this->getJson('frame/resources/user-dashboard')->assertOk()->json('data.0.welcome');

        // A nameless viewer is still welcomed, just not by a name we would have to invent.
        $this->assertSame('Welcome', $welcome['heading']);
        $this->assertSame([['key' => 'create-team', 'label' => 'Create a team', 'href' => '/teams/create']], $welcome['actions']);
        $this->assertSame('Have an invitation? Open the link from your email.', $welcome['hint']);
    }

    public function test_a_viewer_on_a_team_with_nothing_to_see_gets_the_softer_empty_panel(): void
    {
        $team = new DashTeam(seats: [8]);
        $this->app['config']->set('beam.accounts.teams.resolver', fn () => $team);

        $this->actingAs($this->member()->forceFill(['name' => 'Probe User']));

        $rows = $this->getJson('frame/resources/tenant-dashboard')->assertOk()->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame(DashboardWelcomeData::STATE_EMPTY, $rows[0]['welcome']['state']);
        $this->assertSame('Nothing here yet', $rows[0]['label']);
        $this->assertStringNotContainsString('team', $rows[0]['welcome']['body']);
        $this->assertNull($rows[0]['welcome']['hint']);
    }

    public function test_a_team_that_does_not_seat_the_viewer_is_no_team_for_them(): void
    {
        $team = new DashTeam(seats: [99]);
        $this->app['config']->set('beam.accounts.teams.resolver', fn () => $team);

        $this->actingAs($this->member());

        $this->getJson('frame/resources/tenant-dashboard')->assertForbidden();
    }

    public function test_a_resolver_that_cannot_answer_makes_no_claim_about_teams(): void
    {
        $this->app['config']->set('beam.accounts.teams.resolver', fn () => throw new \RuntimeException('no tenancy here'));

        $this->actingAs($this->member());

        $this->getJson('frame/resources/tenant-dashboard')->assertForbidden();
    }

    public function test_a_populated_dashboard_carries_no_welcome_row_and_a_guest_gets_none(): void
    {
        $this->app['config']->set('beam.accounts.teams.resolver', fn () => null);

        $this->actingAs($this->staff());
        $this->assertNotContains(DashboardCardRowData::CONTEXT_WELCOME, array_column($this->rows(), 'context'));

        // The backing asked directly with no actor: the dashboard's own gate refuses a guest before the
        // socket reaches it, and the backing does not welcome one either.
        $this->app['auth']->forgetGuards();
        $this->assertSame([], (new DashboardBacking('tenant'))->rows());
    }

    // ---------------------------------------------------------------- the manifest

    public function test_teamless_unstamped_manifest_selects_the_user_welcome_without_opening_tenant(): void
    {
        $this->app['config']->set('beam.ux.frame_nav.default_realm', 'tenant');
        $this->app['config']->set('beam.accounts.teams.resolver', fn () => null);
        $this->actingAs($this->member());
        $manifest = $this->getJson('frame/manifest')->assertOk()->json();
        $this->assertContains('user-dashboard.index', array_column($manifest['routeContext'], 'routeName'));
        $this->assertSame('user', $manifest['nav']['realm'] ?? null);
        $this->assertNotContains('tenant-dashboard', array_column($manifest['resources'], 'key'));
        $this->getJson('frame/resources/user-dashboard')->assertOk()->assertJsonPath('data.0.id', 'welcome');
        $this->getJson('frame/resources/tenant-dashboard')->assertForbidden();
    }

    public function test_foreign_team_and_failed_team_resolution_do_not_select_the_personal_fallback(): void
    {
        $this->app['config']->set('beam.ux.frame_nav.default_realm', 'tenant');
        $this->actingAs($this->member());
        foreach ([fn () => new DashTeam(seats: [99]), fn () => throw new \RuntimeException('unavailable')] as $resolver) {
            $this->app['config']->set('beam.accounts.teams.resolver', $resolver);
            $manifest = $this->getJson('frame/manifest')->assertOk()->json();
            $this->assertSame('tenant', $manifest['nav']['realm'] ?? null);
            $this->assertNotContains('tenant-dashboard.index', array_column($manifest['routeContext'], 'routeName'));
            $this->assertNotContains('user-dashboard.index', array_column($manifest['routeContext'], 'routeName'));
        }
    }

    public function test_personal_fallback_is_not_collapsed_back_into_tenant(): void
    {
        $this->app['config']->set('beam.ux.frame_nav.default_realm', 'tenant');
        $this->app['config']->set('beam.accounts.teams.resolver', fn () => null);
        $this->actingAs($this->member());
        foreach ([true, false] as $collapsed) {
            $this->app['config']->set('frame.collapse_user_realm', $collapsed);
            $manifest = $this->getJson('frame/manifest')->assertOk()->json();
            $this->assertSame('user', $manifest['nav']['realm'] ?? null);
            $this->assertContains('user-dashboard.index', array_column($manifest['routeContext'], 'routeName'));
            $this->assertNotContains('tenant-dashboard.index', array_column($manifest['routeContext'], 'routeName'));
        }
    }

    public function test_member_unstamped_manifest_keeps_the_tenant_dashboard(): void
    {
        $this->app['config']->set('beam.ux.frame_nav.default_realm', 'tenant');
        $team = new DashTeam(seats: [8]);
        $this->app['config']->set('beam.accounts.teams.resolver', fn () => $team);
        $this->actingAs($this->member());
        $manifest = $this->getJson('frame/manifest')->assertOk()->json();
        $this->assertSame('tenant', $manifest['nav']['realm'] ?? null);
        $this->assertContains('tenant-dashboard.index', array_column($manifest['routeContext'], 'routeName'));
    }

    public function test_stamped_tenant_manifest_never_falls_back_for_a_non_member(): void
    {
        $this->app['config']->set('beam.ux.frame_nav.default_realm', 'tenant');
        $this->app['config']->set('beam.accounts.teams.resolver', fn () => null);
        $this->app['router']->get('tenant-manifest', \Schemastud\Frame\Http\Controllers\FrameManifestController::class)
            ->defaults('realm', 'tenant');
        $this->actingAs($this->member());
        $manifest = $this->getJson('tenant-manifest')->assertOk()->json();
        $this->assertSame('tenant', $manifest['nav']['realm'] ?? null);
        $this->assertNotContains('tenant-dashboard.index', array_column($manifest['routeContext'], 'routeName'));
        $this->assertNotContains('user-dashboard.index', array_column($manifest['routeContext'], 'routeName'));
        $this->getJson('frame/resources/tenant-dashboard')->assertForbidden();
    }

    public function test_the_manifest_carries_the_dashboard_resource_its_list_leaf_its_nav_leaf_and_its_contexts(): void
    {
        $this->actingAs($this->staff());

        $manifest = $this->getJson('frame/manifest')->assertOk()->json();

        $this->assertContains('operator-dashboard', array_column($manifest['resources'], 'key'));

        $leaves = array_column($manifest['routeContext'], null, 'routeName');
        $this->assertSame('list', $leaves['operator-dashboard.index']['mounts']);
        $this->assertSame('dashboard', $leaves['operator-dashboard.index']['path']);
        $this->assertSame('operator-dashboard', $leaves['operator-dashboard.index']['resource']);
        $this->assertArrayNotHasKey('operator-dashboard.edit', $leaves, 'showable: false, editable: false ⇒ no :id twin');

        // The section-less realm-level leaf, first: its declared order (0) sorts ahead of every seat here.
        $first = $manifest['nav']['items'][0];
        $this->assertSame('operator-dashboard.index', $first['routeName']);
        $this->assertSame('/operator/dashboard', $first['href']);
        $this->assertSame(RealmDashboard::LABEL, $first['title']);
        $this->assertSame([], $first['children']);

        // The gap ticket 01's review nominated: the contexts block, read off the HTTP response.
        $this->assertSame(
            ['participates' => true, 'widget' => 'dashboard-card'],
            $manifest['contexts']['operator-dashboard']['byNode']['']['list-item'],
        );
        $this->assertSame(['summary'], $manifest['contexts']['gizmos']['inherits']['overview']);
        $this->assertSame(
            ['participates' => true, 'widget' => 'figure-card'],
            $manifest['contexts']['optin']['byNode']['']['overview'],
        );
    }

    /**
     * herd-frame-convergence 17 Q1b, read off a REAL realm-mounted manifest request: no mocked registry, the
     * realm gate and entitlements this suite already runs, real Data fixtures.
     *
     * Frame's `all()` now takes the realm explicitly and returns the ADDRESSABLE set, so presentation is the
     * caller's filter. Three facts, each with a fixture that would break it:
     *  - `gizmos` carries an operator-only override whose `routeName` differs from its declared one. A nav
     *    collector or route projector that called `all()` without the realm would emit `gizmos.index`, the
     *    neutral name, and lose the label. Only the forwarded realm produces `operator-gizmos.index`.
     *  - `ledgers` is typed (a read Data shape), unlabelled and an operator member that declares the
     *    `platform` section. It is reachable, so the manifest lists it, but it is not presented, so it gets
     *    no route leaf and no nav seat.
     *  - `loose` declares no Data shape, so it is not addressable: it is absent everywhere.
     *
     * A member without the operator entitlement is the unauthorized-realm negative.
     */
    public function test_a_realm_manifest_forwards_its_realm_to_nav_and_route_context_and_seats_no_unlabelled_resource(): void
    {
        $registry = $this->app->make(ParticleResourceRegistry::class);
        $registry->register(new ParticleResource(
            key: 'ledgers', backing: DashGizmo::class, data: DashGizmoData::class, section: 'platform', navOrder: 6, readOnly: true,
        ), by: self::class);
        $registry->register(new ParticleResource(
            key: 'loose', backing: DashGizmo::class, section: 'platform', navOrder: 7, readOnly: true,
        ), by: self::class);
        $registry->loadRealmMap(['operator' => ['ledgers', 'loose']]);

        $this->app->make(\Splicewire\Beam\Realm\RealmResourceRegistry::class)->override(
            'gizmos', 'operator', new \Splicewire\Beam\Realm\RealmResourceOverride(
                label: 'Operator gizmos', routeName: 'operator-gizmos.index',
            ),
        );

        $this->app['router']->get('q1b/operator/manifest', \Schemastud\Frame\Http\Controllers\FrameManifestController::class)
            ->defaults('realm', 'operator');

        $this->actingAs($this->staff());
        $manifest = $this->getJson('q1b/operator/manifest')->assertOk()->json();

        $resources = array_column($manifest['resources'], null, 'key');
        $this->assertArrayHasKey('gizmos', $resources);
        $this->assertSame('Operator gizmos', $resources['gizmos']['nav']['label']);
        $this->assertArrayHasKey('ledgers', $resources, 'an authorized, typed, unlabelled member is addressable and is listed');
        $this->assertArrayNotHasKey('loose', $resources, 'no read Data shape, so it is not addressable');

        $routeNames = array_column($manifest['routeContext'], 'routeName');
        $this->assertContains('operator-gizmos.index', $routeNames, 'the route projector received the realm and kept its override');
        $this->assertNotContains('gizmos.index', $routeNames);
        $this->assertSame([], array_values(array_filter(
            $manifest['routeContext'],
            fn (array $leaf): bool => in_array($leaf['resource'] ?? null, ['ledgers', 'loose'], true),
        )), 'an unpresented resource owns no route leaf');

        $titles = $this->navTitles($manifest['nav']['items']);
        $routes = $this->navRouteNames($manifest['nav']['items']);
        $this->assertContains('Operator gizmos', $titles, 'the nav collector received the realm and kept its override');
        $this->assertNotContains('Gizmos', $titles);
        $this->assertContains('operator-gizmos.index', $routes);
        $this->assertNotContains('ledgers.index', $routes, 'an unlabelled resource takes no nav seat');
        $this->assertNotContains('ledgers', $titles);
        $this->assertNotContains('loose.index', $routes);

        // The unauthorized-realm negative: the same door, an actor without the operator entitlement.
        $this->actingAs($this->member());
        $refused = $this->getJson('q1b/operator/manifest');
        if ($refused->status() !== 403) {
            $refused->assertOk();
            $keys = array_column($refused->json('resources'), 'key');
            $this->assertNotContains('gizmos', $keys);
            $this->assertNotContains('ledgers', $keys);
            $this->assertNotContains('operator-gizmos.index', array_column($refused->json('routeContext'), 'routeName'));
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return list<string>
     */
    private function navTitles(array $items): array
    {
        $titles = [];
        foreach ($items as $item) {
            $titles[] = (string) ($item['title'] ?? '');
            array_push($titles, ...$this->navTitles($item['children'] ?? []));
        }

        return $titles;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return list<string>
     */
    private function navRouteNames(array $items): array
    {
        $names = [];
        foreach ($items as $item) {
            if (is_string($item['routeName'] ?? null)) {
                $names[] = $item['routeName'];
            }
            array_push($names, ...$this->navRouteNames($item['children'] ?? []));
        }

        return $names;
    }

    public function test_the_manifest_and_route_context_agree_on_contextual_resources(): void
    {
        $this->actingAs($this->staff());

        $manifest = $this->getJson('frame/manifest')->assertOk()->json();
        $advertised = array_column($manifest['resources'], 'key');
        $routed = array_values(array_unique(array_filter(array_column($manifest['routeContext'], 'resource'))));

        $this->assertContains('gizmos', $advertised);
        $this->assertContains('gizmos', $routed);
        // beam HFC-SF (24b52ae) labels saved-filters, so it is presented: advertised and routed together.
        $this->assertContains('saved-filters', $advertised);
        $this->assertContains('saved-filters', $routed);
        $this->assertSame([], array_values(array_diff($routed, $advertised)), 'routeContext must not advertise a refused resource surface.');
    }

    public function test_the_realm_blind_tenant_manifest_and_route_context_agree_for_owner_member_staff_and_guest(): void
    {
        $this->app['config']->set('beam.ux.frame_nav.default_realm', 'tenant');
        $this->app->make(ParticleResourceRegistry::class)->loadRealmMap([
            'tenant' => ['gizmos', 'saved-filters'],
        ]);
        $team = new DashTeam(roles: [
            70 => new \Splicewire\Beam\Accounts\Roles\RoleDefinition('owner', 'Owner', false, true, true),
            8 => new \Splicewire\Beam\Accounts\Roles\RoleDefinition('member', 'Member', true, true, false),
        ]);
        $this->app['config']->set('beam.accounts.teams.resolver', fn () => $team);

        // Guest runs first because actingAs() deliberately persists for the remainder of a test.
        foreach ([
            'guest' => fn (): ?User => null,
            'staff' => fn (): User => $this->staff(),
            'owner' => fn (): User => $this->member()->forceFill(['id' => 70]),
            'member' => fn (): User => $this->member(),
        ] as $principal => $resolveActor) {
            $actor = $resolveActor();
            $this->app['auth']->forgetGuards();
            if ($actor !== null) {
                $this->actingAs($actor);
            }

            $manifest = $this->getJson('frame/manifest')->assertOk()->json();
            $advertised = array_values(array_filter(
                array_column($manifest['resources'], 'key'),
                fn (string $key): bool => in_array('tenant', $this->app->make(ParticleResourceRegistry::class)->realmsFor($key), true),
            ));
            $routed = array_values(array_unique(array_filter(array_column($manifest['routeContext'], 'resource'))));

            sort($advertised);
            sort($routed);

            $this->assertSame(
                $advertised,
                $routed,
                "The realm-blind tenant manifest and its {$principal} route projection must advertise the same resources.",
            );
            // beam HFC-SF (24b52ae) labels saved-filters: every signed-in principal gets it, the guest nothing.
            $expected = $principal === 'guest' ? 'assertNotContains' : 'assertContains';
            $this->{$expected}('saved-filters', $advertised, "{$principal}: saved-filters advertised");
            $this->{$expected}('saved-filters', $routed, "{$principal}: saved-filters routed");
            if (in_array($principal, ['owner', 'member'], true)) {
                $this->assertSame(
                    $principal,
                    $team->memberRole($actor)?->key,
                    "The {$principal} fixture must really hold that tenant role.",
                );
                $this->assertNotEmpty($routed, "The seated tenant {$principal} must retain a populated realm-blind routeContext.");
            }
        }
    }

    /**
     * Kind is not a sort input: the leaf enters `NavSection::compare()`'s `[order, key]` with its declared
     * `navOrder`, so a host seat that declares a lower order precedes it — and one at the same order
     * falls to the key tiebreak like any two seats.
     */
    public function test_a_seat_declaring_a_lower_order_than_the_leaf_precedes_it(): void
    {
        $this->app->make(NavSectionRegistry::class)->register(
            // A bound static child, so the contributed seat is not pruned as empty.
            new NavSection(
                key: 'ahead', realm: 'operator', label: 'Ahead', icon: 'Star', href: '/ahead', order: -1,
                entitlement: null, permission: null,
                audience: NavAudience::Product,
                static: [['title' => 'Gizmos', 'href' => '/operator/gizmos', 'routeName' => 'gizmos.index']],
            ),
            by: self::class,
        );

        $this->actingAs($this->staff());

        $items = $this->getJson('frame/manifest')->assertOk()->json('nav.items');

        $this->assertSame(['ahead.section', 'operator-dashboard.index', 'platform.section', 'people.section'], array_column($items, 'routeName'));
    }

    public function test_the_nav_leaf_is_absent_for_an_actor_the_dashboard_refuses(): void
    {
        // A principal outside the realm gate: the realm-blind manifest still answers, and the
        // dashboard leaf is simply not there — absent, not locked, not empty.
        $this->actingAs($this->member());

        $routeNames = array_column($this->getJson('frame/manifest')->assertOk()->json('nav.items'), 'routeName');

        $this->assertNotContains('operator-dashboard.index', $routeNames);
    }

    /**
     * ADR-0222 decision 9: with no flagged seat, this host's dashboard and manifest are byte-identical. The files were captured
     * from the source at 81bfcdd, before overviews existed, and re-captured at e95f49e (config-sections 25) for four landed
     * changes to what every host serves, none of them a flag: frame's `form` defaults to `enriched` and follows `nav`
     * (laravel-frame 8266df9); laravel-beam's `beam-config` resource and its contexts (config-sections); and the declared
     * `badge` state column on mirror-status and site-health reaching the contexts block. staff-rows.json was unchanged.
     * Re-captured at herd-frame-convergence 17 for one more: laravel-beam HFC-SF (24b52ae) labels `saved-filters`, so both
     * manifests gain exactly that resource, its context and its three route leaves; nothing else moved.
     * Do not regenerate them otherwise: a difference here is a change to what every unflagged host serves.
     */
    public function test_an_unflagged_dashboard_and_manifest_are_byte_identical_to_their_capture(): void
    {
        $before = fn (string $file): string => (string) file_get_contents(__DIR__.'/Fixtures/unflagged-dashboard-before/'.$file);

        $this->actingAs($this->staff());
        $this->assertSame($before('staff-rows.json'), $this->getJson('frame/resources/operator-dashboard')->assertOk()->getContent());
        $this->assertSame($before('staff-manifest.json'), $this->getJson('frame/manifest')->assertOk()->getContent());

        $this->actingAs($this->member());
        $this->assertSame($before('member-manifest.json'), $this->getJson('frame/manifest')->assertOk()->getContent());
    }
}

class DashGizmo extends Model
{
    public $timestamps = false;

    protected $table = 'dash_gizmos';

    protected $guarded = [];
}

#[Summary]
class DashGizmoData extends Data
{
    public function __construct(public int $id = 0, public string $name = '') {}
}

#[Summary(false)]
class DashOptedOutData extends Data
{
    public function __construct(public int $id = 0, public string $name = '') {}
}

#[Overview('figure-card')]
class DashOverviewData extends Data
{
    public function __construct(public int $id = 0, public string $name = '') {}
}

/** A streams-only backing with no model: the default provider cannot count it. */
class DashFeed implements StreamsRecords
{
    public function records(array $filters, ?string $cursor, int $perPage): CursorPaginator
    {
        return new Paginator([], $perPage);
    }
}

class DashFeedSummaryProvider implements ResourceSummaryProvider
{
    public function summary(ResourceDefinition $resource): ?SummaryResponseData
    {
        return new SummaryResponseData(
            key: $resource->key,
            label: $resource->nav->label,
            icon: $resource->nav->icon,
            figures: [new SummaryFigureData(key: 'open', label: 'Open', value: 4)],
            overview: null,
        );
    }
}

/** Writes a row, then throws — the shape of a provider whose query fails partway through a request. */
class DashWritesThenThrowsSummaryProvider implements ResourceSummaryProvider
{
    public function summary(ResourceDefinition $resource): ?SummaryResponseData
    {
        DashGizmo::create(['name' => 'written-before-the-throw']);

        throw new \RuntimeException('relation "broken" does not exist');
    }
}

/** The smallest team: seats the listed user ids as members. Only `memberRole()` is read here. */
class DashTeam implements \Splicewire\Beam\Accounts\Contracts\TeamContract
{
    /**
     * @param  list<int>  $seats
     * @param  array<int, \Splicewire\Beam\Accounts\Roles\RoleDefinition>  $roles
     */
    public function __construct(private array $seats = [], private array $roles = []) {}

    public function memberRole(\Illuminate\Contracts\Auth\Authenticatable $user): ?\Splicewire\Beam\Accounts\Roles\RoleDefinition
    {
        $key = $user->getAuthIdentifier();

        return $this->roles[$key] ?? (in_array($key, $this->seats, true)
            ? new \Splicewire\Beam\Accounts\Roles\RoleDefinition('member', 'Member', true, true, false)
            : null);
    }

    public function teamKey(): int|string
    {
        return 1;
    }

    public function members()
    {
        return [];
    }

    public function hasMember(\Illuminate\Contracts\Auth\Authenticatable $user): bool
    {
        return $this->memberRole($user) !== null;
    }

    public function assignMember(\Illuminate\Contracts\Auth\Authenticatable $user, \Splicewire\Beam\Accounts\Roles\RoleDefinition $role): void {}

    public function removeMember(\Illuminate\Contracts\Auth\Authenticatable $user): void {}

    public function invitations()
    {
        return [];
    }
}

class DashPlainData extends Data
{
    public function __construct(public int $id = 0, public string $name = '') {}
}
