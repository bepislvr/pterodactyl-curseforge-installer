<?php

namespace ModpackInstaller\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\CurseForgeClient;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\CurseForgeException;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\Client\BlueprintClientLibrary;
use Pterodactyl\Models\Server;

/**
 * The download allowlist and the redirect handling: the only code that decides which URL a node is told to
 * download. https only, forgecdn.net and curseforge.com only, every redirect hop checked again.
 */
class CdnAllowlistTest extends ControllerTestCase
{
    private function client(): CurseForgeClient
    {
        return new CurseForgeClient(new BlueprintClientLibrary());
    }

    public static function allowedUrls(): array
    {
        return [
            ['https://edge.forgecdn.net/files/1/2/a.zip'],
            ['https://mediafilez.forgecdn.net/files/1/2/a.zip'],
            ['https://forgecdn.net/a.zip'],
            ['https://www.curseforge.com/api/v1/mods/1/files/2/download'],
            ['HTTPS://EDGE.FORGECDN.NET/a.zip'],
        ];
    }

    public static function refusedUrls(): array
    {
        return [
            'http' => ['http://edge.forgecdn.net/a.zip'],
            'ftp' => ['ftp://edge.forgecdn.net/a.zip'],
            'no scheme' => ['edge.forgecdn.net/a.zip'],
            'protocol-relative' => ['//edge.forgecdn.net/a.zip'],
            'lookalike suffix' => ['https://forgecdn.net.evil.com/a'],
            'lookalike prefix' => ['https://evilforgecdn.net/a'],
            'lookalike curseforge' => ['https://notcurseforge.com/a'],
            'userinfo trick' => ['https://user@forgecdn.net@evil.com/a'],
            'allowed host as userinfo' => ['https://edge.forgecdn.net@evil.com/a'],
            'backslash trick' => ['https://edge.forgecdn.net\\@evil.com/a'],
            'allowed host in query' => ['https://evil.com/?x=.forgecdn.net'],
            'allowed host in fragment' => ['https://evil.com#@edge.forgecdn.net'],
            'allowed host in path' => ['https://evil.com/edge.forgecdn.net/a.zip'],
            'trailing dot' => ['https://edge.forgecdn.net./a'],
            'ipv6 loopback' => ['https://[::1]/a'],
            'private address' => ['https://192.168.1.10/a.zip'],
            'localhost' => ['https://localhost/a.zip'],
            'empty' => [''],
            'javascript' => ['javascript:alert(1)'],
            'file' => ['file:///etc/passwd'],
        ];
    }

    #[DataProvider('allowedUrls')]
    public function test_https_urls_on_the_curseforge_hosts_are_allowed(string $url): void
    {
        $this->assertTrue(CurseForgeClient::isAllowedDownloadUrl($url));
    }

    #[DataProvider('refusedUrls')]
    public function test_everything_else_is_refused(string $url): void
    {
        $this->assertFalse(CurseForgeClient::isAllowedDownloadUrl($url));
    }

