<?php

namespace Pterodactyl\BlueprintFramework\Extensions\modpackinstaller;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\Client\BlueprintClientLibrary as BlueprintExtensionLibrary;

/**
 * Thin wrapper around the CurseForge Core API (https://docs.curseforge.com).
 * Scope: modpacks that ship a server pack only.
 *
 * CurseForge 3rd Party API Terms, section 3.1: nothing obtained through the API may be saved or cached.
 * This class must not write API data to the cache, database, session, files or logs, and must not retry
 * requests automatically. Every call is made on an explicit user action and the result is only returned.
 */
class CurseForgeClient
{
    private const BASE_URL = 'https://api.curseforge.com';

    /**
     * The only place these IDs are defined. They are not stated in the CurseForge docs (seen in third-party
     * usage only); checkIds() verifies them against the live API when an admin saves a key.
     */
    public const GAME_ID_MINECRAFT = 432;
    public const CLASS_ID_MODPACKS = 4471;
    public const GAME_SLUG_MINECRAFT = 'minecraft';
    public const CLASS_SLUG_MODPACKS = 'modpacks';
    private const MAX_CDN_REDIRECTS = 3;

    /** Files per request when listing a project's files (the API's maximum). */
    public const FILE_PAGE_SIZE = 50;
    /**
     * Most requests one lookup may spend on a project's file list. A fixed cap: a lookup never costs more than
     * this many file-list calls, however many files the project has.
     */
    public const MAX_FILE_PAGES = 5;

    private ApiKeyStore $keys;

    public function __construct(BlueprintExtensionLibrary $blueprint)
    {
        $this->keys = new ApiKeyStore($blueprint);
    }

    private function http(?string $key = null): PendingRequest
    {
        $key ??= $this->keys->get() ?? '';
        if ($key === '') {
            throw new CurseForgeException($this->keys->status() === ApiKeyStore::UNREADABLE
                ? 'The saved CurseForge API key cannot be read (the panel\'s APP_KEY may have changed). Ask an administrator to enter it again.'
                : 'No CurseForge API key is configured. Ask an administrator to set one.');
        }

        return Http::baseUrl(self::BASE_URL)
            ->withHeaders(['x-api-key' => $key, 'Accept' => 'application/json'])
            ->timeout(20);
    }

    /** GET with uniform error handling. Throws CurseForgeException on connection problems and 401/403. */
    private function get(string $path, array $query = []): Response
    {
        try {
            $res = $this->http()->get($path, $query);
        } catch (ConnectionException $e) {
            throw new CurseForgeException('Could not reach the CurseForge API. Please try again.');
        }

        if ($res->status() === 429) {
            throw new CurseForgeException(self::rateLimitMessage($res));
        }
        if (in_array($res->status(), [401, 403], true)) {
            throw new CurseForgeException(
                'CurseForge refused the request (HTTP ' . $res->status() . '). The API key may be invalid or its access may be limited. '
                . 'Ask an administrator to check it.'
            );
        }

        return $res;
    }

    /**
     * Message for HTTP 429. Includes CurseForge's Retry-After value when it sent one. The request is never
     * retried automatically: the user decides when to try again.
     */
    public static function rateLimitMessage(Response $res): string
    {
        $msg = 'CurseForge is limiting requests for this API key (HTTP 429).';
        $retryAfter = trim((string) $res->header('Retry-After'));
        if (preg_match('/^\d{1,6}$/', $retryAfter)) {
            return $msg . ' Please wait ' . (int) $retryAfter . ' seconds before trying again.';
        }
        // The header may also be an HTTP date. Only show it if it is plain text of a sane length.
        if ($retryAfter !== '' && preg_match('/^[A-Za-z0-9 ,:+\-]{1,40}$/', $retryAfter)) {
            return $msg . ' Please try again after ' . $retryAfter . '.';
        }

        return $msg . ' Please wait a few minutes before trying again.';
    }

