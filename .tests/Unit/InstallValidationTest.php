<?php

namespace ModpackInstaller\Tests;

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Pterodactyl\Models\Server;

/**
 * /install takes mod_id and server_pack_file_id from the browser. Before anything is downloaded they are checked
 * against what CurseForge returns: the project is a Minecraft modpack, the file belongs to it and is a server pack.
 */
class InstallValidationTest extends ControllerTestCase
{
    public static function refusals(): array
    {
        return [
            'project of another class (a mod)' => [['classId' => 6], [], 'is not a Minecraft modpack', 1],
            'project without a class' => [['classId' => null], [], 'is not a Minecraft modpack', 1],
            'project of another game' => [['gameId' => 1], [], 'is not a Minecraft modpack', 1],
            'project without a game' => [['gameId' => null], [], 'is not a Minecraft modpack', 1],
            'CurseForge answers with another project' => [['id' => 7], [], 'unexpected data', 1],
            'file of another project' => [[], ['modId' => 999], 'does not belong to this modpack', 2],
            'file without a project' => [[], ['modId' => null], 'does not belong to this modpack', 2],
            'file is not a server pack' => [[], ['isServerPack' => false, 'fileName' => 'some-mod.jar'], 'is not a server pack', 2],
            'file does not say it is a server pack' => [[], ['isServerPack' => null], 'is not a server pack', 2],
            'isServerPack is the string "true"' => [[], ['isServerPack' => 'true'], 'is not a server pack', 2],
            'CurseForge answers with another file' => [[], ['id' => 2003], 'unexpected data', 2],
            'file is not available' => [[], ['isAvailable' => false], 'not available', 2],
            'file without a name' => [[], ['fileName' => null], 'unusable file name', 2],
            'file name is a directory' => [[], ['fileName' => '..'], 'unusable file name', 2],
            'file name with a control character' => [[], ['fileName' => "a\nb.zip"], 'unusable file name', 2],
        ];
    }

    #[DataProvider('refusals')]
    public function test_install_is_refused_before_anything_is_downloaded(array $mod, array $file, string $message, int $apiCalls): void
    {
        $this->fakeInstallable($mod, $file);
        $installer = new RecordingInstaller();

        $response = $this->controller($installer)->install($this->request(['mod_id' => 1001, 'server_pack_file_id' => 2002]), new Server());

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString($message, $this->body($response)['error']);
        $this->assertSame([], $installer->calls, 'Nothing may reach the node.');
        Http::assertSentCount($apiCalls);
        Http::assertNotSent(fn (HttpRequest $r) => parse_url($r->url(), PHP_URL_HOST) !== 'api.curseforge.com');
    }

    public function test_a_valid_server_pack_of_a_minecraft_modpack_is_installed(): void
    {
        $this->fakeInstallable();
        $installer = new RecordingInstaller();

        $response = $this->controller($installer)->install($this->request(['mod_id' => 1001, 'server_pack_file_id' => 2002]), new Server());

        $this->assertSame(202, $response->getStatusCode());
        $body = $this->body($response);
        $this->assertSame(['status' => 'started', 'file' => 'ServerPack-1.0.zip'], array_diff_key($body, ['jobId' => 1]));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $body['jobId']);
        $this->assertSame(['jobId' => $body['jobId'], 'state' => 'installed', 'step' => 'done', 'percent' => null,
            'message' => null, 'warnings' => []], array_diff_key($this->jobStatus(new Server()), ['startedAt' => 1]));
        $this->assertCount(1, $installer->calls);
    }

    public function test_ids_sent_as_strings_by_curseforge_are_accepted(): void
    {
        $this->fakeInstallable(['id' => '1001', 'gameId' => '432', 'classId' => '4471'], ['id' => '2002', 'modId' => '1001']);

        $response = $this->controller()->install($this->request(['mod_id' => 1001, 'server_pack_file_id' => 2002]), new Server());

        $this->assertSame(202, $response->getStatusCode());
    }

    public function test_a_path_in_the_file_name_is_reduced_to_its_last_part(): void
    {
        $this->fakeInstallable([], ['fileName' => '../../etc/..\\evil/pack.zip']);
        $installer = new RecordingInstaller();

        $this->controller($installer)->install($this->request(['mod_id' => 1001, 'server_pack_file_id' => 2002]), new Server());

        $this->assertSame('pack.zip', $installer->calls[0][2]);
    }

    public function test_the_distribution_refusal_still_comes_first_for_a_valid_modpack(): void
    {
        $this->fakeInstallable(['allowModDistribution' => false], ['isServerPack' => false]);

        $body = $this->body($this->controller()->install($this->request(['mod_id' => 1001, 'server_pack_file_id' => 2002]), new Server()));

        $this->assertTrue($body['distributionDisabled']);
        Http::assertSentCount(1);
    }

    public function test_lookup_by_id_refuses_a_project_that_is_not_a_minecraft_modpack(): void
    {
        foreach ([['classId' => 6], ['classId' => null], ['gameId' => 1]] as $overrides) {
            Http::fake([self::API . '/v1/mods/1001' => Http::response(['data' => self::mod($overrides)])]);

            $response = $this->controller()->resolve($this->request(['query' => '1001']), new Server());

            $this->assertSame(422, $response->getStatusCode());
            $this->assertSame('Project 1001 is not a Minecraft modpack.', $this->body($response)['error']);
        }
    }

    public function test_bad_input_is_rejected_by_validation(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->controller()->install($this->request(['mod_id' => '1001/../2', 'server_pack_file_id' => 2002]), new Server());
    }
}