    #[DataProvider('refusedUrls')]
    public function test_a_refused_url_is_never_requested(string $url): void
    {
        Http::fake(['*' => Http::response('', 200)]);

        try {
            $this->client()->resolveCdnUrl($url);
            $this->fail('Not refused: ' . $url);
        } catch (CurseForgeException $e) {
            $this->assertStringContainsString('unexpected location', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    #[DataProvider('refusedUrls')]
    public function test_encoding_the_path_does_not_turn_a_refused_url_into_an_allowed_one(string $url): void
    {
        $this->assertFalse(CurseForgeClient::isAllowedDownloadUrl(CurseForgeClient::encodeDownloadUrl($url)));
    }

    // ---- redirects --------------------------------------------------------------------------------------------

    public function test_a_redirect_within_the_cdn_is_followed_with_head_and_the_final_url_is_returned(): void
    {
        Http::fake([
            'https://edge.forgecdn.net/*' => Http::response('', 302, ['Location' => 'https://mediafilez.forgecdn.net/files/1/2/a.zip']),
            'https://mediafilez.forgecdn.net/*' => Http::response('', 200),
        ]);

        $this->assertSame('https://mediafilez.forgecdn.net/files/1/2/a.zip', $this->client()->resolveCdnUrl('https://edge.forgecdn.net/files/1/2/a.zip'));
        $this->assertSame([
            'HEAD https://edge.forgecdn.net/files/1/2/a.zip',
            'HEAD https://mediafilez.forgecdn.net/files/1/2/a.zip',
        ], $this->sent());
        // The API key belongs to api.curseforge.com only.
        Http::assertNotSent(fn (HttpRequest $r) => $r->hasHeader('x-api-key'));
    }

    public static function badRedirects(): array
    {
        return [
            'other host' => ['https://evil.example/a.zip'],
            'http downgrade' => ['http://mediafilez.forgecdn.net/a.zip'],
            'lookalike host' => ['https://mediafilez.forgecdn.net.evil.example/a.zip'],
            'protocol-relative' => ['//evil.example/a.zip'],
            'userinfo trick' => ['https://edge.forgecdn.net@evil.example/a.zip'],
            'private address' => ['https://127.0.0.1/a.zip'],
            'relative without slash' => ['a.zip'],
        ];
    }

    #[DataProvider('badRedirects')]
    public function test_a_redirect_off_the_cdn_is_refused_and_its_target_is_never_requested(string $location): void
    {
        Http::fake([
            'https://edge.forgecdn.net/*' => Http::response('', 302, ['Location' => $location]),
            '*' => Http::response('', 200),
        ]);

        try {
            $this->client()->resolveCdnUrl('https://edge.forgecdn.net/files/1/2/a.zip');
            $this->fail('Redirect to ' . $location . ' was not refused.');
        } catch (CurseForgeException $e) {
            $this->assertStringContainsString('unexpected location', $e->getMessage());
        }
        $this->assertSame(['HEAD https://edge.forgecdn.net/files/1/2/a.zip'], $this->sent());
    }

    public function test_the_second_hop_is_checked_too(): void
    {
        Http::fake([
            'https://edge.forgecdn.net/*' => Http::response('', 302, ['Location' => 'https://mediafilez.forgecdn.net/a.zip']),
            'https://mediafilez.forgecdn.net/*' => Http::response('', 301, ['Location' => 'https://evil.example/a.zip']),
            '*' => Http::response('', 200),
        ]);

        $this->expectException(CurseForgeException::class);
        $this->expectExceptionMessage('unexpected location: https://evil.example');
        try {
            $this->client()->resolveCdnUrl('https://edge.forgecdn.net/a.zip');
        } finally {
            Http::assertSentCount(2);
        }
    }

    public function test_a_relative_redirect_stays_on_the_same_host(): void
    {
        Http::fake([
            'https://edge.forgecdn.net/files/1/2/a.zip' => Http::response('', 302, ['Location' => '/moved/a b.zip']),
            'https://edge.forgecdn.net/moved/*' => Http::response('', 200),
        ]);

        $this->assertSame('https://edge.forgecdn.net/moved/a%20b.zip', $this->client()->resolveCdnUrl('https://edge.forgecdn.net/files/1/2/a.zip'));
    }

    public function test_a_redirect_loop_ends_after_a_fixed_number_of_hops(): void
    {
        Http::fake(['https://edge.forgecdn.net/*' => Http::response('', 302, ['Location' => 'https://edge.forgecdn.net/a.zip'])]);

        try {
            $this->client()->resolveCdnUrl('https://edge.forgecdn.net/a.zip');
            $this->fail('A redirect loop was followed without end.');
        } catch (CurseForgeException $e) {
            $this->assertSame('Too many redirects from the CurseForge download server.', $e->getMessage());
        }
        Http::assertSentCount(4);
    }

    public function test_a_redirect_without_location_and_an_error_status_are_reported(): void
    {
        Http::fake(['https://edge.forgecdn.net/*' => Http::sequence()->push('', 302)->push('', 403)->push('', 405)]);

        foreach ([302, 403, 405] as $status) {
            try {
                $this->client()->resolveCdnUrl('https://edge.forgecdn.net/a.zip');
                $this->fail("HTTP $status was accepted.");
            } catch (CurseForgeException $e) {
                $this->assertSame("The CurseForge download server returned HTTP $status for this file.", $e->getMessage());
            }
        }
    }

    public function test_an_unreachable_cdn_is_reported(): void
    {
        Http::fake(['https://edge.forgecdn.net/*' => fn () => throw new ConnectionException('timed out')]);

        $this->expectException(CurseForgeException::class);
        $this->expectExceptionMessage('Could not reach the CurseForge download server.');
        $this->client()->resolveCdnUrl('https://edge.forgecdn.net/a.zip');
    }

    // ---- through the controller -------------------------------------------------------------------------------

    public static function badDownloadUrls(): array
    {
        return [
            'other host' => ['https://evil.example/files/ServerPack-1.0.zip'],
            'http' => ['http://edge.forgecdn.net/files/ServerPack-1.0.zip'],
            'lookalike' => ['https://edge.forgecdn.net.evil.example/ServerPack-1.0.zip'],
            'userinfo trick' => ['https://edge.forgecdn.net@evil.example/ServerPack-1.0.zip'],
            'node-internal address' => ['https://169.254.169.254/latest/meta-data'],
        ];
    }

    #[DataProvider('badDownloadUrls')]
    public function test_install_never_hands_an_off_cdn_download_url_to_the_node(string $downloadUrl): void
    {
        $this->fakeInstallable([], ['downloadUrl' => $downloadUrl], ['*evil.example*' => Http::response('', 200)]);
        $installer = new RecordingInstaller();

        $response = $this->controller($installer)->install($this->request(['mod_id' => 1001, 'server_pack_file_id' => 2002]), new Server());

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('unexpected location', $this->body($response)['error']);
        $this->assertSame([], $installer->calls);
        // Only the two API calls; the bad URL itself was never requested.
        $this->assertSame(['GET ' . self::API . '/v1/mods/1001', 'GET ' . self::API . '/v1/mods/1001/files/2002'], $this->sent());
    }

    public function test_install_hands_the_node_the_url_after_redirects(): void
    {
        $this->fakeInstallable([], [], [
            'https://edge.forgecdn.net/*' => Http::response('', 302, ['Location' => 'https://mediafilez.forgecdn.net/files/2002/100/ServerPack-1.0.zip']),
        ]);
        $installer = new RecordingInstaller();

        $response = $this->controller($installer)->install($this->request(['mod_id' => 1001, 'server_pack_file_id' => 2002]), new Server());

        $this->assertSame(202, $response->getStatusCode());
        $this->assertSame('https://mediafilez.forgecdn.net/files/2002/100/ServerPack-1.0.zip', $installer->calls[0][1]);
    }

    // ---- path encoding ----------------------------------------------------------------------------------------

    public static function encodings(): array
    {
        $base = 'https://edge.forgecdn.net/files/1/2/';

        return [
            'plain' => [$base . 'a.zip', $base . 'a.zip'],
            'space' => [$base . 'Server Pack 1.zip', $base . 'Server%20Pack%201.zip'],
            'already encoded' => [$base . 'Server%20Pack%201.zip', $base . 'Server%20Pack%201.zip'],
            'hash' => [$base . 'Pack #2.zip', $base . 'Pack%20%232.zip'],
            'question mark' => [$base . 'Pack?.zip', $base . 'Pack%3F.zip'],
            'plus and brackets' => [$base . 'Pack+[v1](a).zip', $base . 'Pack%2B%5Bv1%5D%28a%29.zip'],
            'non-ascii' => [$base . 'Pâck.zip', $base . 'P%C3%A2ck.zip'],
            'no path' => ['https://edge.forgecdn.net', 'https://edge.forgecdn.net'],
            'not a url' => ['Server Pack.zip', 'Server Pack.zip'],
        ];
    }

    #[DataProvider('encodings')]
    public function test_the_path_of_a_download_url_is_percent_encoded(string $url, string $expected): void
    {
        $this->assertSame($expected, CurseForgeClient::encodeDownloadUrl($url));
        // Encoding twice changes nothing.
        $this->assertSame($expected, CurseForgeClient::encodeDownloadUrl($expected));
    }

    public function test_install_sends_the_node_a_fully_encoded_url_for_an_awkward_file_name(): void
    {
        $this->fakeInstallable([], [
            'fileName' => 'Pack #2 [v1]+server?.zip',
            'downloadUrl' => 'https://edge.forgecdn.net/files/2002/100/Pack #2 [v1]+server?.zip',
        ]);
        $installer = new RecordingInstaller();

        $response = $this->controller($installer)->install($this->request(['mod_id' => 1001, 'server_pack_file_id' => 2002]), new Server());

        $this->assertSame(202, $response->getStatusCode());
        $this->assertSame([[
            '00000000-0000-0000-0000-000000000001',
            'https://edge.forgecdn.net/files/2002/100/Pack%20%232%20%5Bv1%5D%2Bserver%3F.zip',
            'Pack #2 [v1]+server?.zip',
        ]], $installer->calls);
    }
}
