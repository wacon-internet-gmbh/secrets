<?php

declare(strict_types=1);

namespace WACON\Secrets\Service;

/**
 * This file is part of the "Secrets" Extension for TYPO3 CMS.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 *
 * (c) 2024 Kerstin Schmitt <info@wacon.de>, WACON Internet GmbH
 */

/**
 * Encryption of secrets and one-time link tokens.
 *
 * Format v2 (current):
 *  - stored secret: "v2:" . base64(iv . tag . ciphertext), AES-256-GCM with a random 32 byte per-secret key
 *  - link token:    "v2." . base64url(iv . tag . ciphertext) of "<uid>:<base64url(per-secret key)>",
 *                   AES-256-GCM with a key derived (HKDF) from the configured secret key
 *
 *  - stored secret with passphrase: "v2p:" . base64(AES-256-GCM with the per-secret key of
 *                   iterations(4 bytes) . salt(16 bytes) . AES-256-GCM(PBKDF2-SHA256(passphrase), plaintext))
 *                   The passphrase itself is never stored, it is only used to derive the inner key.
 *                   The outer layer allows checking the link independently of the passphrase.
 *
 *  - client-side encrypted secret (end-to-end): "v2e:" . base64(AES-256-GCM with the per-secret key of the
 *                   payload created in the browser). The server never sees the plaintext nor the browser key,
 *                   which is only part of the URL fragment (#...). See Resources/Public/JavaScript/E2E.js
 *
 *                   Browser payload: "e2e1." . base64url(header . iv(12) . ciphertext+tag)
 *                   header = version(1) . flags(1) [. iterations(4) . salt(16) if flag 1 = passphrase]
 *
 * Format v1 (legacy, read-only): AES-128-CBC + HMAC-SHA256, kept so that links created
 * before the update keep working until they expire.
 */
final class CryptoService
{
    private const CIPHER = 'aes-256-gcm';
    private const IV_LENGTH = 12;
    private const TAG_LENGTH = 16;
    private const TOKEN_PREFIX = 'v2.';
    private const SECRET_PREFIX = 'v2:';
    private const SECRET_PASSPHRASE_PREFIX = 'v2p:';
    private const SECRET_CLIENT_PREFIX = 'v2e:';
    public const CLIENT_PAYLOAD_PREFIX = 'e2e1.';
    public const CLIENT_PAYLOAD_MAX_LENGTH = 60000;
    private const CLIENT_FLAG_PASSPHRASE = 1;
    private const SALT_LENGTH = 16;
    private const MIN_ITERATIONS = 1000;
    private const MAX_ITERATIONS = 10000000;

    /**
     * PBKDF2-SHA256 iterations for new passphrase protected secrets (OWASP recommendation).
     * Stored with each secret, so changing it does not break existing secrets.
     */
    public const DEFAULT_PASSPHRASE_ITERATIONS = 600000;

    private const LEGACY_CIPHER = 'AES-128-CBC';
    private const LEGACY_HMAC_LENGTH = 32;

    /**
     * Keys that were shipped as defaults and are therefore publicly known.
     */
    private const INSECURE_KEYS = ['', 'default', 'QGWVZYJJCrnm2JM4bNhX'];

    public function __construct(
        private readonly int $passphraseIterations = self::DEFAULT_PASSPHRASE_ITERATIONS,
    ) {
        if ($passphraseIterations < self::MIN_ITERATIONS || $passphraseIterations > self::MAX_ITERATIONS) {
            throw new \InvalidArgumentException('Invalid number of PBKDF2 iterations', 1760620001);
        }
    }

    public static function isUsableServerKey(?string $serverKey): bool
    {
        return $serverKey !== null
            && !in_array(trim($serverKey), self::INSECURE_KEYS, true)
            && strlen(trim($serverKey)) >= 16;
    }

    public function generateSecretKey(): string
    {
        return random_bytes(32);
    }

    /**
     * @param string $passphrase optional, empty string = no passphrase
     */
    public function encryptSecret(string $plaintext, string $secretKey, string $passphrase = ''): string
    {
        if ($passphrase === '') {
            return self::SECRET_PREFIX . base64_encode($this->encrypt($plaintext, $secretKey));
        }
        $salt = random_bytes(self::SALT_LENGTH);
        $inner = $this->encrypt($plaintext, $this->derivePassphraseKey($passphrase, $salt, $this->passphraseIterations));
        $payload = pack('N', $this->passphraseIterations) . $salt . $inner;
        return self::SECRET_PASSPHRASE_PREFIX . base64_encode($this->encrypt($payload, $secretKey));
    }

