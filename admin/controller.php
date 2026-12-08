<?php

namespace Pterodactyl\Http\Controllers\Admin\Extensions\modpackinstaller;

use Illuminate\Http\RedirectResponse;
use Illuminate\View\Factory as ViewFactory;
use Illuminate\View\View;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\ApiKeyStore;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\CurseForgeClient;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\ModpackEgg;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\PanelGateway;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\Admin\BlueprintAdminLibrary as BlueprintExtensionLibrary;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Http\Requests\Admin\AdminFormRequest;

// Naming is fixed by Blueprint: namespace Pterodactyl\Http\Controllers\Admin\Extensions\{identifier},
// class {identifier}ExtensionController (routes/blueprint.php builds the class name from the identifier).
class modpackinstallerExtensionController extends Controller
{
    private ApiKeyStore $keys;

    private ModpackEgg $egg;

    public function __construct(
        private ViewFactory $view,
        private BlueprintExtensionLibrary $blueprint,
        private PanelGateway $panel,
    ) {
        $this->keys = new ApiKeyStore($blueprint);
        $this->egg = new ModpackEgg($panel, $blueprint);
    }

    public function index(): View
    {
        return $this->page();
    }

    /**
     * @param array{status:string,message:string,ok:bool}|null $idCheck result of the ID check for this request only
     */
    private function page(?array $idCheck = null, bool $keyRemoved = false, ?array $eggResult = null): View
    {
        // Reading the status also encrypts a key that an older version stored as plain text.
        $status = $this->keys->status();

        return $this->view->make('admin.extensions.modpackinstaller.index', [
            'root' => '/admin/extensions/modpackinstaller',
            'blueprint' => $this->blueprint,
            'hasKey' => $status !== ApiKeyStore::NONE,
            'keyUnreadable' => $status === ApiKeyStore::UNREADABLE,
            'gameId' => CurseForgeClient::GAME_ID_MINECRAFT,
            'classId' => CurseForgeClient::CLASS_ID_MODPACKS,
            'idCheck' => $idCheck,
            'keyRemoved' => $keyRemoved,
            // Our own values only: the egg's panel ID and our fixed egg name.
            'egg' => $this->egg->current(),
            'eggResult' => $eggResult,
            'eggName' => ModpackEgg::NAME,
        ]);
    }

    public function update(modpackinstallerExtensionRequest $request, CurseForgeClient $curseForge): View|RedirectResponse
    {
        // The API terms require deleting every copy of the key when access ends, so it must be removable here.
        if ($request->boolean('remove_key')) {
            $this->keys->forget();

            return $this->page(null, true);
        }

        // The stored key is never sent back to the browser, so a blank field means "keep the current key".
        $key = trim((string) $request->input('api_key', ''));
        if ($key === '') {
            return redirect()->route('admin.extensions.modpackinstaller.index');
        }

        // Save first (encrypted); the ID check only informs the admin and never blocks saving.
        $this->keys->save($key);

        // The result quotes names CurseForge returned. It is rendered in this response and not put in the session,
        // because data obtained through the API must not be saved (API terms 3.1).
        return $this->page($curseForge->checkIds($key)->toArray());
    }

    /**
     * POST: the "Import egg" button, the only place the extension's egg is imported (or updated in place). Root
     * admins only (Blueprint's admin routes carry the panel's admin middleware); checked again here.
     */
    public function post(modpackinstallerEggRequest $request): View
    {
        if (!$request->user()?->root_admin) {
            abort(403);
        }
        if ($request->input('action') !== 'import_egg') {
            return $this->page(null, false, ['ok' => false, 'message' => 'Unknown action.']);
        }
        $nest = $this->panel->minecraftNestId();
        if ($nest === null) {
            return $this->page(null, false, ['ok' => false, 'message' => 'The panel has no nest named "Minecraft", so the egg was not imported.']);
        }
        try {
            $result = $this->egg->importOrUpdate($nest);
        } catch (\Throwable $e) {
            return $this->page(null, false, ['ok' => false, 'message' => 'The panel could not import the egg: ' . $e->getMessage()]);
        }

        return $this->page(null, false, ['ok' => true, 'message' => $result['action'] === 'updated'
            ? sprintf('The egg "%s" (ID %d) was updated from the copy shipped with the extension.', ModpackEgg::NAME, $result['id'])
            : sprintf('The egg "%s" was imported into the Minecraft nest (ID %d).', ModpackEgg::NAME, $result['id'])]);
    }
}

class modpackinstallerEggRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return ['action' => 'required|string|in:import_egg'];
    }
}

class modpackinstallerExtensionRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return [
            'api_key' => 'nullable|string|max:255',
            'remove_key' => 'nullable|boolean',
        ];
    }
}
