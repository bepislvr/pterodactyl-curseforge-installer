<?php

/*
 * Deletes this extension's own rows from the panel's `settings` table, through Blueprint's own dbForgetAll(), which
 * deletes keys starting with "modpackinstaller::" and nothing else. Prints record names only, never values.
 *
 * Run by remove.sh as the web server user. By hand, from the panel directory, as the web server user:
 *   php .blueprint/extensions/modpackinstaller/private/forget-settings.php --dry-run   (lists, deletes nothing)
 */

const MODPACKINSTALLER_SETTINGS_TABLE = 'modpackinstaller';

/** @param object $blueprint a Blueprint extension library (dbGetMany, dbForgetAll) */
function modpackinstaller_forget_settings(object $blueprint, bool $dryRun): string
{
    $records = array_keys($blueprint->dbGetMany(MODPACKINSTALLER_SETTINGS_TABLE));
    sort($records);
    $names = $records === [] ? 'none' : implode(', ', $records);

    if ($dryRun) {
        return 'would delete settings records: ' . $names;
    }
    if ($records !== []) {
        $blueprint->dbForgetAll(MODPACKINSTALLER_SETTINGS_TABLE);
    }

    return 'deleted settings records: ' . $names;
}

// Boot the panel only when run as a script (tests include this file for the function above).
if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    // This file lives in <panel>/.blueprint/extensions/modpackinstaller/private/.
    $panel = dirname(__DIR__, 4);
    require $panel . '/vendor/autoload.php';
    $app = require $panel . '/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $library = $app->make(Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\Console\BlueprintConsoleLibrary::class);

    echo 'modpackinstaller: ' . modpackinstaller_forget_settings($library, in_array('--dry-run', $argv, true)) . PHP_EOL;
}
