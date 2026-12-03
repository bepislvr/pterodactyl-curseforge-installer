<?php

namespace ModpackInstaller\Tests;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\FakeDb;
use Pterodactyl\Http\Controllers\Admin\Extensions\modpackinstaller\modpackinstallerExtensionController;

/**
 * The admin save runs the ID check, never blocks saving on it, and shows the result on the admin page.
 * The result quotes names CurseForge returned, so it is rendered in the same response and never put in the session
 * (CurseForge API terms 3.1: no saving of data obtained through the API). The key can also be removed (terms, section 9).
 * Routes mirror the ones Blueprint registers (GET index / PATCH update); auth middleware is the panel's and not tested here.
 */
class AdminSaveTest extends TestCase
{
    use StoredKey;

    protected function setUp(): void
    {
        parent::setUp();
        FakeDb::$data = [];
        Http::preventStrayRequests();
    }

    protected function defineRoutes($router): void
    {
        Route::middleware('web')->group(function () {
            Route::get('/admin/extensions/modpackinstaller', [modpackinstallerExtensionController::class, 'index'])
                ->name('admin.extensions.modpackinstaller.index');
            Route::patch('/admin/extensions/modpackinstaller', [modpackinstallerExtensionController::class, 'update']);
        });
    }

    protected function getEnvironmentSetUp($app): void
    {
        // Blueprint installs admin/view.blade.php as the panel view admin.extensions.modpackinstaller.index.
        $views = sys_get_temp_dir() . '/modpackinstaller-test-views';
        @mkdir($views . '/admin/extensions/modpackinstaller', 0777, true);
        copy(dirname(__DIR__, 2) . '/admin/view.blade.php', $views . '/admin/extensions/modpackinstaller/index.blade.php');
        $app['config']->set('view.paths', [$views]);
        $app['config']->set('app.key', self::testAppKey());
    }

