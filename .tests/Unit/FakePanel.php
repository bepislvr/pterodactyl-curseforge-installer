<?php

namespace ModpackInstaller\Tests;

use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\JavaPicker;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\ModpackEgg;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\PanelGateway;
use Pterodactyl\Models\Server;

/** In-memory stand-in for the panel's models and services, recording every change the creation flow asks for. */
class FakePanel extends PanelGateway
{
    public array $users = [1 => ['id' => 1, 'username' => 'admin', 'email' => 'admin@example.com']];
    public array $nodes = [1 => ['id' => 1, 'name' => 'Node 1', 'maintenance' => false], 2 => ['id' => 2, 'name' => 'Node 2', 'maintenance' => false]];
    public array $allocations = [
        10 => ['id' => 10, 'node_id' => 1, 'server_id' => null, 'ip' => '0.0.0.0', 'port' => 25566],
        11 => ['id' => 11, 'node_id' => 1, 'server_id' => 99, 'ip' => '0.0.0.0', 'port' => 25565],
        20 => ['id' => 20, 'node_id' => 2, 'server_id' => null, 'ip' => '0.0.0.0', 'port' => 25566],
    ];
    public array $eggs = [];
    public ?int $minecraftNest = 1;

    /** The data each createServer() call received. */
    public array $created = [];
    /** id => [name, uuid, deleted] */
    public array $servers = [];
    /** What serverState() reports in turn, as [status, installed]; the last entry repeats. */
    public array $states = [[null, true]];
    public int $stateReads = 0;
    public array $startScripts = [];
    public array $deleted = [];
    public array $imports = [];
    public array $updates = [];
    public ?\Throwable $createFail = null;
    public ?\Throwable $deleteFail = null;

    public function __construct()
    {
    }

    public function withEgg(int $id = 7): self
    {
        $this->eggs[$id] = ['id' => $id, 'nest_id' => 1, 'name' => ModpackEgg::NAME, 'startup' => 'bash ./{{START_SCRIPT}}', 'images' => array_values(JavaPicker::IMAGES)];

        return $this;
    }

    public function owner(string $login): ?array
    {
        foreach ($this->users as $u) {
            if ($u['username'] === $login || $u['email'] === $login) {
                return ['id' => $u['id'], 'username' => $u['username']];
            }
        }

        return null;
    }

    public function node(int $id): ?array
    {
        return $this->nodes[$id] ?? null;
    }

    public function allocation(int $id): ?array
    {
        return $this->allocations[$id] ?? null;
    }

    public function egg(int $id): ?array
    {
        return $this->eggs[$id] ?? null;
    }

    public function minecraftNestId(): ?int
    {
        return $this->minecraftNest;
    }

    public function nodeOptions(): array
    {
        return [];
    }

    public function createServer(array $data): array
    {
        if ($this->createFail !== null) {
            throw $this->createFail;
        }
        $this->created[] = $data;
        $id = 100 + count($this->created);
        $uuid = sprintf('00000000-0000-0000-0000-%012d', $id);
        $this->servers[$id] = ['name' => $data['name'], 'uuid' => $uuid, 'deleted' => false];
        $this->allocations[$data['allocation_id']]['server_id'] = $id;

        return ['id' => $id, 'uuid' => $uuid, 'identifier' => substr($uuid, 0, 8)];
    }

    public function server(int $id): ?Server
    {
        if (!isset($this->servers[$id]) || $this->servers[$id]['deleted']) {
            return null;
        }
        $server = new Server();
        $server->uuid = $this->servers[$id]['uuid'];

        return $server;
    }

    public function serverState(int $id): ?array
    {
        if (!isset($this->servers[$id]) || $this->servers[$id]['deleted']) {
            return null;
        }
        $this->stateReads++;
        [$status, $installed] = count($this->states) > 1 ? array_shift($this->states) : $this->states[0];

        return ['name' => $this->servers[$id]['name'], 'status' => $status, 'installed' => $installed];
    }

    public function setStartScript(int $serverId, string $script): void
    {
        $this->startScripts[$serverId] = $script;
    }

    public function deleteServer(int $serverId): void
    {
        if ($this->deleteFail !== null) {
            throw $this->deleteFail;
        }
        $this->deleted[] = $serverId;
        $this->servers[$serverId]['deleted'] = true;
    }

    public function importEgg(string $file, int $nestId): int
    {
        $this->imports[] = [$file, $nestId];
        $this->eggs[7] = ['id' => 7, 'nest_id' => $nestId, 'name' => json_decode(file_get_contents($file), true)['name'], 'startup' => '', 'images' => []];

        return 7;
    }

    public function updateEgg(int $eggId, string $file): void
    {
        $this->updates[] = [$eggId, $file];
    }
}