    /**
     * Stores a payload that was encrypted in the browser. It is only wrapped with the per-secret key,
     * so the database alone is not sufficient to get the (still encrypted) payload.
     */
    public function wrapClientPayload(string $payload, string $secretKey): string
    {
        if (!self::isValidClientPayload($payload)) {
            throw new \InvalidArgumentException('Invalid client payload', 1760630001);
        }
        return self::SECRET_CLIENT_PREFIX . base64_encode($this->encrypt($payload, $secretKey));
    }

    public function isClientEncrypted(string $stored): bool
    {
        return str_starts_with($stored, self::SECRET_CLIENT_PREFIX);
    }

    /**
     * Structural check of a payload encrypted in the browser (the content cannot be checked by design)
     */
    public static function isValidClientPayload(string $payload): bool
    {
        if (!str_starts_with($payload, self::CLIENT_PAYLOAD_PREFIX)
            || strlen($payload) > self::CLIENT_PAYLOAD_MAX_LENGTH
            || preg_match('/^e2e1\.[A-Za-z0-9_-]+$/', $payload) !== 1
        ) {
            return false;
        }
        $raw = base64_decode(strtr(substr($payload, strlen(self::CLIENT_PAYLOAD_PREFIX)), '-_', '+/'), true);
        if ($raw === false || strlen($raw) < 2 || ord($raw[0]) !== 1) {
            return false;
        }
        $flags = ord($raw[1]);
        if (($flags & ~self::CLIENT_FLAG_PASSPHRASE) !== 0) {
            return false;
        }
        $minimum = 2 + self::IV_LENGTH + self::TAG_LENGTH;
        if ($flags & self::CLIENT_FLAG_PASSPHRASE) {
            // iterations + salt + inner layer (iv + tag)
            $minimum += 4 + self::SALT_LENGTH + self::IV_LENGTH + self::TAG_LENGTH;
        }
        return strlen($raw) >= $minimum;
    }

    public static function clientPayloadHasPassphrase(string $payload): bool
    {
        if (!self::isValidClientPayload($payload)) {
            return false;
        }
        $raw = (string)base64_decode(strtr(substr($payload, strlen(self::CLIENT_PAYLOAD_PREFIX)), '-_', '+/'), true);
        return (ord($raw[1]) & self::CLIENT_FLAG_PASSPHRASE) !== 0;
    }

    /**
     * @return bool|null null if the stored value cannot be opened with the key of the link
     */
    public function requiresPassphrase(string $stored, string $secretKey): ?bool
    {
        if (str_starts_with($stored, self::SECRET_PASSPHRASE_PREFIX)) {
            return $this->openPassphrasePayload($stored, $secretKey) === null ? null : true;
        }
        return $this->decryptSecret($stored, $secretKey) === null ? null : false;
    }

    public function createToken(int $uid, string $secretKey, string $serverKey): string
    {
        $payload = $uid . ':' . $this->base64UrlEncode($secretKey);
        return self::TOKEN_PREFIX . $this->base64UrlEncode($this->encrypt($payload, $this->deriveTokenKey($serverKey)));
    }

    /**
     * @return array{uid: int, key: string, legacy: bool}|null
     */
    public function parseToken(string $token, string $serverKey): ?array
    {
        if ($token === '') {
            return null;
        }
        if (str_starts_with($token, self::TOKEN_PREFIX)) {
            $raw = $this->base64UrlDecode(substr($token, strlen(self::TOKEN_PREFIX)));
            $payload = $raw === null ? null : $this->decrypt($raw, $this->deriveTokenKey($serverKey));
            if ($payload === null) {
                return null;
            }
            $parts = explode(':', $payload, 2);
            $key = count($parts) === 2 ? $this->base64UrlDecode($parts[1]) : null;
            if ($key === null || strlen($key) !== 32 || !ctype_digit($parts[0])) {
                return null;
            }
            return ['uid' => (int)$parts[0], 'key' => $key, 'legacy' => false];
        }

        $payload = $this->legacyDecrypt($token, $serverKey);
        if ($payload === null) {
            return null;
        }
        $parts = explode('+', $payload, 2);
        if (count($parts) !== 2 || !ctype_digit($parts[0]) || $parts[1] === '') {
            return null;
        }
        return ['uid' => (int)$parts[0], 'key' => $parts[1], 'legacy' => true];
    }

