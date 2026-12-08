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

    /** The expected size passed with each call, in the same order as $calls. @var array<int,?int> */
    public array $expectedSizes = [];

    /** Runs while the "install" is in progress, e.g. to look at what is stored at that moment. */
    public ?\Closure $during = null;

    /** Thrown from pullAndExtract() when set, to act out a failing node. */
    public ?\Throwable $fail = null;

    /** Warnings pullAndExtract() returns after a "successful" install. @var list<string> */
    public array $warnings = [];

    /** The power state the node reports, and how often it was asked. */
    public string $state = 'offline';
    public int $stateChecks = 0;

    /** Thrown from powerState() when set, to act out a node that cannot be reached. */
    public ?InstallException $stateFail = null;

    public function __construct()
    {
    }

    public function powerState(Server $server): string
    {
        $this->stateChecks++;
        if ($this->stateFail !== null) {
            throw $this->stateFail;
        }

        return $this->state;
    }

    /** Thrown from assertNameFree() when set, to act out a name that is already taken. */
    public ?InstallException $nameTaken = null;

    /** Steps the job would report, in order: passed to the progress callback before the install "finishes". @var list<array{0:string,1:?int}> */
    public array $steps = [['downloading', 0], ['downloading', 50], ['verifying', null], ['extracting', null], ['cleaning_up', null]];

    /** What rootEntries() lists after the "install" (Wings directory entries), and an optional failure. */
    public array $root = [];
    public ?InstallException $rootFail = null;

    public function rootEntries(Server $server): array
    {
        if ($this->rootFail !== null) {
            throw $this->rootFail;
        }

        return $this->root;
    }

    public function assertNameFree(Server $server, string $fileName): void
    {
        if ($this->nameTaken !== null) {
            throw $this->nameTaken;
        }
    }

    public function pullAndExtract(Server $server, string $url, string $fileName, ?int $expectedSize = null, ?\Closure $progress = null): array
    {
        foreach ($progress === null ? [] : $this->steps as [$step, $percent]) {
            $progress($step, $percent);
        }
        $this->calls[] = [$server->uuid, $url, $fileName];
        $this->expectedSizes[] = $expectedSize;
        if ($this->during !== null) {
            ($this->during)($server, $url, $fileName);
        }
        if ($this->fail !== null) {
            throw $this->fail;
        }

        return $this->warnings;
    }
}
