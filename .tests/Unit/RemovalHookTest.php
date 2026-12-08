<?php

namespace ModpackInstaller\Tests;

use PHPUnit\Framework\TestCase;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\Admin\BlueprintAdminLibrary;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\FakeDb;

require_once dirname(__DIR__, 2) . '/private/forget-settings.php';

/**
 * The removal hook (private/remove.sh -> private/forget-settings.php) must delete this extension's own settings rows,
 * and nothing else: no other extension's rows, no files, no root-only actions.
 */
final class RemovalHookTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    protected function setUp(): void
    {
        FakeDb::$data = [
            'modpackinstaller::api_key' => 'enc:v1:SECRET-CIPHERTEXT',
            'modpackinstaller::egg_id' => 7,
            'modpackinstallerx::api_key' => 'other extension, similar name',
            'otherext::api_key' => 'other extension',
            'settings::app:name' => 'Pterodactyl',
        ];
        FakeDb::$writes = [];
    }

    public function testDeletesOnlyThisExtensionsRows(): void
    {
        $out = modpackinstaller_forget_settings(new BlueprintAdminLibrary(), false);

        $this->assertSame('deleted settings records: api_key, egg_id', $out);
        $this->assertSame([
            'modpackinstallerx::api_key' => 'other extension, similar name',
            'otherext::api_key' => 'other extension',
            'settings::app:name' => 'Pterodactyl',
        ], FakeDb::$data);
        $this->assertSame([], FakeDb::$writes);
    }

    public function testDryRunDeletesNothing(): void
    {
        $before = FakeDb::$data;
        $out = modpackinstaller_forget_settings(new BlueprintAdminLibrary(), true);

        $this->assertSame('would delete settings records: api_key, egg_id', $out);
        $this->assertSame($before, FakeDb::$data);
    }

    public function testNothingToDelete(): void
    {
        unset(FakeDb::$data['modpackinstaller::api_key'], FakeDb::$data['modpackinstaller::egg_id']);
        $before = FakeDb::$data;

        $this->assertSame('deleted settings records: none', modpackinstaller_forget_settings(new BlueprintAdminLibrary(), false));
        $this->assertSame($before, FakeDb::$data);
    }

    public function testOutputNeverContainsAValue(): void
    {
        foreach ([true, false] as $dryRun) {
            $this->setUp();
            $out = modpackinstaller_forget_settings(new BlueprintAdminLibrary(), $dryRun);
            $this->assertStringNotContainsString('SECRET', $out);
            $this->assertStringNotContainsString('enc:v1', $out);
        }
    }

    public function testShellHookOnlyCallsThePhpHelper(): void
    {
        $script = file_get_contents(self::ROOT . '/private/remove.sh');
        $code = array_values(array_filter(
            array_map('trim', explode("\n", $script)),
            fn (string $l) => $l !== '' && !str_starts_with($l, '#')
        ));

        $this->assertSame([
            'php "${PTERODACTYL_DIRECTORY:-.}/.blueprint/extensions/modpackinstaller/private/forget-settings.php" \\',
            '|| echo "modpackinstaller: could not delete the extension\'s settings rows. See README.md, \"Uninstalling\"."',
        ], $code, 'remove.sh must stay a single php call with an echo fallback');

        exec('bash -n ' . escapeshellarg(self::ROOT . '/private/remove.sh') . ' 2>&1', $o, $rc);
        $this->assertSame(0, $rc, implode("\n", $o));
    }

    public function testPhpHelperHasNoFileOrShellOperations(): void
    {
        $php = file_get_contents(self::ROOT . '/private/forget-settings.php');
        foreach (['unlink', 'rmdir', 'exec(', 'shell_exec', 'system(', 'passthru', 'proc_open', 'popen', 'file_put_contents',
            'fopen', 'rename(', 'DB::', '->delete(', 'Storage::', 'sudo'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $php, "forget-settings.php must not use $forbidden");
        }
        // Only Blueprint's own prefix delete, on this extension's table.
        $this->assertSame(1, substr_count($php, '->dbForgetAll('));
        $this->assertStringContainsString("const MODPACKINSTALLER_SETTINGS_TABLE = 'modpackinstaller';", $php);
    }

    public function testConfShipsTheHookAndNoOtherScripts(): void
    {
        $conf = file_get_contents(self::ROOT . '/conf.yml');
        $this->assertMatchesRegularExpression('/^\s+directory: "private"$/m', $conf);
        $this->assertMatchesRegularExpression('/^\s+flags: ""$/m', $conf, 'no escalation flags');

        $files = array_values(array_diff(scandir(self::ROOT . '/private'), ['.', '..']));
        sort($files);
        $this->assertSame(['forget-settings.php', 'remove.sh'], $files, 'no install.sh, update.sh or export.sh');
    }
}