    /**
     * Names of a project's authors, as plain strings.
     *
     * @return array<int,string>
     */
    private static function authorNames(mixed $mod): array
    {
        $names = [];
        foreach ((is_array($mod) && is_array($mod['authors'] ?? null)) ? $mod['authors'] : [] as $author) {
            $name = is_array($author) ? self::text($author['name'] ?? '') : '';
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Link to the project's own page on curseforge.com, for credit and for manual downloads.
     * Uses the URL CurseForge returned if it is an https curseforge.com URL, otherwise builds it from the slug.
     */
    public static function projectUrl(mixed $mod): ?string
    {
        $url = is_array($mod) && is_array($mod['links'] ?? null) ? ($mod['links']['websiteUrl'] ?? null) : null;
        if (is_string($url)
            && strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https'
            && preg_match('/(^|\.)curseforge\.com$/i', (string) (parse_url($url, PHP_URL_HOST) ?: '')) === 1) {
            return $url;
        }
        $slug = is_array($mod) && is_scalar($mod['slug'] ?? null) ? (string) $mod['slug'] : '';
        if (preg_match('/^[a-z0-9][a-z0-9\-_]*$/i', $slug)) {
            return 'https://www.curseforge.com/minecraft/modpacks/' . $slug;
        }

        return null;
    }

    /**
     * Authors can switch off distribution through third-party services (the "project distribution toggle").
     * The API reports it as allowModDistribution (boolean or null). Only an explicit false means "disabled".
     */
    public static function distributionDisabled(mixed $mod): bool
    {
        return is_array($mod) && array_key_exists('allowModDistribution', $mod) && $mod['allowModDistribution'] === false;
    }

    private static function distributionDisabledException(mixed $mod): DistributionDisabledException
    {
        return new DistributionDisabledException(
            'The author of this modpack has disabled downloads through third-party tools. '
            . 'Download the server pack manually from its CurseForge page.',
            self::projectUrl($mod)
        );
    }

    /**
     * Check the hardcoded game and class IDs against CurseForge: game GAME_ID_MINECRAFT must be Minecraft and
     * CLASS_ID_MODPACKS must be a class of that game named Modpacks. Never throws; every failure (bad key,
     * network, unexpected data) is reported in the result.
     *
     * @param string|null $apiKey key to test (e.g. one just entered by an admin); null uses the stored key
     */
    public function checkIds(?string $apiKey = null): IdCheckResult
    {
        $gamePath = '/v1/games/' . self::GAME_ID_MINECRAFT;
        $game = $this->checkRequest($gamePath, [], $apiKey);
        if ($game instanceof IdCheckResult) {
            return $game;
        }
        $data = $game->json('data');
        if (!is_array($data) || !isset($data['id'])) {
            return IdCheckResult::unexpected($gamePath . ' returned no game data.');
        }
        $gameName = self::text($data['name'] ?? '');
        $gameSlug = self::text($data['slug'] ?? '');
        if ((int) $data['id'] !== self::GAME_ID_MINECRAFT
            || (strtolower($gameSlug) !== self::GAME_SLUG_MINECRAFT && strtolower($gameName) !== 'minecraft')) {
            return IdCheckResult::mismatch(sprintf(
                'Game %d is "%s" (slug "%s", id %d), not Minecraft.',
                self::GAME_ID_MINECRAFT, $gameName, $gameSlug, (int) $data['id']
            ));
        }

        $cats = $this->checkRequest('/v1/categories', ['gameId' => self::GAME_ID_MINECRAFT, 'classesOnly' => 'true'], $apiKey);
        if ($cats instanceof IdCheckResult) {
            return $cats;
        }
        $classes = $cats->json('data');
        if (!is_array($classes)) {
            return IdCheckResult::unexpected('/v1/categories returned no class list.');
        }

        $match = null;
        $modpacksElsewhere = null;
        foreach ($classes as $c) {
            if (!is_array($c) || !isset($c['id'])) {
                continue;
            }
            if ((int) $c['id'] === self::CLASS_ID_MODPACKS) {
                $match = $c;
            } elseif (strtolower(self::text($c['slug'] ?? '')) === self::CLASS_SLUG_MODPACKS) {
                $modpacksElsewhere = $c;
            }
        }
        $elsewhere = $modpacksElsewhere === null ? ''
            : sprintf(' A class "%s" exists with id %d.', self::text($modpacksElsewhere['name'] ?? ''), (int) $modpacksElsewhere['id']);

        if ($match === null) {
            $msg = sprintf('Class %d is not among the %d classes CurseForge lists for game %d.',
                self::CLASS_ID_MODPACKS, count($classes), self::GAME_ID_MINECRAFT);

            return IdCheckResult::mismatch($msg . $elsewhere);
        }

        $className = self::text($match['name'] ?? '');
        $classSlug = self::text($match['slug'] ?? '');
        $problems = [];
        if (strtolower($classSlug) !== self::CLASS_SLUG_MODPACKS && strtolower($className) !== 'modpacks') {
            $problems[] = sprintf('is named "%s" (slug "%s"), expected "Modpacks"', $className, $classSlug);
        }
        if (array_key_exists('isClass', $match) && $match['isClass'] !== true) {
            $problems[] = 'is not marked as a class (isClass is false)';
        }
        if (isset($match['gameId']) && (int) $match['gameId'] !== self::GAME_ID_MINECRAFT) {
            $problems[] = sprintf('belongs to game %d', (int) $match['gameId']);
        }
        if ($problems !== []) {
            $msg = sprintf('Class %d %s.', self::CLASS_ID_MODPACKS, implode(', ', $problems));

            return IdCheckResult::mismatch($msg . $elsewhere);
        }

        return IdCheckResult::ok(sprintf(
            'Game %d is %s and class %d is %s.', self::GAME_ID_MINECRAFT, $gameName, self::CLASS_ID_MODPACKS, $className
        ));
    }

    /** A field from a CurseForge response as a short string, whatever type it arrived as. */
    private static function text(mixed $value, int $max = 100): string
    {
        return is_scalar($value) && !is_bool($value) ? mb_substr((string) $value, 0, $max) : '';
    }

    /** One request for checkIds(): the response if it is a 200, otherwise the failure as a result. */
    private function checkRequest(string $path, array $query, ?string $apiKey): Response|IdCheckResult
    {
        try {
            // Short timeouts: this runs while the admin's save request waits.
            $res = $this->http($apiKey)->timeout(10)->connectTimeout(5)->get($path, $query);
        } catch (CurseForgeException $e) {
            return IdCheckResult::failed(IdCheckResult::NO_KEY, $e->getMessage());
        } catch (ConnectionException $e) {
            return IdCheckResult::failed(IdCheckResult::UNREACHABLE, 'Could not reach the CurseForge API to check the IDs.');
        }

        if (in_array($res->status(), [401, 403], true)) {
            return IdCheckResult::failed(IdCheckResult::AUTH, sprintf(
                'CurseForge rejected the API key (HTTP %d on %s). The key was saved, but searches and installs will fail until it is fixed.',
                $res->status(), $path
            ));
        }
        if ($res->status() === 429) {
            return IdCheckResult::failed(IdCheckResult::HTTP_ERROR, self::rateLimitMessage($res));
        }
        if (!$res->ok()) {
            return IdCheckResult::failed(IdCheckResult::HTTP_ERROR, sprintf('CurseForge returned HTTP %d for %s.', $res->status(), $path));
        }

        return $res;
    }

    /**
     * Search Minecraft modpacks, most popular first.
     *
     * `hasServerPack` is true when any of the pack's latestFiles (a short list CurseForge returns with the
     * search hit, not the full file history) carries a serverPackFileId. False means "none seen", not "none exist".
     *
     * @return array{results:array<int,array<string,mixed>>,index:int,pageSize:int,totalCount:int,hasMore:bool}
     */
    public function searchModpacks(string $filter, int $index, int $pageSize): array
    {
        $query = [
            'gameId' => self::GAME_ID_MINECRAFT,
            'classId' => self::CLASS_ID_MODPACKS,
            'sortField' => 2, // Popularity
            'sortOrder' => 'desc',
            'index' => $index,
            'pageSize' => $pageSize,
        ];
        $filter = trim($filter);
        if ($filter !== '') {
            $query['searchFilter'] = $filter;
        }

        $res = $this->get('/v1/mods/search', $query);
        if (!$res->ok()) {
            throw new CurseForgeException('Search failed (CurseForge returned ' . $res->status() . ').');
        }

        $hits = $res->json('data');
        if (!is_array($hits)) {
            throw new CurseForgeException('CurseForge returned unexpected data for this search.');
        }

        $results = [];
        foreach ($hits as $mod) {
            // A hit without an ID or a name cannot be shown or looked up: leave it out.
            $id = is_array($mod) ? self::positiveInt($mod['id'] ?? null) : null;
            $name = is_array($mod) ? self::text($mod['name'] ?? '', 200) : '';
            if ($id === null || $name === '') {
                continue;
            }
            $thumb = is_array($mod['logo'] ?? null) ? ($mod['logo']['thumbnailUrl'] ?? null) : null;
            $hasServerPack = false;
            foreach (is_array($mod['latestFiles'] ?? null) ? $mod['latestFiles'] : [] as $file) {
                if (is_array($file) && self::positiveInt($file['serverPackFileId'] ?? null) !== null) {
                    $hasServerPack = true;
                    break;
                }
            }
            $results[] = [
                'id' => $id,
                'name' => $name,
                'slug' => self::text($mod['slug'] ?? '', 200),
                'summary' => self::text($mod['summary'] ?? '', 1000),
                // The browser loads this image directly, so only CurseForge's own hosts are passed on.
                'thumbnailUrl' => is_string($thumb) && self::isAllowedDownloadUrl($thumb) ? $thumb : null,
                'downloadCount' => max(0, (int) (is_numeric($mod['downloadCount'] ?? null) ? $mod['downloadCount'] : 0)),
                'hasServerPack' => $hasServerPack,
                'authors' => self::authorNames($mod),
                'projectUrl' => self::projectUrl($mod),
                'distributionDisabled' => self::distributionDisabled($mod),
            ];
        }

        $page = $res->json('pagination');
        $total = is_array($page) && is_numeric($page['totalCount'] ?? null) ? (int) $page['totalCount'] : count($hits);

        return [
            'results' => $results,
            'index' => $index,
            'pageSize' => $pageSize,
            'totalCount' => $total,
            // CurseForge caps index + pageSize at 10,000. Counted on what CurseForge sent, not on what was kept.
            'hasMore' => $index + count($hits) < $total && $index + 2 * $pageSize <= 10000,
        ];
    }

    /**
     * Accepts a numeric project ID, a CurseForge modpack URL, or a bare slug.
     *
     * Refuses (DistributionDisabledException) when the author has disabled third-party distribution.
     *
     * @return array{id:int,name:string,slug:string,authors:array<int,string>,projectUrl:?string}
     */
    public function resolveModpack(string $reference): array
    {
        $reference = trim($reference);

        if (preg_match('/^\d+$/', $reference)) {
            $res = $this->get('/v1/mods/' . $reference);
            if (!$res->ok()) {
                throw new CurseForgeException('Modpack not found (CurseForge returned ' . $res->status() . ').');
            }
            $mod = $res->json('data');
        } else {
            $slug = $reference;
            if (preg_match('#curseforge\.com/minecraft/modpacks/([a-z0-9\-_]+)#i', $reference, $m)) {
                $slug = $m[1];
            }
            $res = $this->get('/v1/mods/search', [
                'gameId' => self::GAME_ID_MINECRAFT,
                'classId' => self::CLASS_ID_MODPACKS,
                'slug' => strtolower($slug),
            ]);
            $hits = $res->ok() ? $res->json('data') : null;
            if (!is_array($hits) || $hits === []) {
                throw new CurseForgeException(
                    'No modpack found for "' . $reference . '". It may not exist, or its author may not allow third-party tools.'
                );
            }
            $mod = reset($hits);
        }

        $mod = self::requireModpack($mod);
        if (self::distributionDisabled($mod)) {
            throw self::distributionDisabledException($mod);
        }

        return [
            'id' => (int) $mod['id'],
            'name' => self::text($mod['name'], 200),
            'slug' => self::text($mod['slug'] ?? '', 200),
            'authors' => self::authorNames($mod),
            'projectUrl' => self::projectUrl($mod),
        ];
    }

    /**
     * Files of a modpack that have a server pack attached, newest first.
     *
     * The file list is read in pages of FILE_PAGE_SIZE, and at most MAX_FILE_PAGES requests are made. This only
     * runs as part of a lookup the user asked for. A rate limit (429) on any page ends the lookup with the usual
     * message; nothing is retried. `truncated` is true when the cap was reached before the end of the list.
     *
     * @return array{versions:array<int,array{fileId:int,serverPackFileId:int,displayName:string,gameVersions:array<int,string>,date:string}>,truncated:bool,filesChecked:int}
     */
    public function serverPackFiles(int $modId): array
    {
        $out = [];
        $checked = 0;
        $truncated = false;

        for ($page = 0; $page < self::MAX_FILE_PAGES; $page++) {
            $index = $page * self::FILE_PAGE_SIZE;
            $res = $this->get("/v1/mods/{$modId}/files", ['index' => $index, 'pageSize' => self::FILE_PAGE_SIZE]);
            if (!$res->ok()) {
                throw new CurseForgeException('Could not list files (CurseForge returned ' . $res->status() . ').');
            }
            $files = $res->json('data');
            if (!is_array($files)) {
                throw new CurseForgeException('CurseForge returned unexpected data for this modpack\'s file list.');
            }

            foreach ($files as $file) {
                $fileId = is_array($file) ? self::positiveInt($file['id'] ?? null) : null;
                $serverPackFileId = is_array($file) ? self::positiveInt($file['serverPackFileId'] ?? null) : null;
                if ($fileId === null || $serverPackFileId === null || ($file['isAvailable'] ?? true) === false) {
                    continue;
                }
                $name = self::text($file['displayName'] ?? '', 200);
                if ($name === '') {
                    $name = self::text($file['fileName'] ?? '', 200) ?: 'File ' . $fileId;
                }
                // Keyed by file ID: a file that shows up on two pages (the list moved between requests) counts once.
                $out[$fileId] = [
                    'fileId' => $fileId,
                    'serverPackFileId' => $serverPackFileId,
                    'displayName' => $name,
                    'gameVersions' => array_values(array_filter(
                        is_array($file['gameVersions'] ?? null) ? $file['gameVersions'] : [],
                        'is_string'
                    )),
                    'date' => is_string($file['fileDate'] ?? null) ? $file['fileDate'] : '',
                ];
            }
            $checked += count($files);

            $pagination = $res->json('pagination');
            $total = is_array($pagination) && is_numeric($pagination['totalCount'] ?? null) ? (int) $pagination['totalCount'] : null;
            // The end of the list: a short page, or everything CurseForge says exists has been read.
            // Without pagination info a full page may or may not be the last one, so reading goes on.
            $more = count($files) >= self::FILE_PAGE_SIZE && ($total === null || $index + count($files) < $total);
            if (!$more) {
                break;
            }
            if ($page === self::MAX_FILE_PAGES - 1) {
                $truncated = true;
            }
        }

        $out = array_values($out);
        usort($out, fn ($a, $b) => strcmp($b['date'], $a['date']));

        return ['versions' => $out, 'truncated' => $truncated, 'filesChecked' => $checked];
    }

    /**
     * Download info for a server pack file.
     *
     * The IDs come from the browser, so everything is checked again here, in memory, against what CurseForge
     * returns: the project must be a Minecraft modpack, the file must belong to that project and must be a
     * server pack. The author's distribution setting is checked as well: an explicit allowModDistribution=false
     * is refused before the file is even looked up. If CurseForge then withholds the file's downloadUrl, that is
     * treated as the author's refusal too. No other way of obtaining the file is tried.
     *
     * fileLength is the size CurseForge lists for the file (null if it lists none). When the CDN also reports a
     * size and the two differ, the file is refused before anything is downloaded.
     *
     * @return array{url:string,fileName:string,fileLength:?int}
     */
    public function serverPackDownload(int $modId, int $serverPackFileId): array
    {
        $modRes = $this->get("/v1/mods/{$modId}");
        if (!$modRes->ok()) {
            throw new CurseForgeException('Modpack not found (CurseForge returned ' . $modRes->status() . ').');
        }
        $mod = self::requireModpack($modRes->json('data'));
        if ((int) $mod['id'] !== $modId) {
            throw new CurseForgeException('CurseForge returned unexpected data for this project.');
        }
        if (self::distributionDisabled($mod)) {
            throw self::distributionDisabledException($mod);
        }

        $res = $this->get("/v1/mods/{$modId}/files/{$serverPackFileId}");
        if (!$res->ok()) {
            throw new CurseForgeException('Server pack file not found (CurseForge returned ' . $res->status() . ').');
        }
        $file = $res->json('data');
        if (!is_array($file) || self::positiveInt($file['id'] ?? null) !== $serverPackFileId) {
            throw new CurseForgeException('CurseForge returned unexpected data for this file.');
        }
        if (self::positiveInt($file['modId'] ?? null) !== $modId) {
            throw new CurseForgeException('File ' . $serverPackFileId . ' does not belong to this modpack.');
        }
        if (($file['isServerPack'] ?? null) !== true) {
            throw new CurseForgeException('File ' . $serverPackFileId . ' is not a server pack. Only official server packs can be installed.');
        }
        if (($file['isAvailable'] ?? true) === false) {
            throw new CurseForgeException('This server pack is not available on CurseForge at the moment.');
        }

        $url = $file['downloadUrl'] ?? null;
        if (!is_string($url) || $url === '') {
            throw self::distributionDisabledException($mod);
        }

        $fileName = is_string($file['fileName'] ?? null) ? basename(str_replace('\\', '/', $file['fileName'])) : '';
        if ($fileName === '' || $fileName === '.' || $fileName === '..' || preg_match('/[\x00-\x1f\x7f]/', $fileName)) {
            throw new CurseForgeException('CurseForge returned an unusable file name for this server pack.');
        }

        $fileLength = self::positiveInt($file['fileLength'] ?? null);
        $cdn = $this->resolveCdn(self::encodeDownloadUrl($url));
        if ($fileLength !== null && $cdn['length'] !== null && $cdn['length'] !== $fileLength) {
            throw new CurseForgeException(sprintf(
                'The CurseForge download server reports %d bytes for this file, but CurseForge lists %d bytes. ' .
                'Nothing was downloaded. Please try again later.',
                $cdn['length'],
                $fileLength
            ));
        }

        return ['url' => $cdn['url'], 'fileName' => $fileName, 'fileLength' => $fileLength];
    }

    /**
     * A project from the API, checked: it must have an ID and a name and be a Minecraft modpack (game 432,
     * class 4471). A project of another game or class, or one that does not say, is refused.
     *
     * @return array<string,mixed>
     */
    private static function requireModpack(mixed $mod): array
    {
        if (!is_array($mod) || self::positiveInt($mod['id'] ?? null) === null || self::text($mod['name'] ?? '') === '') {
            throw new CurseForgeException('CurseForge returned unexpected data for this project.');
        }
        if (self::positiveInt($mod['gameId'] ?? null) !== self::GAME_ID_MINECRAFT
            || self::positiveInt($mod['classId'] ?? null) !== self::CLASS_ID_MODPACKS) {
            throw new CurseForgeException('Project ' . (int) $mod['id'] . ' is not a Minecraft modpack.');
        }

        return $mod;
    }

    /** A positive whole number from a response field (int or digit string), or null. */
    private static function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        return is_string($value) && preg_match('/^[1-9]\d{0,17}$/', $value) ? (int) $value : null;
    }

    /**
     * Percent-encode the path of a download URL from the API.
     *
     * CurseForge puts the file name into downloadUrl as it is, so it can contain spaces, "#", "?", "+" or
     * brackets. Wings parses the URL with Go's net/url, where a raw "#" or "?" would cut the path short and a
     * different file would be requested. A file URL has no query string or fragment of its own, so everything
     * after the host is treated as the path. Already encoded parts are not encoded twice. The scheme and host
     * are left exactly as they are and are checked by isAllowedDownloadUrl() afterwards.
     */
    public static function encodeDownloadUrl(string $url): string
    {
        if (!preg_match('#^([a-z][a-z0-9+.\-]*://[^/?\#\\\\]*)(.*)$#is', $url, $m)) {
            return $url;
        }
        // Anything odd between the host and the path (a backslash, a bare "?" or "#") is left alone, so the
        // allowlist check sees the URL exactly as it arrived and refuses it.
        if ($m[2] !== '' && $m[2][0] !== '/') {
            return $url;
        }
        $segments = array_map(
            fn (string $segment) => rawurlencode(rawurldecode($segment)),
            explode('/', $m[2])
        );

        return $m[1] . implode('/', $segments);
    }

    /** https and a CurseForge host. The only URLs ever handed to Wings. */
    public static function isAllowedDownloadUrl(string $url): bool
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = (string) (parse_url($url, PHP_URL_HOST) ?: '');

        return $scheme === 'https' && preg_match('/(^|\.)(forgecdn\.net|curseforge\.com)$/i', $host) === 1;
    }

