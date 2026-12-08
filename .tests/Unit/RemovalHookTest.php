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

    /**
     * Runs the real script as its own PHP process inside a fake panel layout, so the command line itself is covered:
     * the --dry-run flag, the boot path (dirname(__DIR__, 4)) and the output. The fake panel's library keeps its rows
     * in a JSON file, so the test can see what the process deleted.
     */
    public function testCommandLineDryRunDeletesNothingAndPlainRunDeletesOwnRows(): void
    {
        $panel = sys_get_temp_dir() . '/modpackinstaller-hook-' . bin2hex(random_bytes(6));
        $private = $panel . '/.blueprint/extensions/modpackinstaller/private';
        mkdir($private, 0777, true);
        mkdir($panel . '/vendor');
        mkdir($panel . '/bootstrap');
        copy(self::ROOT . '/private/forget-settings.php', $private . '/forget-settings.php');
        $rows = $panel . '/settings.json';
        file_put_contents($rows, json_encode([
            'modpackinstaller::api_key' => 'enc:v1:SECRET-CIPHERTEXT',
            'otherext::api_key' => 'other extension',
        ]));
        file_put_contents($panel . '/vendor/autoload.php', "<?php\n");
        file_put_contents($panel . '/bootstrap/app.php', '<?php
            return new class {
                public function make(string $class): object
                {
                    if ($class === "Illuminate\\Contracts\\Console\\Kernel") {
                        return new class { public function bootstrap(): void {} };
                    }
                    if ($class !== "Pterodactyl\\BlueprintFramework\\Libraries\\ExtensionLibrary\\Console\\BlueprintConsoleLibrary") {
                        throw new RuntimeException("unexpected class " . $class);
                    }
                    return new class {
                        private string $f = __DIR__ . "/../settings.json";
                        public function dbGetMany(string $t): array {
                            $out = [];
                            foreach (json_decode(file_get_contents($this->f), true) as $k => $v) {
                                if (str_starts_with($k, "$t::")) { $out[substr($k, strlen($t) + 2)] = $v; }
                            }
                            return $out;
                        }
                        public function dbForgetAll(string $t): bool {
                            $rows = json_decode(file_get_contents($this->f), true);
                            foreach (array_keys($rows) as $k) { if (str_starts_with($k, "$t::")) { unset($rows[$k]); } }
                            file_put_contents($this->f, json_encode($rows));
                            return true;
                        }
                    };
                }
            };
        ');

        try {
            $run = function (array $args) use ($private): string {
                $cmd = array_merge([PHP_BINARY, $private . '/forget-settings.php'], $args);
                exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>&1', $out, $rc);
                $this->assertSame(0, $rc, implode("\n", $out));

                return implode("\n", $out);
            };

            $dry = $run(['--dry-run']);
            $this->assertSame('modpackinstaller: would delete settings records: api_key', $dry);
            $this->assertArrayHasKey('modpackinstaller::api_key', json_decode(file_get_contents($rows), true));

            $real = $run([]);
            $this->assertSame('modpackinstaller: deleted settings records: api_key', $real);
            $this->assertSame(['otherext::api_key' => 'other extension'], json_decode(file_get_contents($rows), true));

            foreach ([$dry, $real] as $out) {
                $this->assertStringNotContainsString('SECRET', $out);
            }
        } finally {
            foreach (['/.blueprint/extensions/modpackinstaller/private/forget-settings.php', '/vendor/autoload.php',
                '/bootstrap/app.php', '/settings.json'] as $f) {
                @unlink($panel . $f);
            }
            foreach (['/.blueprint/extensions/modpackinstaller/private', '/.blueprint/extensions/modpackinstaller',
                '/.blueprint/extensions', '/.blueprint', '/vendor', '/bootstrap', ''] as $d) {
                @rmdir($panel . $d);
            }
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
