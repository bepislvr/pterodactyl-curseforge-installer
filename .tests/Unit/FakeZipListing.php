<?php

namespace ModpackInstaller\Tests;

use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\InstallException;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\ZipListing;

/** Stands in for the CDN Range read: returns a fixed file list, or fails. */
class FakeZipListing extends ZipListing
{
    public array $names = ['startserver.sh', 'server-setup-config.yaml', 'README.md'];
    public ?InstallException $fail = null;
    /** @var list<string> */
    public array $urls = [];

    public function names(string $url): array
    {
        $this->urls[] = $url;
        if ($this->fail !== null) {
            throw $this->fail;
        }

        return $this->names;
    }
}
