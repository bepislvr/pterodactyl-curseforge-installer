<?php

use Illuminate\Support\Facades\Route;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\AdminCreateController;
use Pterodactyl\Http\Middleware\AdminAuthenticate;
use Pterodactyl\Http\Middleware\RequireTwoFactorAuthentication;

/*
 * Mounted by Blueprint under /extensions/modpackinstaller with only the "blueprint" middleware group (session,
 * cookies, CSRF, bindings): NO authentication of its own. Every route here must sit in this group, which adds the
 * same middleware as the panel's admin area. .tests/Unit/AdminRoutesTest.php fails on any route without it.
 */
Route::group([
    'prefix' => '/admin',
    'middleware' => ['auth', 'auth.session', RequireTwoFactorAuthentication::class, AdminAuthenticate::class],
], function () {
    Route::get('/options', [AdminCreateController::class, 'options']);
    Route::post('/search', [AdminCreateController::class, 'search']);
    Route::post('/resolve', [AdminCreateController::class, 'resolve']);
    Route::post('/create', [AdminCreateController::class, 'create']);
    Route::get('/runs/{run}', [AdminCreateController::class, 'status'])->where('run', '[0-9a-f]{16}');
    Route::post('/runs/{run}/delete-server', [AdminCreateController::class, 'deleteServer'])->where('run', '[0-9a-f]{16}');
});
