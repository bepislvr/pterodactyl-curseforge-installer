<?php

namespace ModpackInstaller\Tests;

use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\ApiKeyStore;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\Admin\BlueprintAdminLibrary;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\Client\BlueprintClientLibrary;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\FakeDb;
use Pterodactyl\Models\Server;

/**
 * The API key is stored encrypted with the panel's APP_KEY. A plaintext key saved by an older version still works
 * and is encrypted in place the first time it is read. A value that cannot be decrypted counts as "no usable key".
 */
class ApiKeyStoreTest extends ControllerTestCase
{
    /** A realistic shape for a CurseForge key, so the plaintext checks below are meaningful. */
    private const REAL_SHAPE = '$2a$10$abcdefghijklmnopqrstuvABCDEFGHIJKLMNOPQRSTUVWXYZ012345';

    private function store(): ApiKeyStore
    {
        return new ApiKeyStore(new BlueprintClientLibrary());
    }

    // ---- the store ----------------------------------------------------------------------------------------------

    public function test_save_stores_only_ciphertext_and_get_returns_the_key(): void
    {
        FakeDb::$data = [];
        $this->store()->save(self::REAL_SHAPE);

        $raw = FakeDb::$data[self::RECORD];
        $this->assertStringStartsWith('enc:v1:', $raw);
        $this->assertStringNotContainsString(self::REAL_SHAPE, $raw);
        $this->assertStringNotContainsString('abcdefghijklmnop', $raw);
        $this->assertSame(self::REAL_SHAPE, $this->store()->get());
        $this->assertSame(ApiKeyStore::OK, $this->store()->status());
    }

    public function test_each_save_uses_a_fresh_iv(): void
    {
        $this->store()->save('same-key');
        $first = FakeDb::$data[self::RECORD];
        $this->store()->save('same-key');

        $this->assertNotSame($first, FakeDb::$data[self::RECORD]);
    }

    public function test_the_admin_and_client_libraries_read_the_same_record(): void
    {
        (new ApiKeyStore(new BlueprintAdminLibrary()))->save('shared-key');

        $this->assertSame('shared-key', $this->store()->get());
    }

    // ---- migration of a plaintext key -------------------------------------------------------------------------

    public function test_a_plaintext_key_is_returned_and_encrypted_in_place(): void
    {
        $this->seedPlaintextKey(self::REAL_SHAPE);

        $this->assertSame(self::REAL_SHAPE, $this->store()->get());

        $this->assertSame([self::RECORD], array_keys(FakeDb::$data), 'Migration must not add records.');
        $this->assertSame(self::REAL_SHAPE, $this->storedKey());
        // Reading again decrypts and leaves the stored value alone.
        $migrated = FakeDb::$data[self::RECORD];
        $this->assertSame(self::REAL_SHAPE, $this->store()->get());
        $this->assertSame($migrated, FakeDb::$data[self::RECORD]);
    }

    public function test_status_migrates_a_plaintext_key_too(): void
    {
        $this->seedPlaintextKey('legacy-key');

        $this->assertSame(ApiKeyStore::OK, $this->store()->status());
        $this->assertSame('legacy-key', $this->storedKey());
    }

    public function test_a_search_with_a_plaintext_key_uses_it_and_leaves_it_encrypted(): void
    {
        $this->seedPlaintextKey(self::REAL_SHAPE);
        Http::fake([self::API . '/v1/mods/search*' => Http::response(['data' => [self::mod()]])]);

        $response = $this->controller()->search($this->request(['query' => 'abc']), new Server());

        $this->assertSame(200, $response->getStatusCode());
        Http::assertSent(fn (ClientRequest $r) => $r->hasHeader('x-api-key', self::REAL_SHAPE));
        Http::assertSentCount(1);
        $this->assertSame(self::REAL_SHAPE, $this->storedKey());
        $this->assertStringNotContainsString(self::REAL_SHAPE, $response->getContent());
    }

    public function test_an_install_with_a_plaintext_key_works_after_migration(): void
    {
        $this->seedPlaintextKey('legacy-key');
        $this->fakeInstallable();
        $installer = new RecordingInstaller();

        $response = $this->controller($installer)->install(
            $this->request(['mod_id' => 1001, 'server_pack_file_id' => 2002]),
            new Server()
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertCount(1, $installer->calls);
        Http::assertSent(fn (ClientRequest $r) => str_starts_with($r->url(), self::API) && $r->hasHeader('x-api-key', 'legacy-key'));
        $this->assertSame('legacy-key', $this->storedKey());
    }

    // ---- nothing stored, or unreadable ------------------------------------------------------------------------

    public function test_no_key_for_a_missing_empty_or_odd_value(): void
    {
        foreach ([null, '', false, 0, ['k'], 12345] as $value) {
            FakeDb::$data = $value === null ? [] : [self::RECORD => $value];

            $this->assertNull($this->store()->get());
            $this->assertSame(ApiKeyStore::NONE, $this->store()->status());
            $this->assertSame($value === null ? [] : [self::RECORD => $value], FakeDb::$data, 'An odd value is left alone.');
        }
    }

    public function test_a_key_encrypted_under_another_app_key_is_unreadable_and_left_alone(): void
    {
        $other = new Encrypter(str_repeat('z', 32), 'aes-256-cbc');
        $raw = ApiKeyStore::PREFIX . $other->encryptString('old-key');
        FakeDb::$data = [self::RECORD => $raw];

        $this->assertNull($this->store()->get());
        $this->assertSame(ApiKeyStore::UNREADABLE, $this->store()->status());
        $this->assertSame([self::RECORD => $raw], FakeDb::$data, 'An unreadable key is neither deleted nor overwritten.');
    }

    public function test_garbage_after_the_prefix_is_unreadable(): void
    {
        foreach (['', 'not-base64', base64_encode('{"iv":"x","value":"y","mac":"z"}')] as $tail) {
            FakeDb::$data = [self::RECORD => ApiKeyStore::PREFIX . $tail];

            $this->assertNull($this->store()->get(), $tail);
            $this->assertSame(ApiKeyStore::UNREADABLE, $this->store()->status(), $tail);
        }
    }

    public function test_an_unreadable_key_gives_a_clear_error_and_sends_nothing(): void
    {
        FakeDb::$data = [self::RECORD => ApiKeyStore::PREFIX . 'not-base64'];
        Http::fake();

        $response = $this->controller()->search($this->request(['query' => 'abc']), new Server());

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(
            'The saved CurseForge API key cannot be read (the panel\'s APP_KEY may have changed). Ask an administrator to enter it again.',
            $this->body($response)['error']
        );
        Http::assertNothingSent();
    }

    public function test_no_key_still_gives_the_old_message(): void
    {
        FakeDb::$data = [];
        Http::fake();

        $response = $this->controller()->search($this->request(['query' => 'abc']), new Server());

        $this->assertSame('No CurseForge API key is configured. Ask an administrator to set one.', $this->body($response)['error']);
        Http::assertNothingSent();
    }

    // ---- removal ------------------------------------------------------------------------------------------------

    public function test_forget_deletes_the_record_whatever_its_state(): void
    {
        foreach (['encrypted', 'plaintext', 'unreadable'] as $state) {
            match ($state) {
                'encrypted' => $this->seedEncryptedKey('k'),
                'plaintext' => $this->seedPlaintextKey('k'),
                'unreadable' => FakeDb::$data = [self::RECORD => ApiKeyStore::PREFIX . 'x'],
            };

            $this->assertTrue($this->store()->forget(), $state);
            $this->assertSame([], FakeDb::$data, $state);
            $this->assertFalse($this->store()->forget(), $state);
        }
    }
}
