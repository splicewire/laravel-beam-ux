<?php

namespace Splicewire\Beam\Ux\Tests;

use Illuminate\Routing\Route as RouteInstance;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use Schemastud\Frame\FrameServiceProvider;
use Schemastud\Frame\Realm\RealmDefinition;
use Splicewire\Beam\Realm\RealmRegistry;

/**
 * `Route::beamRealmSocket()` mounts a realm's frame socket at `frame/{realm}`, composed on frame's
 * `FrameRoutes::socket()`. The site realm is the guest case: no auth, no can:, read-only and no filter
 * sub-routes, none of which a host can override. A guarded realm takes its door from its own declaration.
 */
class RealmSocketMacroTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), FrameServiceProvider::class];
    }

    /** @return list<RouteInstance> */
    private function mounted(string $realm): array
    {
        return array_values(array_filter(
            Route::getRoutes()->getRoutes(),
            fn (RouteInstance $route): bool => str_starts_with($route->uri(), "frame/{$realm}/"),
        ));
    }

    public function test_the_site_socket_is_a_guest_read_only_socket_without_filters(): void
    {
        Route::beamRealmSocket('site');

        $routes = $this->mounted('site');
        $this->assertEqualsCanonicalizing([
            'frame/site/manifest',
            'frame/site/resources/{resource}',
            'frame/site/resources/{resource}/schema',
            'frame/site/resources/{resource}/actions/{action}/schema',
            'frame/site/resources/{resource}/records/{id}',
            'frame/site/resources/{resource}/summary',
        ], array_map(fn (RouteInstance $r): string => $r->uri(), $routes));
        foreach ($routes as $route) {
            $this->assertSame(['GET', 'HEAD'], $route->methods(), $route->uri());
            $this->assertSame(['realm' => 'site'], $route->defaults, $route->uri());
            $this->assertSame(['web'], $route->gatherMiddleware(), $route->uri());
            $this->assertStringStartsWith('frame.site.', (string) $route->getName());
        }

        $this->postJson('/frame/site/resources/songs', [])->assertStatus(405);
        $this->putJson('/frame/site/resources/songs/records/1', [])->assertStatus(405);
        $this->deleteJson('/frame/site/resources/songs/records/1')->assertStatus(405);
        $this->getJson('/frame/site/resources/songs/filters/schema')->assertNotFound();
        $this->getJson('/frame/site/resources/songs/filters/options/status')->assertNotFound();
        $this->getJson('/frame/site/resources/songs/filters/variants')->assertNotFound();
    }

    public function test_a_guest_realm_cannot_be_opened_for_writes_or_filters(): void
    {
        try {
            Route::beamRealmSocket('site', readOnly: false);
            $this->fail('a guest realm mounted write routes');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('is read-only', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('mounts no filter routes');
        Route::beamRealmSocket('site', filters: true);
    }

    public function test_a_guarded_realm_takes_auth_and_its_gate_ability_and_keeps_writes_and_filters(): void
    {
        $this->app->make(RealmRegistry::class)->register(new RealmDefinition(key: 'board', routeBase: '/board', guard: 'web', central: true));
        config(['beam.core.realms.board.gate' => ['entitlement' => 'board.view']]);

        Route::beamRealmSocket('board');

        $routes = collect($this->mounted('board'));
        $this->assertCount(13, $routes);
        foreach ($routes as $route) {
            $this->assertSame(['web', 'auth:web', 'can:entitlement:board.view'], $route->gatherMiddleware(), $route->uri());
            $this->assertSame(['realm' => 'board'], $route->defaults);
        }
        $this->assertTrue($routes->contains(fn (RouteInstance $r): bool => $r->methods() === ['POST']));
        $this->assertTrue($routes->contains(fn (RouteInstance $r): bool => $r->uri() === 'frame/board/resources/{resource}/filters/schema'));
    }

    public function test_the_socket_must_precede_the_site_catch_all_and_use_the_application_router(): void
    {
        try {
            (new Router($this->app['events'], $this->app))->beamRealmSocket('site');
            $this->fail('a private router mounted the socket');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('application router', $e->getMessage());
        }

        Route::beamUxSite('site/entry');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Route::beamRealmSocket('site'): Route::beamUxSite() is already registered");
        Route::beamRealmSocket('site');
    }
}
