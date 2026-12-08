<?php

namespace ModpackInstaller\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\JavaPicker;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\LoaderCheck;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\StartScriptDetector;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\ZipListing;

/** The Java choice, the loader/Java fit warnings, start script detection and the manifest-format rule. */
class PackChecksTest extends TestCase
{
    public static function javaCases(): array
    {
        return [
            ['1.7.10', 8], ['1.12.2', 8], ['1.16.5', 8], ['1.17', 16], ['1.17.1', 16], ['1.18', 17], ['1.18.2', 17],
            ['1.20.1', 17], ['1.20.4', 17], ['1.20.5', 21], ['1.20.6', 21], ['1.21', 21], ['1.21.1', 21], ['1.21.11', 21],
            ['26.1', 25], ['26.1.2', 25], ['27.0', 25],
        ];
    }

    #[DataProvider('javaCases')]
    public function test_java_for_minecraft_version(string $mc, int $java): void
    {
        $this->assertSame($java, JavaPicker::javaFor($mc));
        $this->assertSame("ghcr.io/pterodactyl/yolks:java_$java", JavaPicker::imageFor([$mc, 'Forge']));
    }

    public function test_the_highest_exact_version_wins_and_loaders_are_ignored(): void
    {
        $this->assertSame('1.21.1', JavaPicker::minecraftVersion(['NeoForge', '1.21', '1.21.1', 'Server']));
        $this->assertSame('1.12.2', JavaPicker::minecraftVersion(['1.12.2']));
        $this->assertNull(JavaPicker::minecraftVersion(['Forge', '1.20-Snapshot', null, 7]));
        $this->assertNull(JavaPicker::imageFor(['Forge']));
        $this->assertNull(JavaPicker::javaFor(null));
    }

    public function test_java_of_an_image(): void
    {
        $this->assertSame(17, JavaPicker::javaOfImage('ghcr.io/pterodactyl/yolks:java_17'));
        $this->assertSame(8, JavaPicker::javaOfImage('ghcr.io/pterodactyl/yolks:java_8'));
        $this->assertSame(21, JavaPicker::javaOfImage('ghcr.io/ptero-eggs/yolks:java21'));
        $this->assertNull(JavaPicker::javaOfImage('ghcr.io/parkervcp/yolks:debian'));
        $this->assertNull(JavaPicker::javaOfImage(null));
    }

    public function test_egg_loader_from_its_name(): void
    {
        $this->assertSame('Forge', LoaderCheck::eggLoader('Forge Minecraft'));
        $this->assertSame('NeoForge', LoaderCheck::eggLoader('NeoForge'));
        $this->assertSame('Fabric', LoaderCheck::eggLoader('Fabric'));
        $this->assertSame('Plugin server', LoaderCheck::eggLoader('Paper'));
        $this->assertSame('Vanilla', LoaderCheck::eggLoader('Vanilla Minecraft'));
        $this->assertSame('any', LoaderCheck::eggLoader('Modpack server pack'));
        $this->assertNull(LoaderCheck::eggLoader('Bungeecord'));
    }

    public function test_fit_warnings(): void
    {
        // NeoForge 1.21.1 pack on a Forge egg with Java 17: both warnings.
        $w = LoaderCheck::warnings(['1.21.1', 'NeoForge'], 'Forge Minecraft', 'ghcr.io/pterodactyl/yolks:java_17');
        $this->assertCount(2, $w);
        $this->assertStringContainsString('for NeoForge, but this server uses the "Forge Minecraft" egg', $w[0]);
        $this->assertStringContainsString('Minecraft 1.21.1, which usually runs on Java 21, but this server\'s image uses Java 17', $w[1]);

        // SkyFactory 4 names no loader: unknown, no loader warning; Java 8 fits 1.12.2.
        $this->assertSame([], LoaderCheck::warnings(['1.12.2'], 'Vanilla Minecraft', 'ghcr.io/pterodactyl/yolks:java_8'));
        $this->assertSame([], LoaderCheck::warnings(['1.20.1', 'Forge'], 'Forge Minecraft', 'ghcr.io/pterodactyl/yolks:java_17'));
        // The modpack egg runs any loader; an unknown egg or image gives no warning.
        $this->assertSame([], LoaderCheck::warnings(['1.20.1', 'Fabric'], 'Modpack server pack', 'ghcr.io/pterodactyl/yolks:java_17'));
        $this->assertSame([], LoaderCheck::warnings(['1.20.1', 'Fabric'], 'Some custom egg', 'custom/image'));
        $this->assertSame([], LoaderCheck::warnings([], 'Forge Minecraft', 'ghcr.io/pterodactyl/yolks:java_17'));
        // NeoForge egg for a Forge-or-NeoForge pack: fits.
        $this->assertSame([], LoaderCheck::warnings(['1.20.1', 'Forge', 'NeoForge'], 'NeoForge', null));
    }

    public function test_start_script_detection(): void
    {
        $f = fn (string $n) => ['name' => $n, 'file' => true, 'directory' => false];
        $this->assertSame('ServerStart.sh', StartScriptDetector::pick([$f('ServerStart.sh'), $f('ServerStart.bat'), $f('Install.sh'), $f('settings.sh')]));
        $this->assertSame('startserver.sh', StartScriptDetector::pick([$f('startserver.sh'), $f('startserver.bat'), $f('README.md')]));
        $this->assertSame('run.sh', StartScriptDetector::pick([$f('run.sh'), $f('user_jvm_args.txt')]));
        $this->assertNull(StartScriptDetector::pick([]));
        $this->assertNull(StartScriptDetector::pick([$f('start.sh'), $f('run.sh')]));
        $this->assertNull(StartScriptDetector::pick([$f('start.sh.txt'), $f('mystart.sh')]));
        $this->assertNull(StartScriptDetector::pick([['name' => 'start.sh', 'file' => false, 'directory' => true]]));
        $this->assertNull(StartScriptDetector::pick(['x', null, ['name' => 5]]));
        $this->assertSame(['Launch.sh'], StartScriptDetector::candidates([$f('Launch.sh')]));
        // An upper-case .SH would fail the egg variable's rule, so it is not offered.
        $this->assertSame([], StartScriptDetector::candidates([$f('LAUNCH.SH')]));
    }

    public function test_manifest_format_classification(): void
    {
        $this->assertTrue(ZipListing::classify(['manifest.json', 'modlist.html', 'overrides/', 'overrides/mods/a.jar'])['manifestFormat']);
        $this->assertTrue(ZipListing::classify(['Manifest.JSON', 'overrides/start.sh'])['manifestFormat'], 'A script in a folder does not count.');
        $this->assertFalse(ZipListing::classify(['manifest.json', 'startserver.sh'])['manifestFormat']);
        $this->assertFalse(ZipListing::classify(['manifest.json', 'start.bat'])['manifestFormat']);
        $this->assertFalse(ZipListing::classify(['ServerStart.sh', 'mods/'])['manifestFormat']);
        $this->assertFalse(ZipListing::classify(['Pack/manifest.json'])['manifestFormat'], 'Only the root is looked at.');
        $this->assertFalse(ZipListing::classify(['manifest.json/', 'x.txt'])['manifestFormat'], 'A folder is not the file.');
    }
}
