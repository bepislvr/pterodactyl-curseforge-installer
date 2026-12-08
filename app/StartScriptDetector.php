<?php

namespace Pterodactyl\BlueprintFramework\Extensions\modpackinstaller;

/**
 * Finds the start script in a server root after a server pack was extracted, from Wings' listing of the server's own
 * files. Exactly one known name: that is the start script. None or several: no choice is made, and the admin sets the
 * egg variable by hand (owner's decision, 2026-12-08). Helper scripts such as Install.sh or settings.sh never count.
 */
final class StartScriptDetector
{
    /** Known start script names, compared without case. */
    public const NAMES = [
        'startserver.sh', 'serverstart.sh', 'start.sh', 'start-server.sh', 'start_server.sh', 'server-start.sh',
        'server_start.sh', 'launch.sh', 'launchserver.sh', 'launch-server.sh', 'run.sh', 'runserver.sh', 'run-server.sh',
    ];

    /** The egg variable accepts only a plain file name ending in .sh (no path). */
    public const VALUE_PATTERN = '/^[A-Za-z0-9._-]{1,61}\.sh$/';

    /**
     * Files in the root whose name is a known start script name, with their own spelling.
     *
     * @param array<int,mixed> $entries Wings directory entries
     *
     * @return list<string>
     */
    public static function candidates(array $entries): array
    {
        $found = [];
        foreach ($entries as $entry) {
            if (!is_array($entry) || !is_string($entry['name'] ?? null) || ($entry['directory'] ?? false) === true
                || ($entry['file'] ?? true) === false) {
                continue;
            }
            $name = $entry['name'];
            if (in_array(strtolower($name), self::NAMES, true) && preg_match(self::VALUE_PATTERN, $name)) {
                $found[] = $name;
            }
        }

        return $found;
    }

    /** @param array<int,mixed> $entries */
    public static function pick(array $entries): ?string
    {
        $candidates = self::candidates($entries);

        return count($candidates) === 1 ? $candidates[0] : null;
    }
}
