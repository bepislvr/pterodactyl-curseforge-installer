<?php

namespace Pterodactyl\BlueprintFramework\Extensions\modpackinstaller;

/**
 * The Java image for a Minecraft version. The six images are our own fixed values (the panel's stock Minecraft eggs
 * use the same registry); the owner decided on 2026-12-08 that the chosen tag counts as our value, not CurseForge data.
 */
final class JavaPicker
{
    /** Java major version => image. The modpack egg lists exactly these. */
    public const IMAGES = [
        8 => 'ghcr.io/pterodactyl/yolks:java_8',
        11 => 'ghcr.io/pterodactyl/yolks:java_11',
        16 => 'ghcr.io/pterodactyl/yolks:java_16',
        17 => 'ghcr.io/pterodactyl/yolks:java_17',
        21 => 'ghcr.io/pterodactyl/yolks:java_21',
        25 => 'ghcr.io/pterodactyl/yolks:java_25',
    ];

    /**
     * The Minecraft version among a file's gameVersions: entries like "1.12.2" or "26.1" (loader names such as
     * "NeoForge" and family entries are skipped or lose to the exact version), the highest one wins.
     *
     * @param list<mixed> $gameVersions
     */
    public static function minecraftVersion(array $gameVersions): ?string
    {
        $best = null;
        foreach ($gameVersions as $v) {
            if (is_string($v) && preg_match('/^\d{1,3}\.\d{1,3}(\.\d{1,3})?$/', $v) && ($best === null || version_compare($v, $best, '>'))) {
                $best = $v;
            }
        }

        return $best;
    }

    /** 1.16.5 and older: 8; 1.17.x: 16; 1.18 to 1.20.4: 17; 1.20.5 to 1.21.x: 21; 26.1 and newer: 25. */
    public static function javaFor(?string $minecraft): ?int
    {
        if ($minecraft === null || !preg_match('/^\d+\.\d+(\.\d+)?$/', $minecraft)) {
            return null;
        }

        return match (true) {
            version_compare($minecraft, '1.17', '<') => 8,
            version_compare($minecraft, '1.18', '<') => 16,
            version_compare($minecraft, '1.20.5', '<') => 17,
            version_compare($minecraft, '2', '<') => 21,
            default => 25,
        };
    }

    /** @param list<mixed> $gameVersions */
    public static function imageFor(array $gameVersions): ?string
    {
        $java = self::javaFor(self::minecraftVersion($gameVersions));

        return $java === null ? null : self::IMAGES[$java];
    }

    /** The Java major version of an image such as "ghcr.io/pterodactyl/yolks:java_17", or null. */
    public static function javaOfImage(?string $image): ?int
    {
        return is_string($image) && preg_match('/[:_\/-]java[_-]?(\d{1,2})(\b|$)/i', $image, $m) ? (int) $m[1] : null;
    }
}
