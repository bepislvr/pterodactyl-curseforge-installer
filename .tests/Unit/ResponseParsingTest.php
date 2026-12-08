<?php

namespace ModpackInstaller\Tests;

use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Pterodactyl\Models\Server;

/**
 * CurseForge's response shapes are known from the documentation only. Whatever arrives, the endpoints must answer
 * with {"error": ...} and HTTP 422 or with usable data, never with a PHP error (which would be a generic 500).
 */
class ResponseParsingTest extends ControllerTestCase
{
    public static function oddBodies(): array
    {
        return [
            'data is null' => [['data' => null]],
            'data is a string' => [['data' => 'nope']],
            'data is a number' => [['data' => 5]],
            'data is an empty list' => [['data' => []]],
            'data is a list of strings' => [['data' => ['a', 'b']]],
            'no data key' => [['oops' => true]],
            'not json' => ['<html>Bad gateway</html>'],
            'empty body' => [''],
            'json null' => ['null'],
            'json string' => ['"x"'],
            'project without id' => [['data' => ['name' => 'P', 'gameId' => 432, 'classId' => 4471]]],
            'project without name' => [['data' => ['id' => 1001, 'gameId' => 432, 'classId' => 4471]]],
            'project with array fields' => [['data' => ['id' => [1], 'name' => ['x'], 'slug' => ['y'], 'gameId' => [], 'classId' => []]]],
        ];
    }

    #[DataProvider('oddBodies')]
    public function test_lookup_by_id_answers_with_an_error_message(array|string $body): void
    {
        Http::fake([self::API . '/*' => Http::response($body)]);

        $response = $this->controller()->resolve($this->request(['query' => '1001']), new Server());

        $this->assertSame(422, $response->getStatusCode());
        $this->assertNotSame('', $this->body($response)['error']);
    }

    #[DataProvider('oddBodies')]
    public function test_lookup_by_slug_answers_with_an_error_message(array|string $body): void
    {
        Http::fake([self::API . '/*' => Http::response($body)]);

        $response = $this->controller()->resolve($this->request(['query' => 'some-pack']), new Server());

        $this->assertSame(422, $response->getStatusCode());
        $this->assertNotSame('', $this->body($response)['error']);
    }

    #[DataProvider('oddBodies')]
    public function test_install_answers_with_an_error_message_for_an_odd_project(array|string $body): void
    {
        Http::fake([self::API . '/*' => Http::response($body)]);
        $installer = new RecordingInstaller();

        $response = $this->controller($installer)->install($this->request(['mod_id' => 1001, 'server_pack_file_id' => 2002]), new Server());

        $this->assertSame(422, $response->getStatusCode());
        $this->assertNotSame('', $this->body($response)['error']);
        $this->assertSame([], $installer->calls);
    }

    #[DataProvider('oddBodies')]
    public function test_install_answers_with_an_error_message_for_an_odd_file(array|string $body): void
    {
        Http::fake([
            self::API . '/v1/mods/1001/files/2002' => Http::response($body),
            self::API . '/v1/mods/1001' => Http::response(['data' => self::mod()]),
        ]);
        $installer = new RecordingInstaller();

        $response = $this->controller($installer)->install($this->request(['mod_id' => 1001, 'server_pack_file_id' => 2002]), new Server());

        $this->assertSame(422, $response->getStatusCode());
        $this->assertNotSame('', $this->body($response)['error']);
        $this->assertSame([], $installer->calls);
    }

    #[DataProvider('oddBodies')]
    public function test_the_file_list_answers_with_an_error_message(array|string $body): void
    {
        Http::fake([
            self::API . '/v1/mods/1001/files*' => Http::response($body),
            self::API . '/v1/mods/1001' => Http::response(['data' => self::mod()]),
        ]);

        $response = $this->controller()->resolve($this->request(['query' => '1001']), new Server());

        $this->assertSame(422, $response->getStatusCode());
        $this->assertNotSame('', $this->body($response)['error']);
    }

    #[DataProvider('oddBodies')]
    public function test_search_answers_with_an_error_or_an_empty_list(array|string $body): void
    {
        Http::fake([self::API . '/*' => Http::response($body)]);

        $response = $this->controller()->search($this->request(['query' => 'abc']), new Server());

        if ($response->getStatusCode() === 200) {
            $this->assertSame([], $this->body($response)['results']);
        } else {
            $this->assertSame(422, $response->getStatusCode());
            $this->assertNotSame('', $this->body($response)['error']);
        }
    }

