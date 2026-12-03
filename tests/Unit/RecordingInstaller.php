<?php

namespace ModpackInstaller\Tests;

use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\InstallException;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\WingsPackInstaller;
use Pterodactyl\Models\Server;

/** Stands in for Wings: records what the controller would have had the node download. */
class RecordingInstaller extends WingsPackInstaller
{
    /** @var array<int,array{0:string,1:string,2:string}> */
    public array $calls = [];

    /** Runs while the "install" is in progress, e.g. to look at what is stored at that moment. */
    public ?\Closure $during = null;

    /** Thrown from pullAndExtract() when set, to act out a failing node. */
    public ?\Throwable $fail = null;

    public function __construct()
    {
    }

    public function pullAndExtract(Server $server, string $url, string $fileName): void
    {
        $this->calls[] = [$server->uuid, $url, $fileName];
        if ($this->during !== null) {
            ($this->during)($server, $url, $fileName);
        }
        if ($this->fail !== null) {
            throw $this->fail;
        }
    }
}