    /**
     * Returns the plaintext or null if the stored value cannot be decrypted with the given key
     * (and passphrase, for passphrase protected secrets).
     */
    public function decryptSecret(string $stored, string $secretKey, string $passphrase = ''): ?string
    {
        if (str_starts_with($stored, self::SECRET_PASSPHRASE_PREFIX)) {
            $payload = $this->openPassphrasePayload($stored, $secretKey);
            if ($payload === null || $passphrase === '') {
                return null;
            }
            return $this->decrypt(
                $payload['inner'],
                $this->derivePassphraseKey($passphrase, $payload['salt'], $payload['iterations'])
            );
        }
        if (str_starts_with($stored, self::SECRET_CLIENT_PREFIX)) {
            // Returns the browser payload (still encrypted), never plaintext
            $raw = base64_decode(substr($stored, strlen(self::SECRET_CLIENT_PREFIX)), true);
            return $raw === false ? null : $this->decrypt($raw, $secretKey);
        }
        if (str_starts_with($stored, self::SECRET_PREFIX)) {
            $raw = base64_decode(substr($stored, strlen(self::SECRET_PREFIX)), true);
            return $raw === false ? null : $this->decrypt($raw, $secretKey);
        }
        return $this->legacyDecrypt($stored, $secretKey);
    }

    /**
     * @return array{iterations: int, salt: string, inner: string}|null
     */
    private function openPassphrasePayload(string $stored, string $secretKey): ?array
    {
        $raw = base64_decode(substr($stored, strlen(self::SECRET_PASSPHRASE_PREFIX)), true);
        $payload = $raw === false ? null : $this->decrypt($raw, $secretKey);
        if ($payload === null || strlen($payload) < 4 + self::SALT_LENGTH + self::IV_LENGTH + self::TAG_LENGTH) {
            return null;
        }
        $iterations = unpack('N', substr($payload, 0, 4))[1];
        if ($iterations < self::MIN_ITERATIONS || $iterations > self::MAX_ITERATIONS) {
            return null;
        }
        return [
            'iterations' => $iterations,
            'salt' => substr($payload, 4, self::SALT_LENGTH),
            'inner' => substr($payload, 4 + self::SALT_LENGTH),
        ];
    }

    private function derivePassphraseKey(string $passphrase, string $salt, int $iterations): string
    {
        return hash_pbkdf2('sha256', $passphrase, $salt, $iterations, 32, true);
    }

    private function encrypt(string $plaintext, string $key): string
    {
        $iv = random_bytes(self::IV_LENGTH);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_LENGTH);
        if ($ciphertext === false) {
            throw new \RuntimeException('Encryption failed', 1760600001);
        }
        return $iv . $tag . $ciphertext;
    }

    private function decrypt(string $raw, string $key): ?string
    {
        if (strlen($raw) < self::IV_LENGTH + self::TAG_LENGTH) {
            return null;
        }
        $iv = substr($raw, 0, self::IV_LENGTH);
        $tag = substr($raw, self::IV_LENGTH, self::TAG_LENGTH);
        $ciphertext = substr($raw, self::IV_LENGTH + self::TAG_LENGTH);
        $plaintext = openssl_decrypt($ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag);
        return $plaintext === false ? null : $plaintext;
    }

    /**
     * Legacy v1 format: base64(iv . hmac . ciphertext), AES-128-CBC.
     */
    private function legacyDecrypt(string $encoded, string $key): ?string
    {
        $raw = base64_decode($encoded, true);
        $ivLength = openssl_cipher_iv_length(self::LEGACY_CIPHER);
        if ($raw === false || strlen($raw) <= $ivLength + self::LEGACY_HMAC_LENGTH) {
            return null;
        }
        $iv = substr($raw, 0, $ivLength);
        $hmac = substr($raw, $ivLength, self::LEGACY_HMAC_LENGTH);
        $ciphertext = substr($raw, $ivLength + self::LEGACY_HMAC_LENGTH);
        if (!hash_equals($hmac, hash_hmac('sha256', $ciphertext, $key, true))) {
            return null;
        }
        $plaintext = openssl_decrypt($ciphertext, self::LEGACY_CIPHER, $key, OPENSSL_RAW_DATA, $iv);
        return $plaintext === false ? null : $plaintext;
    }

    private function deriveTokenKey(string $serverKey): string
    {
        return hash_hkdf('sha256', $serverKey, 32, 'tx_secrets link token v2');
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $data): ?string
    {
        if ($data === '' || preg_match('/[^A-Za-z0-9_-]/', $data)) {
            return null;
        }
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);
        return $decoded === false ? null : $decoded;
    }
}
