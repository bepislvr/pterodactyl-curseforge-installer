<?php

namespace Pterodactyl\BlueprintFramework\Extensions\modpackinstaller;

/**
 * Warnings, never errors, when a pack does not seem to fit the server it is installed on: its loader against the
 * server's egg, and its Minecraft version against the server's Java image. A pack that names no loader (SkyFactory 4
 * does not) is unknown, not vanilla: no loader warning then.
 *
 * The warnings quote loader and version names from CurseForge, so they are only ever returned in a response.
 */
final class LoaderCheck
{
    public const PACK_LOADERS = ['NeoForge', 'Forge', 'Fabric', 'Quilt'];

    /** @param list<mixed> $gameVersions @return list<string> */
    public static function packLoaders(array $gameVersions): array
    {
        $found = [];
        foreach ($gameVersions as $v) {
            foreach (self::PACK_LOADERS as $loader) {
                if (is_string($v) && strcasecmp(trim($v), $loader) === 0 && !in_array($loader, $found, true)) {
                    $found[] = $loader;
                }
            }
        }

        return $found;
    }

    /**
     * What the egg runs, from its name: "any" for the extension's own egg, a loader name, "Plugin server" for
     * Paper-type eggs, "Vanilla", or null when unknown.
     */
    public static function eggLoader(string $eggName): ?string
    {
        if (strcasecmp(trim($eggName), ModpackEgg::NAME) === 0) {
            return 'any';
        }

        return match (true) {
            (bool) preg_match('/\bneo\s?forge\b/i', $eggName) => 'NeoForge',
            (bool) preg_match('/(?<!neo)\bforge\b/i', $eggName) => 'Forge',
            (bool) preg_match('/\bfabric\b/i', $eggName) => 'Fabric',
            (bool) preg_match('/\bquilt\b/i', $eggName) => 'Quilt',
            (bool) preg_match('/\b(paper|spigot|purpur|bukkit|folia)\b/i', $eggName) => 'Plugin server',
            (bool) preg_match('/\bsponge\b/i', $eggName) => 'Sponge',
            (bool) preg_match('/\bvanilla\b/i', $eggName) => 'Vanilla',
            default => null,
        };
    }

    /**
     * @param list<mixed> $gameVersions the gameVersions of the pack's file
     *
     * @return list<string>
     */
    public static function warnings(array $gameVersions, string $eggName, ?string $image): array
    {
        $warnings = [];

        $loaders = self::packLoaders($gameVersions);
        $egg = self::eggLoader($eggName);
        if ($loaders !== [] && $egg !== null && $egg !== 'any' && !in_array($egg, $loaders, true)) {
            $warnings[] = sprintf(
                'This pack is for %s, but this server uses the "%s" egg (%s). The pack may not start; an administrator ' .
                'may need to change the server\'s egg.',
                implode(' or ', $loaders),
                $eggName,
                $egg
            );
        }

        $minecraft = JavaPicker::minecraftVersion($gameVersions);
        $wanted = JavaPicker::javaFor($minecraft);
        $have = JavaPicker::javaOfImage($image);
        if ($wanted !== null && $have !== null && $wanted !== $have) {
            $warnings[] = sprintf(
                'This pack is for Minecraft %s, which usually runs on Java %d, but this server\'s image uses Java %d. ' .
                'The pack may not start; an administrator may need to change the server\'s Docker image.',
                $minecraft,
                $wanted,
                $have
            );
        }

        return $warnings;
    }
}