    public function test_search_keeps_usable_hits_and_drops_the_rest(): void
    {
        Http::fake([self::API . '/*' => Http::response([
            'data' => [
                ['id' => 5, 'name' => 'Only id and name'],
                ['name' => 'No id'],
                ['id' => 6],
                'a string',
                null,
                ['id' => 7, 'name' => 'Odd fields', 'slug' => ['x'], 'summary' => null, 'logo' => 'x', 'latestFiles' => 'x',
                    'authors' => 'x', 'links' => 'x', 'downloadCount' => 'many', 'allowModDistribution' => 'no'],
                ['id' => 8, 'name' => 'Http thumb', 'logo' => ['thumbnailUrl' => 'http://media.forgecdn.net/x.png'],
                    'latestFiles' => [null, 'x', ['serverPackFileId' => 0], ['serverPackFileId' => 9]]],
            ],
            'pagination' => 'x',
        ])]);

        $response = $this->controller()->search($this->request(['query' => 'abc']), new Server());
        $body = $this->body($response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([5, 7, 8], array_column($body['results'], 'id'));
        $this->assertSame([
            'id' => 5, 'name' => 'Only id and name', 'slug' => '', 'summary' => '', 'thumbnailUrl' => null, 'downloadCount' => 0,
            'hasServerPack' => false, 'authors' => [], 'projectUrl' => null, 'distributionDisabled' => false,
        ], $body['results'][0]);
        $this->assertSame(0, $body['results'][1]['downloadCount']);
        $this->assertNull($body['results'][2]['thumbnailUrl']);
        $this->assertTrue($body['results'][2]['hasServerPack']);
        $this->assertFalse($body['hasMore']);
    }

    public function test_the_file_list_keeps_usable_entries_and_drops_the_rest(): void
    {
        Http::fake([
            self::API . '/v1/mods/1001/files*' => Http::response(['data' => [
                ['id' => 1, 'serverPackFileId' => 2],
                ['id' => 3, 'serverPackFileId' => 4, 'displayName' => null, 'fileName' => 'named.zip', 'gameVersions' => 'x', 'fileDate' => 5],
                ['id' => 5, 'serverPackFileId' => 6, 'displayName' => 'Shown', 'gameVersions' => ['1.20.1', 7, null], 'fileDate' => '2026-02-02T00:00:00Z'],
                ['serverPackFileId' => 8],
                ['id' => 9],
                ['id' => 10, 'serverPackFileId' => 11, 'isAvailable' => false],
                ['id' => 'abc', 'serverPackFileId' => 12],
                'x',
                null,
            ]]),
            self::API . '/v1/mods/1001' => Http::response(['data' => self::mod()]),
        ]);

        $response = $this->controller()->resolve($this->request(['query' => '1001']), new Server());

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            ['fileId' => 5, 'serverPackFileId' => 6, 'displayName' => 'Shown', 'gameVersions' => ['1.20.1'], 'date' => '2026-02-02T00:00:00Z', 'fitWarnings' => []],
            ['fileId' => 1, 'serverPackFileId' => 2, 'displayName' => 'File 1', 'gameVersions' => [], 'date' => '', 'fitWarnings' => []],
            ['fileId' => 3, 'serverPackFileId' => 4, 'displayName' => 'named.zip', 'gameVersions' => [], 'date' => '', 'fitWarnings' => []],
        ], $this->body($response)['versions']);
    }

    public function test_a_project_without_a_slug_can_still_be_looked_up(): void
    {
        $mod = self::mod();
        unset($mod['slug'], $mod['links'], $mod['authors']);
        $this->fakeInstallable();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake([
            self::API . '/v1/mods/1001/files*' => Http::response(['data' => [self::listedFile(1)]]),
            self::API . '/v1/mods/1001' => Http::response(['data' => $mod]),
        ]);

        $body = $this->body($this->controller()->resolve($this->request(['query' => '1001']), new Server()));

        $this->assertSame(['id' => 1001, 'name' => 'Test Pack', 'slug' => '', 'authors' => [], 'projectUrl' => null], $body['modpack']);
    }

    public function test_error_statuses_from_curseforge_become_messages(): void
    {
        foreach ([400, 404, 500, 503] as $status) {
            Http::swap(new \Illuminate\Http\Client\Factory());
            Http::preventStrayRequests();
            Http::fake([self::API . '/*' => Http::response('<html>', $status)]);
            $server = new Server();

            foreach ([
                $this->controller()->search($this->request(['query' => 'abc']), $server),
                $this->controller()->resolve($this->request(['query' => '1001']), $server),
                $this->controller()->resolve($this->request(['query' => 'a-slug']), $server),
                $this->controller()->install($this->request(['mod_id' => 1001, 'server_pack_file_id' => 2002]), $server),
            ] as $response) {
                $this->assertSame(422, $response->getStatusCode());
                $this->assertNotSame('', $this->body($response)['error']);
            }
        }
    }
}
