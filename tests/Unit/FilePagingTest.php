<?php

namespace ModpackInstaller\Tests;

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\CurseForgeClient;
use Pterodactyl\Models\Server;

/**
 * A lookup reads a project's file list in pages of 50, with a fixed cap on the number of requests, only as part
 * of a lookup the user asked for, and without retrying anything.
 */
class FilePagingTest extends ControllerTestCase
{
    /**
     * Fake a project with $total files, of which the IDs in $withServerPack have a server pack.
     * $pagination false leaves the pagination block out of the responses.
     */
    private function fakeFileList(int $total, array $withServerPack, bool $pagination = true, array $extra = []): void
    {
        Http::fake($extra + [
            self::API . '/v1/mods/1001/files*' => function (HttpRequest $request) use ($total, $withServerPack, $pagination) {
                $index = (int) ($request->data()['index'] ?? 0);
                $size = (int) ($request->data()['pageSize'] ?? 50);
                $files = [];
                for ($id = $index + 1; $id <= min($total, $index + $size); $id++) {
                    $files[] = self::listedFile($id, ['serverPackFileId' => in_array($id, $withServerPack, true) ? $id + 100000 : null]);
                }
                $body = ['data' => $files];
                if ($pagination) {
                    $body['pagination'] = ['index' => $index, 'pageSize' => $size, 'resultCount' => count($files), 'totalCount' => $total];
                }

                return Http::response($body);
            },
            self::API . '/v1/mods/1001' => Http::response(['data' => self::mod()]),
        ]);
    }

    private function fileListRequests(): array
    {
        return array_values(array_filter($this->sent(), fn (string $r) => str_contains($r, '/files')));
    }

    public function test_the_limits_are_fixed(): void
    {
        $this->assertSame(50, CurseForgeClient::FILE_PAGE_SIZE);
        $this->assertSame(5, CurseForgeClient::MAX_FILE_PAGES);
    }

    public function test_a_short_list_takes_one_request(): void
    {
        $this->fakeFileList(12, [3, 7]);

        $body = $this->body($this->controller()->resolve($this->request(['query' => '1001']), new Server()));

        $this->assertCount(2, $body['versions']);
        $this->assertFalse($body['filesTruncated']);
        $this->assertSame(12, $body['filesChecked']);
        $this->assertSame(['GET ' . self::API . '/v1/mods/1001/files?index=0&pageSize=50'], $this->fileListRequests());
    }

    public function test_a_list_of_exactly_one_page_takes_one_request(): void
    {
        $this->fakeFileList(50, [50]);

        $body = $this->body($this->controller()->resolve($this->request(['query' => '1001']), new Server()));

        $this->assertCount(1, $body['versions']);
        $this->assertFalse($body['filesTruncated']);
        $this->assertCount(1, $this->fileListRequests());
    }

    public function test_a_server_pack_beyond_the_first_50_files_is_found(): void
    {
        $this->fakeFileList(120, [110]);

        $body = $this->body($this->controller()->resolve($this->request(['query' => '1001']), new Server()));

        $this->assertSame([110], array_column($body['versions'], 'fileId'));
        $this->assertFalse($body['filesTruncated']);
        $this->assertSame(120, $body['filesChecked']);
        $this->assertSame([
            'GET ' . self::API . '/v1/mods/1001/files?index=0&pageSize=50',
            'GET ' . self::API . '/v1/mods/1001/files?index=50&pageSize=50',
            'GET ' . self::API . '/v1/mods/1001/files?index=100&pageSize=50',
        ], $this->fileListRequests());
    }

    public function test_the_number_of_requests_is_capped_and_the_result_says_so(): void
    {
        $this->fakeFileList(400, [10, 240, 260]);

        $body = $this->body($this->controller()->resolve($this->request(['query' => '1001']), new Server()));

        // Files 10 and 240 are within the first 250; file 260 is beyond the cap and is not seen.
        $this->assertEqualsCanonicalizing([10, 240], array_column($body['versions'], 'fileId'));
        $this->assertTrue($body['filesTruncated']);
        $this->assertSame(250, $body['filesChecked']);
        $this->assertCount(5, $this->fileListRequests());
        Http::assertSentCount(6);
    }

    public function test_a_list_that_ends_exactly_at_the_cap_is_not_reported_as_cut_short(): void
    {
        $this->fakeFileList(250, [250]);

        $body = $this->body($this->controller()->resolve($this->request(['query' => '1001']), new Server()));

        $this->assertFalse($body['filesTruncated']);
        $this->assertCount(5, $this->fileListRequests());
    }

