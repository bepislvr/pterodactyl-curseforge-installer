<?php

namespace ModpackInstaller\Tests;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Pterodactyl\Models\Server;

/**
 * Server page: a pack whose loader or Minecraft version does not fit the server's egg or Java image gets a warning in
 * the lookup answer, before anything is extracted. Never a refusal; a missing loader means unknown.
 */
class FitWarningsTest extends ControllerTestCase
{
    private function server(string $egg, ?string $image): Server
    {
        $server = new Server();
        $server->egg = (object) ['name' => $egg];
        $server->image = $image;

        return $server;
    }

    private array $gameVersions = [];

    protected function setUp(): void
    {
        parent::setUp();
        // One fake for the whole test (the first matching fake wins), answering from $gameVersions.
        Http::fake(function ($request) {
            $url = $request->url();

            return match (true) {
                str_contains($url, '/v1/mods/1001/files/2002') => Http::response(['data' => self::serverPackFile()]),
                str_contains($url, '/v1/mods/1001/files') => Http::response(['data' => [self::listedFile(2001, ['serverPackFileId' => 2002, 'gameVersions' => $this->gameVersions])]]),
                str_contains($url, '/v1/mods/1001') => Http::response(['data' => self::mod()]),
                str_contains($url, 'forgecdn.net') => Http::response('', 200),
                default => Http::response('', 404),
            };
        });
    }

    private function lookup(Server $server, array $gameVersions): array
    {
        $this->gameVersions = $gameVersions;

        return $this->body($this->controller()->resolve($this->request(['query' => '1001']), $server));
    }

    public function test_a_neoforge_pack_on_a_forge_server_with_java_17_gets_both_warnings(): void
    {
        $body = $this->lookup($this->server('Forge Minecraft', 'ghcr.io/pterodactyl/yolks:java_17'), ['1.21.1', 'NeoForge']);
        $w = $body['versions'][0]['fitWarnings'];
        $this->assertCount(2, $w);
        $this->assertStringContainsString('This pack is for NeoForge', $w[0]);
        $this->assertStringContainsString('usually runs on Java 21', $w[1]);
    }

    public function test_a_fitting_or_unknown_pack_gets_none(): void
    {
        $this->assertSame([], $this->lookup($this->server('Forge Minecraft', 'ghcr.io/pterodactyl/yolks:java_17'), ['1.20.1', 'Forge'])['versions'][0]['fitWarnings']);
        $this->assertSame([], $this->lookup($this->server('Vanilla Minecraft', 'ghcr.io/pterodactyl/yolks:java_8'), ['1.12.2'])['versions'][0]['fitWarnings']);
        $this->assertSame([], $this->lookup(new Server(), ['1.21.1', 'Fabric'])['versions'][0]['fitWarnings']);
    }

    public function test_a_warning_never_blocks_the_install_and_is_not_stored(): void
    {
        $server = $this->server('Forge Minecraft', 'ghcr.io/pterodactyl/yolks:java_8');
        $this->assertCount(2, $this->lookup($server, ['1.21.1', 'NeoForge'])['versions'][0]['fitWarnings']);
        $installer = new RecordingInstaller();
        $installer->during = function () use ($server) {
            $this->assertStringNotContainsString('NeoForge', serialize(Cache::get('modpackinstaller:job:' . $server->uuid)));
        };

        $response = $this->controller($installer)->install($this->request(['mod_id' => 1001, 'server_pack_file_id' => 2002]), $server);
        $this->assertSame(202, $response->getStatusCode());
        $this->assertCount(1, $installer->calls);
        $this->assertSame([], $this->jobStatus($server)['warnings']);
    }
}
