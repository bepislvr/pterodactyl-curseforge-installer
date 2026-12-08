<?php

namespace Pterodactyl\Models;

/** Test stub for the panel's Server model: only what the extension's controller touches. */
class Server
{
    public string $uuid = '00000000-0000-0000-0000-000000000001';

    /** null when installed; 'installing', 'install_failed', 'suspended', ... otherwise. */
    public ?string $status = null;

    /** The server's Docker image, e.g. ghcr.io/pterodactyl/yolks:java_17. */
    public ?string $image = null;

    /** The egg relation; only its name is read (an object with a $name property). */
    public ?object $egg = null;
}
