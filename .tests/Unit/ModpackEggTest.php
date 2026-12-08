<?php

namespace ModpackInstaller\Tests;

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Orchestra\Testbench\TestCase;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\JavaPicker;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\ModpackEgg;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\PanelGateway;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\FakeDb;
use Pterodactyl\Http\Controllers\Admin\Extensions\modpackinstaller\modpackinstallerExtensionController;

/**
 * The extension's egg: imported only by the admin page's button (Blueprint's admin POST route), updated in place on a
 * second press, never imported by opening the page, saving the key or creating a server. And the shipped egg file
 * itself: valid for the panel's importer, no EULA handling, a start script variable that only takes a file name.
 */
class ModpackEggTest extends TestCase
{
    use StoredKey;

    private FakePanel $panel;

    protected function getEnvironmentSetUp($app): void
    {
        $views = sys_get_temp_dir() . '/modpackinstaller-test-views-egg';
        @mkdir($views . '/admin/extensions/modpackinstaller', 0777, true);
        copy(dirname(__DIR__, 2) . '/admin/view.blade.php', $views . '/admin/extensions/modpackinstaller/index.blade.php');
        $app['config']->set('view.paths', [$views]);
        $app['config']->set('app.key', self::testAppKey());
    }

    protected function setUp(): void
    {
        parent::setUp();
        FakeDb::$data = [];
        Http::preventStrayRequests();
        $this->panel = new FakePanel();
        $this->app->instance(PanelGateway::class, $this->panel);
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class);
    }

    protected function defineRoutes($router): void
    {
        // As Blueprint registers them (READ: routes/blueprint.php); the admin middleware is the panel's.
        Route::middleware('web')->group(function () {
            Route::get('/admin/extensions/modpackinstaller', [modpackinstallerExtensionController::class, 'index'])
                ->name('admin.extensions.modpackinstaller.index');
            Route::patch('/admin/extensions/modpackinstaller', [modpackinstallerExtensionController::class, 'update']);
            Route::post('/admin/extensions/modpackinstaller', [modpackinstallerExtensionController::class, 'post']);
        });
    }

    private function admin(bool $root = true): User
    {
        $u = new User();
        $u->forceFill(['id' => 1, 'root_admin' => $root]);

        return $u;
    }

    private static function egg(): array
    {
        return json_decode(file_get_contents(ModpackEgg::file()), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_opening_the_page_and_saving_settings_never_import_the_egg(): void
    {
        $this->actingAs($this->admin());
        $this->get('/admin/extensions/modpackinstaller')->assertOk()
            ->assertSee('Import egg')->assertSee('Uninstalling this extension does not remove the egg', false)
            ->assertSee('Import the egg above first.');
        $this->patch('/admin/extensions/modpackinstaller', ['api_key' => ''])->assertRedirect();
        $this->patch('/admin/extensions/modpackinstaller', ['remove_key' => '1'])->assertOk();

        $this->assertSame([], $this->panel->imports);
        $this->assertSame([], $this->panel->updates);
        $this->assertArrayNotHasKey('modpackinstaller::egg_id', FakeDb::$data);
    }

    public function test_the_button_imports_into_the_minecraft_nest_then_updates_in_place(): void
    {
        $this->actingAs($this->admin());
        $this->post('/admin/extensions/modpackinstaller', ['action' => 'import_egg'])->assertOk()
            ->assertSee('was imported into the Minecraft nest (ID 7)', false)->assertSee('Update egg');
        $this->assertSame([[ModpackEgg::file(), 1]], $this->panel->imports);
        $this->assertSame(7, FakeDb::$data['modpackinstaller::egg_id']);

        $this->post('/admin/extensions/modpackinstaller', ['action' => 'import_egg'])->assertOk()
            ->assertSee('(ID 7) was updated', false);
        $this->assertCount(1, $this->panel->imports, 'A second press must not import a second copy.');
        $this->assertSame([[7, ModpackEgg::file()]], $this->panel->updates);

        $this->get('/admin/extensions/modpackinstaller')->assertOk()->assertSee('egg ID 7')->assertSee('Create server');
    }

    public function test_a_deleted_egg_is_imported_again(): void
    {
        FakeDb::$data['modpackinstaller::egg_id'] = 42;
        $this->actingAs($this->admin());
        $this->post('/admin/extensions/modpackinstaller', ['action' => 'import_egg'])->assertOk();
        $this->assertCount(1, $this->panel->imports);
        $this->assertSame([], $this->panel->updates);
    }

    public function test_no_minecraft_nest_means_no_import(): void
    {
        $this->panel->minecraftNest = null;
        $this->actingAs($this->admin());
        $this->post('/admin/extensions/modpackinstaller', ['action' => 'import_egg'])->assertOk()
            ->assertSee('no nest named', false);
        $this->assertSame([], $this->panel->imports);
    }

    public function test_only_the_import_action_and_only_for_a_root_admin(): void
    {
        $this->actingAs($this->admin());
        $this->post('/admin/extensions/modpackinstaller', ['action' => 'delete_everything'])->assertSessionHasErrors('action');
        $this->actingAs($this->admin(false));
        $this->post('/admin/extensions/modpackinstaller', ['action' => 'import_egg'])->assertForbidden();
        $this->assertSame([], $this->panel->imports);
    }

    /**
     * The proposed image must be selected after the image list is filled (live check 2026-12-08: selecting it first left
     * Java 25, the list's first entry, selected while the hint said Java 21). No JS test runner: checks the order in the
     * page's script.
     */
    public function test_the_form_selects_the_proposed_image_after_filling_the_image_list(): void
    {
        $view = file_get_contents(dirname(__DIR__, 2) . '/admin/view.blade.php');
        $lookup = substr($view, strpos($view, 'function lookup('), strpos($view, 'function versionChanged(') - strpos($view, 'function lookup('));
        $this->assertNotFalse(strpos($lookup, 'return loadOptions();'));
        $this->assertGreaterThan(strpos($lookup, 'return loadOptions();'), strpos($lookup, 'versionChanged();'),
            'versionChanged() must run after loadOptions() has filled the image list.');
        $this->assertSame(1, substr_count($lookup, 'versionChanged();'));
    }

    // ---- item 18: the selected-pack card ----------------------------------------------------------------------------

    public function test_without_the_egg_the_page_has_no_create_form_or_card(): void
    {
        $this->actingAs($this->admin());
        $this->get('/admin/extensions/modpackinstaller')->assertOk()
            ->assertDontSee('id="mpi-search-block"', false)->assertDontSee('id="mpi-selected"', false)
            ->assertDontSee('Change pack');
    }

    /**
     * The form has the search block and the selected-pack card (name, authors, Minecraft version, loader, Change pack).
     * With MPI_DUMP_VIEW=1 the rendered page is written to .tests/browser/out/admin.html for the browser test
     * (.tests/browser/selected-pack.test.mjs), which runs this test first.
     */
    public function test_dump_admin_page_with_the_create_form(): void
    {
        $this->actingAs($this->admin());
        $this->post('/admin/extensions/modpackinstaller', ['action' => 'import_egg'])->assertOk();
        $html = $this->get('/admin/extensions/modpackinstaller')->assertOk()->getContent();
        foreach (['mpi-search-block', 'mpi-q', 'mpi-results', 'mpi-selected', 'mpi-sel-name', 'mpi-sel-authors',
            'mpi-sel-mc', 'mpi-sel-loader', 'mpi-sel-link', 'mpi-change', 'mpi-form', 'mpi-create-btn'] as $id) {
            $this->assertSame(1, substr_count($html, 'id="' . $id . '"'), $id);
        }
        // The card is inside the form, so it shows exactly when the form shows; the search is outside it.
        $this->assertGreaterThan(strpos($html, 'id="mpi-form"'), strpos($html, 'id="mpi-selected"'));
        $this->assertLessThan(strpos($html, 'id="mpi-form"'), strpos($html, 'id="mpi-results"'));
        if (getenv('MPI_DUMP_VIEW') === '1') {
            $out = dirname(__DIR__) . '/browser/out';
            @mkdir($out, 0777, true);
            file_put_contents($out . '/admin.html', $html);
        }
    }

    /** No JS runner in PHPUnit: the browser test checks the behaviour, these pin the key lines in the script. */
    public function test_the_script_clears_and_hides_the_search_when_a_pack_is_selected(): void
    {
        $view = file_get_contents(dirname(__DIR__, 2) . '/admin/view.blade.php');
        $select = self::fn($view, 'selectPack');
        $this->assertStringContainsString("\$('mpi-q').value = '';", $select);
        $this->assertStringContainsString("show('mpi-search-block', false);", $select);
        $this->assertStringContainsString("state.pack = null;", self::fn($view, 'resetPack'));
        $create = self::fn($view, 'create');
        $guard = strpos($create, "if (!state.pack || state.busy || \$('mpi-search-block').style.display !== 'none' || \$('mpi-q').value.trim() !== '')");
        $this->assertNotFalse($guard, 'create() must refuse without a selected pack or with search text present.');
        $this->assertLessThan(strpos($create, "call('POST', '/create'"), $guard);
        $this->assertStringContainsString('mod_id: state.pack.id', $create);
    }

    private static function fn(string $view, string $name): string
    {
        $start = strpos($view, 'function ' . $name . '(');
        self::assertNotFalse($start, $name);
        $end = strpos($view, "\n  function ", $start + 1);

        return substr($view, $start, $end === false ? null : $end - $start);
    }

    // ---- the shipped egg file -------------------------------------------------------------------------------------

    public function test_the_egg_file_is_a_valid_ptdl_v2_egg_with_our_images(): void
    {
        $egg = self::egg();
        $this->assertSame('PTDL_v2', $egg['meta']['version']);
        $this->assertSame(ModpackEgg::NAME, $egg['name']);
        $this->assertNotFalse(filter_var($egg['author'], FILTER_VALIDATE_EMAIL), 'The panel requires an e-mail address as author.');
        $this->assertSame(array_values(JavaPicker::IMAGES), array_values(array_reverse($egg['docker_images'])));
        $this->assertSame('bash ./{{START_SCRIPT}}', $egg['startup']);
        $this->assertSame(['server.properties'], array_keys(json_decode($egg['config']['files'], true)));
        $this->assertStringContainsString('{{server.build.default.port}}', $egg['config']['files']);
        $this->assertSame('stop', $egg['config']['stop']);
        $this->assertCount(1, $egg['variables']);
    }

    public function test_the_egg_never_accepts_the_eula_or_downloads_anything(): void
    {
        $raw = strtolower(file_get_contents(ModpackEgg::file()));
        $this->assertStringNotContainsString('eula=true', $raw);
        $this->assertStringNotContainsString('eula.txt', $raw);
        $script = self::egg()['scripts']['installation']['script'];
        foreach (['curl', 'wget', 'http', 'eula'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $script);
        }
    }

    public function test_the_start_script_variable_takes_only_a_plain_sh_file_name_or_nothing(): void
    {
        $var = self::egg()['variables'][0];
        $this->assertSame('START_SCRIPT', $var['env_variable']);
        $this->assertFalse($var['user_editable'], 'Users must not be able to point the startup at another file.');
        $this->assertSame('', $var['default_value']);
        $ok = fn ($v) => !Validator::make(['v' => $v], ['v' => $var['rules']])->fails();
        foreach (['', 'ServerStart.sh', 'startserver.sh', 'start-server_2.sh'] as $v) {
            $this->assertTrue($ok($v), "\"$v\" should pass");
        }
        foreach (['../start.sh', 'a/start.sh', 'start .sh', 'start.bat', 'start.sh;rm -rf /', '$(x).sh', '.sh', str_repeat('a', 62) . '.sh'] as $v) {
            $this->assertFalse($ok($v), "\"$v\" should fail");
        }
    }
}
