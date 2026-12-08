<?php

namespace Pterodactyl\Models;

/** Test stub for the panel's Server model: only what the extension's controller touches. */
class Server
{
    public string $uuid = '00000000-0000-0000-0000-000000000001';

    /** null when installed; 'installing', 'install_failed', 'suspended', ... otherwise. */
    public ?string $status = null;
}
