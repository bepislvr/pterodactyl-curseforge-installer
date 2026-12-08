<?php

namespace Pterodactyl\BlueprintFramework\Extensions\modpackinstaller;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pterodactyl\Http\Controllers\Controller;

/**
 * JSON endpoints of the admin page's "create a server from a modpack" form (routers/web.php).
 *
 * Root admins only: the route group carries the panel's admin middleware, and every action checks root_admin again,
 * so a mistake in the route file cannot open these endpoints. Every answer carries Cache-Control: no-store.
 */
class AdminCreateController extends Controller
{
    public function __construct(
        private CurseForgeClient $curseforge,
        private ServerCreationRun $creation,
        private CreateRunStore $runs,
    ) {
    }

    /** Our own values for the form: the egg's images, and the nodes with their free allocations. */
    public function options(Request $request, ModpackEgg $egg, PanelGateway $panel): JsonResponse
    {
        self::guard($request);
        $current = $egg->current();

        return self::json([
            'egg' => $current === null ? null : ['id' => $current['id'], 'images' => $current['images']],
            'javaImages' => array_map(fn ($java, $image) => ['java' => $java, 'image' => $image], array_keys(JavaPicker::IMAGES), JavaPicker::IMAGES),
            'nodes' => $panel->nodeOptions(),
        ]);
    }

    public function search(Request $request): JsonResponse
    {
        self::guard($request);
        $data = $request->validate([
            'query' => 'nullable|string|max:100',
            'index' => 'nullable|integer|min:0|max:9950',
        ]);
        try {
            return self::json($this->curseforge->searchModpacks($data['query'] ?? '', (int) ($data['index'] ?? 0), 20));
        } catch (CurseForgeException $e) {
            return self::cfError($e);
        }
    }

    /** The pack and its server pack versions, each with the Java image our mapping proposes. */
    public function resolve(Request $request): JsonResponse
    {
        self::guard($request);
        $data = $request->validate(['query' => 'required|string|max:255']);
        try {
            $mod = $this->curseforge->resolveModpack($data['query']);
            $files = $this->curseforge->serverPackFiles($mod['id']);
        } catch (CurseForgeException $e) {
            return self::cfError($e);
        }
        if ($files['versions'] === []) {
            return self::json(['error' => 'This modpack has no server pack. Only packs with an official server pack are supported.'], 422);
        }
        $versions = array_map(fn (array $v) => $v + [
            'minecraft' => JavaPicker::minecraftVersion($v['gameVersions']),
            'suggestedImage' => JavaPicker::imageFor($v['gameVersions']),
            'loaders' => LoaderCheck::packLoaders($v['gameVersions']),
        ], $files['versions']);

        return self::json(['modpack' => $mod, 'versions' => $versions, 'filesChecked' => $files['filesChecked']]);
    }

    public function create(Request $request): JsonResponse
    {
        self::guard($request);
        $d = $request->validate([
            'mod_id' => 'required|integer|min:1',
            'server_pack_file_id' => 'required|integer|min:1',
            'name' => 'required|string|min:1|max:191',
            'owner' => 'required|string|max:191',
            'node_id' => 'required|integer|min:1',
            'allocation_id' => 'required|integer|min:1',
            'memory' => 'required|integer|min:128|max:1048576',
            'disk' => 'required|integer|min:1024|max:104857600',
            'cpu' => 'required|integer|min:0|max:100000',
            'image' => 'required|string|max:191',
            'confirm_bootstrap' => 'sometimes|boolean',
        ]);
        [$status, $body] = $this->creation->start([
            'mod_id' => (int) $d['mod_id'], 'server_pack_file_id' => (int) $d['server_pack_file_id'],
            'name' => $d['name'], 'owner' => $d['owner'], 'node_id' => (int) $d['node_id'],
            'allocation_id' => (int) $d['allocation_id'], 'memory' => (int) $d['memory'], 'disk' => (int) $d['disk'],
            'cpu' => (int) $d['cpu'], 'image' => $d['image'], 'confirm_bootstrap' => $request->boolean('confirm_bootstrap'),
        ]);

        return self::json($body, $status);
    }

    public function status(Request $request, string $run): JsonResponse
    {
        self::guard($request);
        $state = CreateRunStore::validId($run) ? $this->runs->get($run) : null;
        if ($state === null) {
            return self::json(['state' => 'none']);
        }

        return self::json(array_intersect_key($state, array_flip(['id', 'state', 'step', 'percent', 'message', 'warnings',
            'serverId', 'serverIdentifier', 'image', 'startScript', 'deletable', 'contentsChecked', 'startedAt'])));
    }

    public function deleteServer(Request $request, string $run): JsonResponse
    {
        self::guard($request);
        $d = $request->validate(['confirm_name' => 'required|string|max:191']);
        if (!CreateRunStore::validId($run)) {
            return self::json(['error' => 'Unknown run.'], 422);
        }
        [$status, $body] = $this->creation->deleteServer($run, $d['confirm_name']);

        return self::json($body, $status);
    }

    /** Second guard behind the route middleware. */
    public static function guard(Request $request): void
    {
        $user = $request->user();
        if (!$user || !$user->root_admin) {
            abort(403, 'Administrators only.');
        }
    }

    private static function cfError(CurseForgeException $e): JsonResponse
    {
        $body = ['error' => $e->getMessage()];
        if ($e instanceof DistributionDisabledException) {
            $body['distributionDisabled'] = true;
            $body['projectUrl'] = $e->projectUrl;
        }

        return self::json($body, 422);
    }

    private static function json(array $body, int $status = 200): JsonResponse
    {
        $response = new JsonResponse($body, $status);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
