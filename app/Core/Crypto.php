<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Field-level encryption for PII: AES-256-GCM with a random 96-bit IV per value, and a
 * keyring so the key can be rotated (POTVMS.md §5.15 "Encryption key backup and rotation
 * procedure", bin/rotate-keys.php).
 *
 * Stored formats:
 *   "v2:<kid>:" . base64(iv[12] . tag[16] . ciphertext)   written by encrypt()
 *   "v1:" . base64(iv[12] . tag[16] . ciphertext)          written before the keyring existed
 *
 * <kid> is the key id: the first 8 hex characters of sha256(raw key). It names the key a value
 * needs without revealing it, and it is authenticated as GCM additional data, so it cannot be
 * swapped. decrypt() picks the key by kid; a v1 value carries no kid, so the current key is
 * tried first and then every previous key. v1 stays decryptable for as long as its key is in the
 * keyring. The IV and tag travel with the ciphertext, so each value decrypts on its own and any
 * tampering fails authentication.
 *
 * The current key (APP_KEY) encrypts; previous keys (APP_PREVIOUS_KEYS) only decrypt. Keys come
 * from config/env.php, never the repository.
 */
final class Crypto
{
    private const CIPHER = 'aes-256-gcm';
    private const VERSION = 'v2';
    private const LEGACY_VERSION = 'v1';
    private const IV_LENGTH = 12;
    private const TAG_LENGTH = 16;
    private const KEY_LENGTH = 32;
    private const KEY_ID_LENGTH = 8;

    private readonly string $key;

    private readonly string $keyId;

    /** @var array<string, list<string>> key id => raw keys with that id (current key first) */
    private readonly array $keyring;

    /** @var list<string> every raw key, current first: the order v1 values are tried in */
    private readonly array $keys;

    /**
     * @param string $key raw 32-byte key that encrypts (APP_KEY)
     * @param list<string> $previousKeys raw 32-byte retired keys that only decrypt (APP_PREVIOUS_KEYS)
     */
    public function __construct(string $key, array $previousKeys = [])
    {
        $keys = [];
        foreach ([$key, ...$previousKeys] as $candidate) {
            if (!is_string($candidate) || strlen($candidate) !== self::KEY_LENGTH) {
                throw new \InvalidArgumentException('Encryption key must be exactly 32 bytes.');
            }
            if (!in_array($candidate, $keys, true)) {
                $keys[] = $candidate;
            }
        }
        $keyring = [];
        foreach ($keys as $candidate) {
            $keyring[self::keyIdFor($candidate)][] = $candidate;
        }
        $this->key = $key;
        $this->keyId = self::keyIdFor($key);
        $this->keys = $keys;
        $this->keyring = $keyring;
    }

    /**
     * Build from a config value of the form "base64:<44 chars>" (no previous keys).
     */
    public static function fromConfigKey(string $configKey): self
    {
        return new self(self::decodeConfigKey($configKey));
    }

    /**
     * Build the keyring from config values: APP_KEY and the list APP_PREVIOUS_KEYS.
     *
     * @param array<mixed> $previous "base64:..." strings
     */
    public static function fromConfig(string $current, array $previous = []): self
    {
        $raw = [];
        foreach ($previous as $configKey) {
            if (!is_string($configKey)) {
                throw new \InvalidArgumentException('APP_PREVIOUS_KEYS must be a list of base64:... strings.');
            }
            $raw[] = self::decodeConfigKey($configKey);
        }

        return new self(self::decodeConfigKey($current), $raw);
    }

    /**
     * Raw key bytes of a config value of the form "base64:<44 chars>".
     */
    public static function decodeConfigKey(string $configKey): string
    {
        if (!str_starts_with($configKey, 'base64:')) {
            throw new \InvalidArgumentException('APP_KEY must be of the form base64:...');
        }
        $raw = base64_decode(substr($configKey, 7), true);
        if ($raw === false) {
            throw new \InvalidArgumentException('APP_KEY is not valid base64.');
        }
        if (strlen($raw) !== self::KEY_LENGTH) {
            throw new \InvalidArgumentException('Encryption key must be exactly 32 bytes.');
        }

        return $raw;
    }

    /**
     * A fresh random key in config form ("base64:..."), as bin/generate-keys.php writes it.
     */
    public static function generateConfigKey(): string
    {
        return 'base64:' . base64_encode(random_bytes(self::KEY_LENGTH));
    }

    /**
     * Key id of a raw key: the first 8 hex characters of its SHA-256. Safe to print and log.
     */
    public static function keyIdFor(string $rawKey): string
    {
        return substr(hash('sha256', $rawKey), 0, self::KEY_ID_LENGTH);
    }

    /**
     * Key id of the current (encrypting) key.
     */
    public function keyId(): string
    {
        return $this->keyId;
    }

    /**
     * Key ids of every key in the keyring, current first.
     *
     * @return list<string>
     */
    public function keyIds(): array
    {
        return array_keys($this->keyring);
    }

    /**
     * The prefix every value encrypted with the current key starts with: "v2:<kid>:".
     */
    public function currentPrefix(): string
    {
        return self::VERSION . ':' . $this->keyId . ':';
    }

    /**
     * Whether a stored value is already encrypted with the current key in the current format.
     */
    public function isCurrent(string $payload): bool
    {
        return str_starts_with($payload, $this->currentPrefix());
    }

    /**
     * Encrypt a plaintext value with the current key. The same input yields a different
     * ciphertext every call.
     */
    public function encrypt(string $plaintext): string
    {
        $header = self::VERSION . ':' . $this->keyId;
        $iv = random_bytes(self::IV_LENGTH);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $iv, $tag, $header, self::TAG_LENGTH);
        if ($ciphertext === false) {
            throw new \RuntimeException('Encryption failed.');
        }

        return $header . ':' . base64_encode($iv . $tag . $ciphertext);
    }

    /**
     * Decrypt a value produced by encrypt() with any key in the keyring. Throws if it was
     * tampered with, names a key id that is not in the keyring, or no key opens it.
     */
    public function decrypt(string $payload): string
    {
        $parts = explode(':', $payload, 3);
        if ($parts[0] === self::VERSION && count($parts) === 3) {
            [, $keyId, $encoded] = $parts;
            if (!preg_match('/^[0-9a-f]{8}$/', $keyId)) {
                throw new \RuntimeException('Malformed ciphertext.');
            }
            if (!isset($this->keyring[$keyId])) {
                throw new \RuntimeException('Unknown encryption key id ' . $keyId
                    . ': the key that encrypted this value is in neither APP_KEY nor APP_PREVIOUS_KEYS.');
            }

            return $this->open($encoded, $this->keyring[$keyId], self::VERSION . ':' . $keyId);
        }
        if ($parts[0] === self::LEGACY_VERSION && count($parts) === 2) {
            return $this->open($parts[1], $this->keys, '');
        }

        throw new \RuntimeException('Unsupported ciphertext version.');
    }

    /**
     * Encrypt, passing null through (for optional columns).
     */
    public function encryptNullable(?string $plaintext): ?string
    {
        return $plaintext === null ? null : $this->encrypt($plaintext);
    }

    /**
     * Decrypt, passing null through (for optional columns).
     */
    public function decryptNullable(?string $payload): ?string
    {
        return $payload === null ? null : $this->decrypt($payload);
    }

    /**
     * @param list<string> $candidates raw keys to try, in order
     */
    private function open(string $encoded, array $candidates, string $additionalData): string
    {
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) < self::IV_LENGTH + self::TAG_LENGTH) {
            throw new \RuntimeException('Malformed ciphertext.');
        }
        $iv = substr($raw, 0, self::IV_LENGTH);
        $tag = substr($raw, self::IV_LENGTH, self::TAG_LENGTH);
        $ciphertext = substr($raw, self::IV_LENGTH + self::TAG_LENGTH);
        foreach ($candidates as $key) {
            $plaintext = openssl_decrypt($ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, $additionalData);
            if ($plaintext !== false) {
                return $plaintext;
            }
        }

        throw new \RuntimeException('Decryption failed: wrong key or tampered data.');
    }
}
