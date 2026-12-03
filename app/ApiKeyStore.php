<?php

namespace Pterodactyl\BlueprintFramework\Extensions\modpackinstaller;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\Admin\BlueprintAdminLibrary;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\Client\BlueprintClientLibrary;

/**
 * The only place that reads or writes the CurseForge API key.
 *
 * The key is stored encrypted with Laravel's encrypter (AES-256-CBC with a MAC, keyed by the panel's APP_KEY), as
 * "enc:v1:" followed by the ciphertext, in Blueprint's settings record modpackinstaller::api_key. Versions before
 * this class stored the key as plain text; such a value is still accepted and is encrypted in place the first time it
 * is read, so no plaintext copy stays in the settings table.
 *
 * A stored value that cannot be decrypted (most likely because the panel's APP_KEY changed) counts as no usable key:
 * the admin has to enter the key again. It is never sent anywhere.
 */
final class ApiKeyStore
{
    public const TABLE = 'modpackinstaller';
    public const RECORD = 'api_key';
    public const PREFIX = 'enc:v1:';

    public const NONE = 'none';
    public const OK = 'ok';
    public const UNREADABLE = 'unreadable';

    public function __construct(private BlueprintAdminLibrary|BlueprintClientLibrary $db)
    {
    }

    public function save(string $key): void
    {
        $this->db->dbSet(self::TABLE, self::RECORD, self::PREFIX . Crypt::encryptString($key));
    }

    /** Delete the stored key. Returns whether there was one. */
    public function forget(): bool
    {
        return $this->db->dbForget(self::TABLE, self::RECORD);
    }

    /**
     * The key, or null when none is saved or the saved one cannot be decrypted. A plaintext value from an older
     * version is encrypted in place before it is returned.
     */
    public function get(): ?string
    {
        $stored = $this->stored();
        if ($stored === null) {
            return null;
        }

        if (str_starts_with($stored, self::PREFIX)) {
            try {
                $key = Crypt::decryptString(substr($stored, strlen(self::PREFIX)));
            } catch (DecryptException $e) {
                return null;
            }

            return $key !== '' ? $key : null;
        }

        // Saved by a version that stored the key as plain text: replace it with the encrypted form, then use it.
        $this->save($stored);

        return $stored;
    }

    /** NONE, OK or UNREADABLE (saved, but cannot be decrypted). Like get(), migrates a plaintext value. */
    public function status(): string
    {
        if ($this->stored() === null) {
            return self::NONE;
        }

        return $this->get() !== null ? self::OK : self::UNREADABLE;
    }

    private function stored(): ?string
    {
        $value = $this->db->dbGet(self::TABLE, self::RECORD);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
