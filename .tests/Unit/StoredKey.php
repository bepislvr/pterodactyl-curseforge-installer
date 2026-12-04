<?php

namespace ModpackInstaller\Tests;

use Illuminate\Support\Facades\Crypt;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\ApiKeyStore;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\Client\BlueprintClientLibrary;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\FakeDb;

/** Helpers for the encrypted API key: a fixed test APP_KEY, seeding, and reading the stored value back. */
trait StoredKey
{
    protected const RECORD = 'modpackinstaller::api_key';

    protected static function testAppKey(): string
    {
        return 'base64:' . base64_encode(str_repeat('k', 32));
    }

    /** Store a key the way the current version does (encrypted). */
    protected function seedEncryptedKey(string $key): void
    {
        (new ApiKeyStore(new BlueprintClientLibrary()))->save($key);
    }

    /** Store a key the way versions before encryption did (plain text). */
    protected function seedPlaintextKey(string $key): void
    {
        FakeDb::$data[self::RECORD] = $key;
    }

    /**
     * The stored key, decrypted. Fails unless the stored value is in the encrypted format and holds no plaintext, and
     * unless no value ever written through dbSet() (in any test so far) contained this key in plain text.
     */
    protected function storedKey(): string
    {
        $raw = FakeDb::$data[self::RECORD] ?? null;
        $this->assertIsString($raw, 'No API key is stored.');
        $this->assertStringStartsWith(ApiKeyStore::PREFIX, $raw, 'The stored API key is not encrypted.');
        $key = Crypt::decryptString(substr($raw, strlen(ApiKeyStore::PREFIX)));
        $this->assertStringNotContainsString($key, $raw, 'The stored value contains the key in plain text.');
        foreach (FakeDb::$writes as $written) {
            $this->assertStringNotContainsString($key, serialize($written), 'The key was written in plain text at some point.');
        }

        return $key;
    }
}
