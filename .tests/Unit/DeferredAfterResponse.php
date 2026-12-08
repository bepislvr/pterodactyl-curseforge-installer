<?php

namespace ModpackInstaller\Tests;

use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\AfterResponse;

/**
 * Stands in for AfterResponse. By default the job runs at once, inside install(), as if the response had been sent
 * and the process went on. With $hold = true the job is kept until runPending(), to look at the state while it waits.
 */
class DeferredAfterResponse extends AfterResponse
{
    public bool $hold = false;

    /** @var list<\Closure> */
    public array $pending = [];

    public function __construct()
    {
    }

    public function run(\Closure $work): void
    {
        if ($this->hold) {
            $this->pending[] = $work;

            return;
        }
        $work();
    }

    public function runPending(): void
    {
        while ($work = array_shift($this->pending)) {
            $work();
        }
    }
}
