<?php

namespace Pterodactyl\Repositories\Wings;

use GuzzleHttp\Client;
use Pterodactyl\Models\Server;
use Psr\Http\Message\ResponseInterface;

/**
 * Test stub of the panel's DaemonFileRepository: only the methods the extension calls, with the panel's
 * signatures. Every method fails unless a test double overrides it.
 */
class DaemonFileRepository
{
    public function setServer(Server $server): self
    {
        return $this;
    }

    public function getHttpClient(array $headers = []): Client
    {
        throw new \LogicException('getHttpClient() is not faked in this test.');
    }

    public function getDirectory(string $path): array
    {
        throw new \LogicException('getDirectory() is not faked in this test.');
    }

    public function deleteFiles(?string $root, array $files): ResponseInterface
    {
        throw new \LogicException('deleteFiles() is not faked in this test.');
    }

    public function decompressFile(?string $root, string $file): ResponseInterface
    {
        throw new \LogicException('decompressFile() is not faked in this test.');
    }
}
