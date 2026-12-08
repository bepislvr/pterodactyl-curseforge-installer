<?php

namespace Pterodactyl\BlueprintFramework\Extensions\modpackinstaller;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Reads the file list of a zip archive on the CurseForge CDN without downloading it: one HTTP Range request for the
 * end of the file (where the zip format keeps its directory) and, for large directories, one more for the directory
 * itself. Used before a server is created, so that a pack in CurseForge's client (manifest) format is refused before
 * anything exists on the panel.
 *
 * Only URLs that pass CurseForgeClient::isAllowedDownloadUrl() are requested; redirects are not followed. The bytes and
 * the names stay in this PHP process's memory and are never stored (API terms 3.1). The API key is never sent here.
 */
class ZipListing
{
    /** End of central directory record (22 bytes) plus the longest possible archive comment. */
    public const TAIL_BYTES = 22 + 65535;

    /** A larger central directory is not read (about 40,000 entries; real server packs have a few thousand). */
    public const MAX_DIRECTORY_BYTES = 4 * 1024 * 1024;

    /** More entries than this are not listed (each needs at least 46 bytes of directory). */
    public const MAX_ENTRIES = 100000;

    /**
     * Every entry name in the archive (folders end in "/").
     *
     * @return list<string>
     *
     * @throws InstallException with a message free of CurseForge data
     */
    public function names(string $url): array
    {
        if (!CurseForgeClient::isAllowedDownloadUrl($url)) {
            throw new InstallException('The pack\'s download location is not on CurseForge\'s servers, so its contents were not checked.');
        }

        [$tail, $total] = $this->fetch($url, 'bytes=-' . self::TAIL_BYTES);
        $tailStart = $total - strlen($tail);

        // The end record is the last one whose comment length reaches exactly to the end of the file; an earlier
        // match could be the same 4 bytes inside the archive comment.
        $eocd = false;
        for ($at = strrpos($tail, "PK\x05\x06"); $at !== false; $at = $at > 0 ? strrpos(substr($tail, 0, $at), "PK\x05\x06") : false) {
            if (strlen($tail) - $at >= 22 && unpack('v', substr($tail, $at + 20, 2))[1] === strlen($tail) - $at - 22) {
                $eocd = $at;
                break;
            }
        }
        if ($eocd === false) {
            throw new InstallException('The server pack is not a readable zip archive.');
        }
        $rec = unpack('vdisk/vcdDisk/vdiskEntries/ventries/VcdSize/VcdOffset', substr($tail, $eocd + 4, 16));
        $entries = $rec['entries'];
        $cdSize = $rec['cdSize'];
        $cdOffset = $rec['cdOffset'];

        if ($entries === 0xFFFF || $cdSize === 0xFFFFFFFF || $cdOffset === 0xFFFFFFFF) {
            // ZIP64: the locator sits right before the end record and points to the ZIP64 end record.
            $locator = $eocd - 20;
            if ($locator < 0 || substr($tail, $locator, 4) !== "PK\x06\x07") {
                throw new InstallException('The server pack is not a readable zip archive.');
            }
            $z64Offset = self::uint64(substr($tail, $locator + 8, 8));
            $z64 = $z64Offset >= $tailStart
                ? substr($tail, $z64Offset - $tailStart, 56)
                : $this->fetch($url, sprintf('bytes=%d-%d', $z64Offset, $z64Offset + 55))[0];
            if (strlen($z64) < 56 || substr($z64, 0, 4) !== "PK\x06\x06") {
                throw new InstallException('The server pack is not a readable zip archive.');
            }
            $entries = self::uint64(substr($z64, 32, 8));
            $cdSize = self::uint64(substr($z64, 40, 8));
            $cdOffset = self::uint64(substr($z64, 48, 8));
        }

        if ($entries > self::MAX_ENTRIES || $cdSize > self::MAX_DIRECTORY_BYTES || $cdOffset + $cdSize > $total) {
            throw new InstallException('The server pack\'s file list is too large to check.');
        }

        $directory = $cdOffset >= $tailStart
            ? substr($tail, $cdOffset - $tailStart, $cdSize)
            : $this->fetch($url, sprintf('bytes=%d-%d', $cdOffset, $cdOffset + $cdSize - 1))[0];

        return self::parseDirectory($directory, $entries);
    }

