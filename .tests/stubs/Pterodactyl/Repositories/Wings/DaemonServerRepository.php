<?php

namespace Pterodactyl\Repositories\Wings;

use Pterodactyl\Models\Server;

/** Test stub of the panel's DaemonServerRepository: only what the extension calls. */
class DaemonServerRepository
{
    public function setServer(Server $server): self
    {
        return $this;
    }

    public function getDetails(): array
    {
        throw new \LogicException('getDetails() is not faked in this test.');
    }
}
