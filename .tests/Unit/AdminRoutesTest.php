<?php

namespace ModpackInstaller\Tests;

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\AdminCreateController;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\PanelGateway;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\FakeDb;
use Pterodactyl\Http\Middleware\AdminAuthenticate;
use Pterodactyl\Http\Middleware\RequireTwoFactorAuthentication;

/**
 * Blueprint mounts routers/web.php under /extensions/modpackinstaller with only its "blueprint" group (session,
 * cookies, CSRF, bindings): no authentication. Every route in it must carry the panel's admin middleware, and every
 * action checks root_admin again. Fails if a route is added without them.
 */
class AdminRoutesTest extends TestCase
{
    use StoredKey;

    private const REQUIRED = ['auth', 'auth.session', RequireTwoFactorAuthentication::class, AdminAuthenticate::class];

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('app.key', self::testAppKey());
        $app['config']->set('cache.default', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();
        FakeDb::$data = ['modpackinstaller::egg_id' => 7];
        Http::preventStrayRequests();
        $this->app->instance(PanelGateway::class, (new FakePanel())->withEgg());
    }

    protected function defineRoutes($router): void
    {
        // As Blueprint does (READ: RouteServiceProvider + routes/blueprint/web.php), with Laravel's "web" group
        // standing in for the "blueprint" group (same session/cookie/CSRF/bindings middleware, no auth either).
        Route::middleware('web')->prefix('/extensions')->group(function () {
            Route::prefix('/modpackinstaller')->group(dirname(__DIR__, 2) . '/routers/web.php');
        });
    }

    /** @return list<\Illuminate\Routing\Route> */
    private function extensionRoutes(): array
    {
        return array_values(array_filter(
            Route::getRoutes()->getRoutes(),
            fn ($r) => str_starts_with($r->uri(), 'extensions/modpackinstaller')
        ));
    }

    public function test_every_web_route_has_the_admin_middleware(): void
    {
        $routes = $this->extensionRoutes();
        $this->assertCount(6, $routes, 'Update this count when adding a route, and keep it inside the admin group.');
        foreach ($routes as $route) {
            $middleware = $route->gatherMiddleware();
            foreach (self::REQUIRED as $required) {
                $this->assertContains($required, $middleware, $route->uri() . " lacks $required");
            }
            $this->assertStringStartsWith('extensions/modpackinstaller/admin/', $route->uri());
            $this->assertSame(AdminCreateController::class, $route->getControllerClass());
        }
    }

    public function test_the_web_router_file_has_no_route_outside_the_admin_group(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/routers/web.php');
        // Exactly one group, opened before the first route, holding the four middleware.
        $this->assertSame(1, substr_count($source, 'Route::group('));
        $this->assertLessThan(strpos($source, 'Route::get('), strpos($source, 'Route::group('));
        $this->assertStringContainsString("'middleware' => ['auth', 'auth.session', RequireTwoFactorAuthentication::class, AdminAuthenticate::class]", $source);
    }

    public function test_conf_yml_mounts_the_web_router(): void
    {
        $this->assertMatchesRegularExpression('/^\s+web: "routers\/web\.php"$/m', file_get_contents(dirname(__DIR__, 2) . '/conf.yml'));
    }

    private function user(bool $admin): User
    {
        $user = new User();
        $user->forceFill(['id' => $admin ? 1 : 2, 'root_admin' => $admin, 'password' => 'x']);

        return $user;
    }

    public function test_a_guest_is_refused(): void
    {
        $this->getJson('/extensions/modpackinstaller/admin/options')->assertStatus(401);
        $this->postJson('/extensions/modpackinstaller/admin/create', [])->assertStatus(401);
    }

    public function test_a_normal_user_gets_403_on_every_route(): void
    {
        $this->actingAs($this->user(false));
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class);
        foreach ([
            ['GET', 'options'], ['POST', 'search'], ['POST', 'resolve'], ['POST', 'create'],
            ['GET', 'runs/0123456789abcdef'], ['POST', 'runs/0123456789abcdef/delete-server'],
        ] as [$method, $path]) {
            $this->json($method, '/extensions/modpackinstaller/admin/' . $path, ['query' => 'x'])->assertStatus(403);
        }
        $this->assertSame([], Http::recorded()->all());
    }

    public function test_an_admin_reaches_the_controller(): void
    {
        $this->actingAs($this->user(true));
        $this->getJson('/extensions/modpackinstaller/admin/options')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('egg.id', 7);
        $this->getJson('/extensions/modpackinstaller/admin/runs/0123456789abcdef')->assertOk()->assertJson(['state' => 'none']);
    }

    public function test_the_controller_refuses_a_normal_user_even_without_the_middleware(): void
    {
        $this->actingAs($this->user(false));
        $this->withoutMiddleware();
        foreach ([['GET', 'options'], ['POST', 'search'], ['POST', 'create'], ['GET', 'runs/0123456789abcdef']] as [$method, $path]) {
            $this->json($method, '/extensions/modpackinstaller/admin/' . $path)->assertStatus(403);
        }
    }
}