    /**
     * What a pack looks like from its root: CurseForge's client (manifest) format is a root manifest.json without any
     * start script (.sh, .bat or .cmd) in the root.
     *
     * @param list<string> $names
     *
     * @return array{manifestFormat:bool,rootStartScripts:int}
     */
    public static function classify(array $names): array
    {
        $manifest = false;
        $scripts = 0;
        foreach ($names as $name) {
            $name = ltrim(str_replace('\\', '/', $name), '/');
            if ($name === '' || str_contains($name, '/')) {
                continue; // in a folder, or a folder itself
            }
            $lower = strtolower($name);
            $manifest = $manifest || $lower === 'manifest.json';
            if (in_array(pathinfo($lower, PATHINFO_EXTENSION), WingsPackInstaller::START_SCRIPT_EXTENSIONS, true)) {
                $scripts++;
            }
        }

        return ['manifestFormat' => $manifest && $scripts === 0, 'rootStartScripts' => $scripts];
    }

    /** @return list<string> */
    private static function parseDirectory(string $bytes, int $expected): array
    {
        $names = [];
        $pos = 0;
        $len = strlen($bytes);
        while ($pos + 46 <= $len && count($names) < $expected) {
            if (substr($bytes, $pos, 4) !== "PK\x01\x02") {
                throw new InstallException('The server pack is not a readable zip archive.');
            }
            $h = unpack('vnameLen/vextraLen/vcommentLen', substr($bytes, $pos + 28, 6));
            $names[] = substr($bytes, $pos + 46, $h['nameLen']);
            $pos += 46 + $h['nameLen'] + $h['extraLen'] + $h['commentLen'];
        }
        if (count($names) !== $expected) {
            throw new InstallException('The server pack is not a readable zip archive.');
        }

        return $names;
    }

    private static function uint64(string $bytes): int
    {
        $p = unpack('Vlow/Vhigh', $bytes);

        return $p['low'] + $p['high'] * 4294967296;
    }

    /**
     * One Range request. The CDN must answer 206 with a Content-Range; a server that ignores Range (200) would send
     * the whole archive, so the answer is not read then.
     *
     * @return array{0:string,1:int} the bytes and the archive's total size
     */
    private function fetch(string $url, string $range): array
    {
        try {
            $res = Http::withoutRedirecting()->timeout(20)->withHeaders(['Range' => $range])
                ->withOptions(['stream' => true])->get($url);
        } catch (ConnectionException $e) {
            throw new InstallException('Could not reach the CurseForge download server to check the pack. Please try again.');
        }
        $contentRange = (string) $res->header('Content-Range');
        if ($res->status() !== 206 || !preg_match('#^bytes (\d+)-(\d+)/(\d+)$#', trim($contentRange), $m)) {
            throw new InstallException(sprintf(
                'The CurseForge download server did not allow checking the pack\'s contents (HTTP %d), so it cannot be ' .
                'checked before creating the server. Nothing was created.',
                $res->status()
            ));
        }
        $want = (int) $m[2] - (int) $m[1] + 1;
        $body = $res->toPsrResponse()->getBody();
        $bytes = '';
        while (strlen($bytes) < $want && !$body->eof()) {
            $bytes .= $body->read(min(65536, $want - strlen($bytes)));
        }
        $body->close();
        if (strlen($bytes) !== $want) {
            throw new InstallException('The CurseForge download server sent an incomplete answer. Please try again.');
        }

        return [$bytes, (int) $m[3]];
    }
}
