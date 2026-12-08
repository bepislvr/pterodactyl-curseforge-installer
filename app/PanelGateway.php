<?php

namespace Pterodactyl\BlueprintFramework\Extensions\modpackinstaller;

use Illuminate\Http\UploadedFile;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Nest;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Eggs\Sharing\EggImporterService;
use Pterodactyl\Services\Eggs\Sharing\EggUpdateImporterService;
use Pterodactyl\Services\Servers\ServerCreationService;
use Pterodactyl\Services\Servers\ServerDeletionService;
use Pterodactyl\Services\Servers\StartupModificationService;

/**
 * Everything the server creation flow reads from or writes to the panel, through the panel's own models and services.
 * Kept in one class so the flow can be tested with a fake; only this class touches Eloquent models.
 */
class PanelGateway
{
    /** @return array{id:int,username:string}|null an existing user, by exact username or e-mail address */
    public function owner(string $login): ?array
    {
        $user = User::query()->where('username', $login)->orWhere('email', $login)->first();

        return $user ? ['id' => (int) $user->id, 'username' => (string) $user->username] : null;
    }

    /** @return array{id:int,name:string,maintenance:bool}|null */
    public function node(int $id): ?array
    {
        $node = Node::query()->find($id);

        return $node ? ['id' => (int) $node->id, 'name' => (string) $node->name, 'maintenance' => (bool) $node->maintenance_mode] : null;
    }

    /** @return array{id:int,node_id:int,server_id:?int,ip:string,port:int}|null */
    public function allocation(int $id): ?array
    {
        $a = Allocation::query()->find($id);

        return $a ? ['id' => (int) $a->id, 'node_id' => (int) $a->node_id, 'server_id' => $a->server_id === null ? null : (int) $a->server_id,
            'ip' => (string) $a->ip, 'port' => (int) $a->port] : null;
    }

    /** @return array{id:int,nest_id:int,name:string,startup:string,images:list<string>}|null */
    public function egg(int $id): ?array
    {
        $egg = Egg::query()->find($id);

        return $egg ? ['id' => (int) $egg->id, 'nest_id' => (int) $egg->nest_id, 'name' => (string) $egg->name,
            'startup' => (string) $egg->startup, 'images' => array_values($egg->docker_images ?? [])] : null;
    }

    /** The panel's stock "Minecraft" nest (owner's decision Q8: the egg goes there). */
    public function minecraftNestId(): ?int
    {
        $id = Nest::query()->where('name', 'Minecraft')->orderBy('id')->value('id');

        return $id === null ? null : (int) $id;
    }

    /** Nodes with their free allocations, for the form. @return list<array{id:int,name:string,allocations:list<array{id:int,label:string}>}> */
    public function nodeOptions(): array
    {
        return Node::query()->orderBy('name')->get()->map(fn ($node) => [
            'id' => (int) $node->id,
            'name' => (string) $node->name,
            'allocations' => Allocation::query()->where('node_id', $node->id)->whereNull('server_id')->orderBy('ip')->orderBy('port')->get()
                ->map(fn ($a) => ['id' => (int) $a->id, 'label' => ($a->ip_alias ?: $a->ip) . ':' . $a->port])->all(),
        ])->all();
    }

    /** @return array{id:int,uuid:string,identifier:string} */
    public function createServer(array $data): array
    {
        $server = app(ServerCreationService::class)->handle($data);

        return ['id' => (int) $server->id, 'uuid' => (string) $server->uuid, 'identifier' => (string) $server->uuidShort];
    }

    public function server(int $id): ?Server
    {
        return Server::query()->find($id);
    }

    /** @return array{name:string,status:?string,installed:bool}|null null when the server no longer exists */
    public function serverState(int $id): ?array
    {
        $s = Server::query()->find($id);

        return $s ? ['name' => (string) $s->name, 'status' => $s->status, 'installed' => $s->status === null && $s->installed_at !== null] : null;
    }

    /**
     * Sets the egg variable START_SCRIPT at admin level. The egg, startup command, image and skip_scripts are passed
     * again because the panel's service otherwise resets skip_scripts to false (READ: updateAdministrativeSettings()).
     */
    public function setStartScript(int $serverId, string $script): void
    {
        $server = Server::query()->findOrFail($serverId);
        app(StartupModificationService::class)->setUserLevel(User::USER_LEVEL_ADMIN)->handle($server, [
            'environment' => ['START_SCRIPT' => $script],
            'egg_id' => $server->egg_id,
            'startup' => $server->startup,
            'docker_image' => $server->image,
            'skip_scripts' => (bool) $server->skip_scripts,
        ]);
    }

    /** Deletes the server with the panel's own service (not forced: a Wings error stops the deletion). */
    public function deleteServer(int $serverId): void
    {
        app(ServerDeletionService::class)->handle(Server::query()->findOrFail($serverId));
    }

    public function importEgg(string $file, int $nestId): int
    {
        return (int) app(EggImporterService::class)->handle(self::upload($file), $nestId)->id;
    }

    public function updateEgg(int $eggId, string $file): void
    {
        app(EggUpdateImporterService::class)->handle(Egg::query()->findOrFail($eggId), self::upload($file));
    }

    /** The shipped egg file as an upload (test mode: it was not uploaded over HTTP). */
    private static function upload(string $file): UploadedFile
    {
        return new UploadedFile($file, 'modpack-server.json', 'application/json', null, true);
    }
}