    /** scheme://host of a URL, for error messages. */
    public static function describeUrl(string $url): string
    {
        return strtolower((string) parse_url($url, PHP_URL_SCHEME)) . '://' . (parse_url($url, PHP_URL_HOST) ?: '');
    }

    /**
     * Follow CDN redirects on the panel side and return the final URL.
     *
     * Wings never follows redirects (it fails with "got bad response status from endpoint: 302 Found"), and
     * edge.forgecdn.net answers every file with a 302 to mediafilez.forgecdn.net. Every hop must pass
     * isAllowedDownloadUrl(), so a redirect off the CurseForge CDN is refused, not followed.
     */
    public function resolveCdnUrl(string $url): string
    {
        return $this->resolveCdn($url)['url'];
    }

    /**
     * resolveCdnUrl(), plus the Content-Length of the final answer (null when the CDN sends none).
     *
     * @return array{url:string,length:?int}
     */
    public function resolveCdn(string $url): array
    {
        // Wings parses the URL with Go's net/url; a raw space would be refused there.
        $url = str_replace(' ', '%20', $url);

        for ($hop = 0; $hop <= self::MAX_CDN_REDIRECTS; $hop++) {
            if (!self::isAllowedDownloadUrl($url)) {
                throw new CurseForgeException('Refusing to download from an unexpected location: ' . self::describeUrl($url));
            }

            try {
                $res = Http::withoutRedirecting()->timeout(20)->head($url);
            } catch (ConnectionException $e) {
                throw new CurseForgeException('Could not reach the CurseForge download server. Please try again.');
            }

            if ($res->successful()) {
                return ['url' => $url, 'length' => self::positiveInt($res->header('Content-Length'))];
            }

            $location = $res->redirect() ? trim((string) $res->header('Location')) : '';
            if ($location === '') {
                throw new CurseForgeException('The CurseForge download server returned HTTP ' . $res->status() . ' for this file.');
            }
            if (str_starts_with($location, '/') && !str_starts_with($location, '//')) {
                $location = self::describeUrl($url) . $location;
            }
            $url = str_replace(' ', '%20', $location);
        }

        throw new CurseForgeException('Too many redirects from the CurseForge download server.');
    }
}