    public function test_no_server_pack_within_the_cap_gives_a_message_that_says_the_list_was_cut_short(): void
    {
        $this->fakeFileList(400, [300]);

        $response = $this->controller()->resolve($this->request(['query' => '1001']), new Server());

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('No server pack was found in the first 250 files', $this->body($response)['error']);
        $this->assertCount(5, $this->fileListRequests());
    }

    public function test_no_server_pack_in_a_complete_list_gives_the_plain_message(): void
    {
        $this->fakeFileList(60, []);

        $response = $this->controller()->resolve($this->request(['query' => '1001']), new Server());

        $this->assertSame('This modpack has no server pack. Only packs with an official server pack are supported.', $this->body($response)['error']);
        $this->assertCount(2, $this->fileListRequests());
    }

    public function test_without_pagination_info_reading_stops_at_a_short_page_and_still_at_the_cap(): void
    {
        $this->fakeFileList(70, [60], false);
        $body = $this->body($this->controller()->resolve($this->request(['query' => '1001']), new Server()));
        $this->assertSame([60], array_column($body['versions'], 'fileId'));
        $this->assertCount(2, $this->fileListRequests());

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        $this->fakeFileList(1000, [1], false);
        $body = $this->body($this->controller()->resolve($this->request(['query' => '1001']), new Server()));
        $this->assertTrue($body['filesTruncated']);
        $this->assertCount(5, $this->fileListRequests());
    }

    public function test_a_rate_limit_on_a_later_page_ends_the_lookup_and_nothing_is_retried(): void
    {
        $calls = 0;
        Http::fake([
            self::API . '/v1/mods/1001/files*' => function () use (&$calls) {
                $calls++;
                if ($calls === 2) {
                    return Http::response('', 429, ['Retry-After' => '45']);
                }

                return Http::response([
                    'data' => array_map(fn ($i) => self::listedFile($i), range(1, 50)),
                    'pagination' => ['index' => 0, 'pageSize' => 50, 'resultCount' => 50, 'totalCount' => 400],
                ]);
            },
            self::API . '/v1/mods/1001' => Http::response(['data' => self::mod()]),
        ]);

        $response = $this->controller()->resolve($this->request(['query' => '1001']), new Server());

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(
            'CurseForge is limiting requests for this API key (HTTP 429). Please wait 45 seconds before trying again.',
            $this->body($response)['error']
        );
        // The project, the first page, the refused second page. No third page, no second try.
        $this->assertSame(2, $calls);
        Http::assertSentCount(3);
    }

    public function test_an_error_on_a_later_page_ends_the_lookup(): void
    {
        Http::fake([
            self::API . '/v1/mods/1001/files*' => Http::sequence()
                ->push(['data' => array_map(fn ($i) => self::listedFile($i), range(1, 50))])
                ->push('', 500),
            self::API . '/v1/mods/1001' => Http::response(['data' => self::mod()]),
        ]);

        $response = $this->controller()->resolve($this->request(['query' => '1001']), new Server());

        $this->assertSame('Could not list files (CurseForge returned 500).', $this->body($response)['error']);
        Http::assertSentCount(3);
    }

    public function test_a_file_listed_on_two_pages_appears_once_and_results_are_newest_first(): void
    {
        Http::fake([
            self::API . '/v1/mods/1001/files*' => Http::sequence()
                ->push(['data' => array_map(fn ($i) => self::listedFile($i), range(1, 50))])
                ->push(['data' => [self::listedFile(50), self::listedFile(51)]]),
            self::API . '/v1/mods/1001' => Http::response(['data' => self::mod()]),
        ]);

        $body = $this->body($this->controller()->resolve($this->request(['query' => '1001']), new Server()));

        $ids = array_column($body['versions'], 'fileId');
        $this->assertCount(51, $ids);
        $this->assertSame(51, $ids[0]);
        $this->assertSame(1, $ids[50]);
    }

    public function test_search_and_install_never_read_the_file_list(): void
    {
        $this->fakeInstallable();

        $this->controller()->search($this->request(['query' => 'test']), new Server());
        $this->controller()->install($this->request(['mod_id' => 1001, 'server_pack_file_id' => 2002]), new Server());

        Http::assertNotSent(fn (HttpRequest $r) => (bool) preg_match('#/files(\?|$)#', $r->url()));
    }
}
