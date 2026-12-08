<?php

namespace ModpackInstaller\Tests;

use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\InstallException;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\ZipListing;

/**
 * Reading a server pack's file list from the CDN with Range requests, on real zip archives built here. The CDN is
 * faked: it answers 206 with the requested bytes, like mediafilez.forgecdn.net is expected to (to be confirmed live).
 */
class ZipListingTest extends TestCase
{
    private const URL = 'https://mediafilez.forgecdn.net/files/1/2/pack.zip';

    private array $ranges = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    /** @param array<string,string> $files name => content */
    private static function zip(array $files, string $comment = ''): string
    {
        $path = tempnam(sys_get_temp_dir(), 'mpi-zip');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            str_ends_with($name, '/') ? $zip->addEmptyDir(rtrim($name, '/')) : $zip->addFromString($name, $content);
        }
        if ($comment !== '') {
            $zip->setArchiveComment($comment);
        }
        $zip->close();
        $bytes = file_get_contents($path);
        unlink($path);

        return $bytes;
    }

    /** A CDN that serves $bytes with Range support (suffix and closed ranges). */
    private string $bytes = '';
    private int $status = 206;
    private bool $faked = false;

    private function serve(string $bytes, int $status = 206): void
    {
        [$this->bytes, $this->status] = [$bytes, $status];
        if ($this->faked) {
            return;
        }
        $this->faked = true;
        Http::fake(function (HttpRequest $request) {
            [$bytes, $status] = [$this->bytes, $this->status];
            $range = $request->header('Range')[0] ?? '';
            $this->ranges[] = $range;
            $total = strlen($bytes);
            if ($status !== 206) {
                return Http::response($bytes, $status);
            }
            if (preg_match('/^bytes=-(\d+)$/', $range, $m)) {
                $start = max(0, $total - (int) $m[1]);
                $end = $total - 1;
            } elseif (preg_match('/^bytes=(\d+)-(\d+)$/', $range, $m)) {
                [$start, $end] = [(int) $m[1], min((int) $m[2], $total - 1)];
            } else {
                return Http::response('bad range', 416);
            }

            return Http::response(substr($bytes, $start, $end - $start + 1), 206, ['Content-Range' => "bytes $start-$end/$total"]);
        });
    }

    public function test_a_small_archive_is_read_with_one_request(): void
    {
        $this->serve(self::zip(['startserver.sh' => '#!/bin/sh', 'README.md' => 'x', 'config/' => '', 'config/a.toml' => 'a=1']));
        $names = (new ZipListing())->names(self::URL);

        $this->assertEqualsCanonicalizing(['startserver.sh', 'README.md', 'config/', 'config/a.toml'], $names);
        $this->assertSame(['bytes=-' . ZipListing::TAIL_BYTES], $this->ranges);
    }

    public function test_a_large_archive_reads_the_directory_with_a_second_request(): void
    {
        // Incompressible content larger than the tail, so the directory starts before the first answer.
        $files = ['manifest.json' => '{}', 'modlist.html' => '<ul></ul>'];
        for ($i = 0; $i < 40; $i++) {
            $files["overrides/mods/mod-$i.jar"] = random_bytes(4096);
        }
        $this->serve(self::zip($files));

        $names = (new ZipListing())->names(self::URL);
        $this->assertCount(42, $names);
        $this->assertTrue(ZipListing::classify($names)['manifestFormat']);
        $this->assertCount(1, $this->ranges, 'Directory inside the tail: one request.');

        $this->ranges = [];
        for ($i = 0; $i < 2000; $i++) {
            $files["overrides/config/some/long/path/name/file-$i.toml"] = random_bytes(64);
        }
        $this->serve(self::zip($files));
        $names = (new ZipListing())->names(self::URL);
        $this->assertCount(2042, $names);
        $this->assertCount(2, $this->ranges);
        $this->assertMatchesRegularExpression('/^bytes=\d+-\d+$/', $this->ranges[1]);
    }

    public function test_an_archive_comment_does_not_hide_the_end_record(): void
    {
        $this->serve(self::zip(['run.sh' => 'x'], str_repeat('C', 60000)));
        $this->assertSame(['run.sh'], (new ZipListing())->names(self::URL));
    }

    public function test_a_cdn_without_range_support_is_refused_without_reading_the_body(): void
    {
        $this->serve(self::zip(['run.sh' => 'x']), 200);
        try {
            (new ZipListing())->names(self::URL);
            $this->fail('expected a refusal');
        } catch (InstallException $e) {
            $this->assertStringContainsString('did not allow checking the pack\'s contents (HTTP 200)', $e->getMessage());
        }
    }

    public function test_a_200_answer_is_refused_even_with_a_content_range(): void
    {
        $zip = self::zip(['run.sh' => 'x']);
        $total = strlen($zip);
        Http::fake(['*' => Http::response($zip, 200, ['Content-Range' => 'bytes 0-' . ($total - 1) . '/' . $total])]);
        $this->expectExceptionMessage('(HTTP 200)');
        (new ZipListing())->names(self::URL);
    }

    public function test_not_a_zip_is_refused(): void
    {
        $this->serve(str_repeat('not a zip ', 100));
        $this->expectExceptionMessage('The server pack is not a readable zip archive.');
        (new ZipListing())->names(self::URL);
    }

    public function test_a_truncated_directory_is_refused(): void
    {
        $zip = self::zip(['a.sh' => 'x', 'b.txt' => 'y']);
        // Claim one more entry than the directory holds.
        $eocd = strrpos($zip, "PK\x05\x06");
        $zip = substr_replace($zip, pack('v', 3) . pack('v', 3), $eocd + 8, 4);
        $this->serve($zip);
        $this->expectExceptionMessage('The server pack is not a readable zip archive.');
        (new ZipListing())->names(self::URL);
    }

    public function test_only_curseforge_cdn_urls_are_requested(): void
    {
        foreach (['http://mediafilez.forgecdn.net/a.zip', 'https://forgecdn.net.evil.com/a.zip', 'https://example.com/a.zip'] as $url) {
            try {
                (new ZipListing())->names($url);
                $this->fail("$url was not refused");
            } catch (InstallException $e) {
                $this->assertStringContainsString('not on CurseForge\'s servers', $e->getMessage());
            }
        }
        $this->assertSame([], Http::recorded()->all());
    }

    public function test_no_api_key_and_no_redirect_following(): void
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => 'https://evil.example/x.zip'])]);
        try {
            (new ZipListing())->names(self::URL);
            $this->fail('expected a refusal');
        } catch (InstallException $e) {
            $this->assertStringContainsString('HTTP 302', $e->getMessage());
        }
        $this->assertCount(1, Http::recorded());
        $this->assertFalse(Http::recorded()[0][0]->hasHeader('x-api-key'));
    }
}