    private function save(string $key)
    {
        return $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class)
            ->patch('/admin/extensions/modpackinstaller', ['api_key' => $key]);
    }

    public function test_good_key_is_saved_and_success_is_shown(): void
    {
        Http::fake([CheckIdsTest::GAME_URL => Http::response(CheckIdsTest::game()), CheckIdsTest::CATEGORIES_URL => Http::response(CheckIdsTest::classes())]);

        $response = $this->save('  good-key  ')->assertOk();
        $this->assertSame('good-key', $this->storedKey());
        $html = $response->getContent();
        $this->assertStringContainsString('alert-success', $html);
        $this->assertStringContainsString('CurseForge confirmed the game and class IDs', $html);
        $this->assertStringContainsString('Game 432 is Minecraft and class 4471 is Modpacks.', $html);
        $this->assertStringNotContainsString('good-key', $html);
    }

    public function test_nothing_curseforge_returned_is_kept_in_the_session(): void
    {
        Http::fake([
            CheckIdsTest::GAME_URL => Http::response(CheckIdsTest::game()),
            CheckIdsTest::CATEGORIES_URL => Http::response(CheckIdsTest::classes(CheckIdsTest::category(4471, 'CANARY-CLASS-NAME', 'canary-class-slug'))),
        ]);

        $response = $this->save('some-key')->assertOk()->assertSee('CANARY-CLASS-NAME');

        $response->assertSessionMissing('modpackinstaller_id_check');
        $session = serialize(session()->all());
        $this->assertStringNotContainsString('CANARY', $session);
        $this->assertStringNotContainsString('canary-class-slug', $session);
        $this->assertStringNotContainsString('some-key', $session);
        // A later page view shows no result: it was never stored.
        $this->get('/admin/extensions/modpackinstaller')->assertOk()->assertDontSee('CANARY-CLASS-NAME')->assertDontSee('alert-');
    }

    public function test_the_key_can_be_removed(): void
    {
        FakeDb::$data['modpackinstaller::api_key'] = 'old-key';
        Http::fake();

        $html = $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class)
            ->patch('/admin/extensions/modpackinstaller', ['api_key' => '', 'remove_key' => '1'])
            ->assertOk()->getContent();

        $this->assertArrayNotHasKey('modpackinstaller::api_key', FakeDb::$data);
        $this->assertStringContainsString('API key removed.', $html);
        $this->assertStringContainsString('Paste your API key', $html);
        $this->assertStringNotContainsString('old-key', $html);
        Http::assertNothingSent();
    }

    public function test_the_remove_option_is_only_offered_when_a_key_is_saved(): void
    {
        $this->get('/admin/extensions/modpackinstaller')->assertOk()->assertDontSee('remove_key');
        FakeDb::$data['modpackinstaller::api_key'] = 'old-key';
        $this->get('/admin/extensions/modpackinstaller')->assertOk()->assertSee('remove_key')
            ->assertSee('not affiliated with or endorsed by CurseForge');
    }

    public function test_mismatch_still_saves_and_shows_a_warning_with_what_curseforge_returned(): void
    {
        FakeDb::$data['modpackinstaller::api_key'] = 'old-key';
        Http::fake([
            CheckIdsTest::GAME_URL => Http::response(CheckIdsTest::game()),
            CheckIdsTest::CATEGORIES_URL => Http::response(CheckIdsTest::classes(CheckIdsTest::category(4471, '<b>Bukkit</b> Plugins', 'bukkit-plugins'))),
        ]);

        $html = $this->save('new-key')->assertOk()->getContent();

        $this->assertSame('new-key', $this->storedKey());
        $this->assertStringContainsString('alert-warning', $html);
        $this->assertStringContainsString('(Minecraft = 432, Modpacks = 4471)', $html);
        // CurseForge text is escaped, not rendered as HTML.
        $this->assertStringContainsString('Class 4471 is named &quot;&lt;b&gt;Bukkit&lt;/b&gt; Plugins&quot;', $html);
        $this->assertStringNotContainsString('<b>Bukkit</b>', $html);
        $this->assertStringNotContainsString('new-key', $html);
    }

    public function test_rejected_key_still_saves_and_warns(): void
    {
        Http::fake([CheckIdsTest::GAME_URL => Http::response('', 403)]);

        $html = $this->save('bad-key')->assertOk()->getContent();

        $this->assertSame('bad-key', $this->storedKey());
        $this->assertStringContainsString('alert-warning', $html);
        $this->assertStringContainsString('CurseForge rejected the API key (HTTP 403 on /v1/games/432)', $html);
    }

    public function test_network_failure_still_saves_and_warns(): void
    {
        Http::fake(function ($request) {
            throw new ConnectException('cURL error 28: timed out', new PsrRequest('GET', $request->url()));
        });

        $html = $this->save('some-key')->assertOk()->getContent();

        $this->assertSame('some-key', $this->storedKey());
        $this->assertStringContainsString('Could not reach the CurseForge API to check the IDs.', $html);
    }

    public function test_blank_save_keeps_key_and_skips_the_check(): void
    {
        FakeDb::$data['modpackinstaller::api_key'] = 'old-key';
        Http::fake();

        $html = $this->followingRedirects()->save('   ')->assertOk()->getContent();

        $this->assertSame('old-key', $this->storedKey());
        Http::assertNothingSent();
        $this->assertStringNotContainsString('alert-', $html);
    }
    // ---- encrypted storage and migration of a plaintext key ---------------------------------------------------

    public function test_opening_the_admin_page_encrypts_a_plaintext_key_and_never_shows_it(): void
    {
        $this->seedPlaintextKey('legacy-key-123');
        Http::fake();

        $html = $this->get('/admin/extensions/modpackinstaller')->assertOk()->getContent();

        $this->assertSame('legacy-key-123', $this->storedKey());
        $this->assertStringContainsString('A key is saved. Leave blank to keep it.', $html);
        $this->assertStringNotContainsString('legacy-key-123', $html);
        $this->assertStringNotContainsString('enc:v1:', $html);
        $this->assertStringNotContainsString('cannot be decrypted', $html);
        Http::assertNothingSent();
    }

    public function test_a_migrated_key_passes_the_id_check_on_the_next_save_with_the_same_value(): void
    {
        $this->seedPlaintextKey('legacy-key-123');
        $this->get('/admin/extensions/modpackinstaller')->assertOk();
        Http::fake([CheckIdsTest::GAME_URL => Http::response(CheckIdsTest::game()), CheckIdsTest::CATEGORIES_URL => Http::response(CheckIdsTest::classes())]);

        $html = $this->save('legacy-key-123')->assertOk()->getContent();

        $this->assertStringContainsString('CurseForge confirmed the game and class IDs', $html);
        Http::assertSent(fn ($r) => $r->hasHeader('x-api-key', 'legacy-key-123'));
        $this->assertSame('legacy-key-123', $this->storedKey());
    }

    public function test_an_unreadable_key_is_reported_and_can_be_replaced(): void
    {
        FakeDb::$data = ['modpackinstaller::api_key' => 'enc:v1:not-base64'];
        Http::fake([CheckIdsTest::GAME_URL => Http::response(CheckIdsTest::game()), CheckIdsTest::CATEGORIES_URL => Http::response(CheckIdsTest::classes())]);

        $this->get('/admin/extensions/modpackinstaller')->assertOk()
            ->assertSee('The saved API key cannot be decrypted.')->assertSee('remove_key');
        $this->assertSame('enc:v1:not-base64', FakeDb::$data['modpackinstaller::api_key'], 'Viewing the page changes nothing.');

        $html = $this->save('fresh-key')->assertOk()->getContent();

        $this->assertSame('fresh-key', $this->storedKey());
        $this->assertStringNotContainsString('cannot be decrypted', $html);
        $this->assertStringContainsString('CurseForge confirmed the game and class IDs', $html);
    }

    public function test_an_unreadable_key_can_be_removed(): void
    {
        FakeDb::$data = ['modpackinstaller::api_key' => 'enc:v1:not-base64'];
        Http::fake();

        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class)
            ->patch('/admin/extensions/modpackinstaller', ['api_key' => '', 'remove_key' => '1'])
            ->assertOk()->assertSee('API key removed.')->assertDontSee('cannot be decrypted');

        $this->assertSame([], FakeDb::$data);
        Http::assertNothingSent();
    }
}
