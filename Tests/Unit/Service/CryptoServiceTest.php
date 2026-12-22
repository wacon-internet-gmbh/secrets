<?php

declare(strict_types=1);

namespace WACON\Secrets\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;
use WACON\Secrets\Service\CryptoService;

final class CryptoServiceTest extends UnitTestCase
{
    private const SERVER_KEY = 'unit-test-server-key-0123456789';

    private CryptoService $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->subject = new CryptoService();
    }

    #[Test]
    public function generateSecretKeyReturnsRandom32ByteKeys(): void
    {
        $key = $this->subject->generateSecretKey();

        self::assertSame(32, strlen($key));
        self::assertNotSame($key, $this->subject->generateSecretKey());
    }

    #[Test]
    public function encryptedSecretCanBeDecryptedWithTheSameKey(): void
    {
        $key = $this->subject->generateSecretKey();
        $plaintext = "Passwort: Wäldchen+Ölfaß\nZeile 2 <script>";

        $stored = $this->subject->encryptSecret($plaintext, $key);

        self::assertStringStartsWith('v2:', $stored);
        self::assertStringNotContainsString('Passwort', $stored);
        self::assertSame($plaintext, $this->subject->decryptSecret($stored, $key));
    }

    #[Test]
    public function encryptSecretUsesRandomIv(): void
    {
        $key = $this->subject->generateSecretKey();

        self::assertNotSame(
            $this->subject->encryptSecret('same', $key),
            $this->subject->encryptSecret('same', $key)
        );
    }

    #[Test]
    public function decryptSecretReturnsNullForWrongKey(): void
    {
        $stored = $this->subject->encryptSecret('geheim', $this->subject->generateSecretKey());

        self::assertNull($this->subject->decryptSecret($stored, $this->subject->generateSecretKey()));
    }

    #[Test]
    public function decryptSecretReturnsNullForManipulatedCiphertext(): void
    {
        $key = $this->subject->generateSecretKey();
        $raw = base64_decode(substr($this->subject->encryptSecret('geheim', $key), 3), true);
        $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 1);

        self::assertNull($this->subject->decryptSecret('v2:' . base64_encode($raw), $key));
    }

    #[Test]
    public function decryptSecretReturnsNullForGarbage(): void
    {
        $key = $this->subject->generateSecretKey();

        self::assertNull($this->subject->decryptSecret('', $key));
        self::assertNull($this->subject->decryptSecret('v2:', $key));
        self::assertNull($this->subject->decryptSecret('v2:%%%', $key));
        self::assertNull($this->subject->decryptSecret('kein base64 !', $key));
    }

    #[Test]
    public function passphraseProtectedSecretNeedsCorrectPassphrase(): void
    {
        $subject = new CryptoService(1000);
        $key = $subject->generateSecretKey();

        $stored = $subject->encryptSecret('geheim', $key, 'Korrekt Pferd Batterie');

        self::assertStringStartsWith('v2p:', $stored);
        self::assertStringNotContainsString('Korrekt', $stored);
        self::assertSame('geheim', $subject->decryptSecret($stored, $key, 'Korrekt Pferd Batterie'));
        self::assertNull($subject->decryptSecret($stored, $key, 'korrekt pferd batterie'));
        self::assertNull($subject->decryptSecret($stored, $key));
        self::assertNull($subject->decryptSecret($stored, $subject->generateSecretKey(), 'Korrekt Pferd Batterie'));
    }

    #[Test]
    public function requiresPassphraseDistinguishesProtectedUnprotectedAndInvalid(): void
    {
        $subject = new CryptoService(1000);
        $key = $subject->generateSecretKey();

        self::assertTrue($subject->requiresPassphrase($subject->encryptSecret('x', $key, 'pw'), $key));
        self::assertFalse($subject->requiresPassphrase($subject->encryptSecret('x', $key), $key));
        self::assertFalse($subject->requiresPassphrase(self::legacyEncrypt('x', 'aB3$xQ'), 'aB3$xQ'));
        // Wrong link key: invalid, independent of any passphrase
        self::assertNull($subject->requiresPassphrase($subject->encryptSecret('x', $key, 'pw'), $subject->generateSecretKey()));
        self::assertNull($subject->requiresPassphrase($subject->encryptSecret('x', $key), $subject->generateSecretKey()));
        self::assertNull($subject->requiresPassphrase('v2p:kaputt', $key));
    }

    #[Test]
    public function unprotectedSecretIgnoresPassphrase(): void
    {
        $key = $this->subject->generateSecretKey();

        self::assertSame('geheim', $this->subject->decryptSecret($this->subject->encryptSecret('geheim', $key), $key, 'egal'));
    }

    #[Test]
    public function iterationsAreStoredWithTheSecret(): void
    {
        $key = $this->subject->generateSecretKey();
        $stored = (new CryptoService(1000))->encryptSecret('geheim', $key, 'pw');

        // A service configured with other iterations can still decrypt existing secrets
        self::assertSame('geheim', (new CryptoService(2000))->decryptSecret($stored, $key, 'pw'));
    }

    #[Test]
    public function defaultIterationsFollowOwaspRecommendation(): void
    {
        self::assertGreaterThanOrEqual(600000, CryptoService::DEFAULT_PASSPHRASE_ITERATIONS);
    }

    #[Test]
    public function invalidIterationsAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CryptoService(10);
    }

    #[Test]
    public function tokenRoundTripReturnsUidAndKey(): void
    {
        $key = $this->subject->generateSecretKey();

        $token = $this->subject->createToken(4711, $key, self::SERVER_KEY);

        self::assertStringStartsWith('v2.', $token);
        self::assertMatchesRegularExpression('/^v2\.[A-Za-z0-9_-]+$/', $token, 'Token must be URL safe');
        self::assertSame(
            ['uid' => 4711, 'key' => $key, 'legacy' => false],
            $this->subject->parseToken($token, self::SERVER_KEY)
        );
    }

    #[Test]
    public function parseTokenReturnsNullForOtherServerKey(): void
    {
        $token = $this->subject->createToken(1, $this->subject->generateSecretKey(), self::SERVER_KEY);

        self::assertNull($this->subject->parseToken($token, 'another-server-key-0123456789'));
    }

    #[Test]
    public function parseTokenReturnsNullForEveryManipulatedCharacter(): void
    {
        $token = $this->subject->createToken(12, $this->subject->generateSecretKey(), self::SERVER_KEY);

        // Includes the IV: in contrast to the legacy format the IV is authenticated, the uid cannot be changed.
        for ($i = 3; $i < strlen($token); $i++) {
            $manipulated = $token;
            $manipulated[$i] = $token[$i] === 'A' ? 'B' : 'A';
            $parsed = $this->subject->parseToken($manipulated, self::SERVER_KEY);
            self::assertTrue($parsed === null || $parsed['uid'] === 12, 'Manipulated token at position ' . $i . ' was accepted');
        }
    }

    public static function invalidTokenDataProvider(): array
    {
        return [
            'empty' => [''],
            'only prefix' => ['v2.'],
            'invalid characters' => ['v2.abc+/='],
            'too short' => ['v2.AAAA'],
            'random text' => ['hello world'],
            'zero' => ['0'],
        ];
    }

    #[Test]
    #[DataProvider('invalidTokenDataProvider')]
    public function parseTokenReturnsNullForInvalidTokens(string $token): void
    {
        self::assertNull($this->subject->parseToken($token, self::SERVER_KEY));
    }

    #[Test]
    public function legacyTokenAndSecretCanStillBeDecrypted(): void
    {
        $legacyKey = 'aB3$xQ';
        $storedSecret = self::legacyEncrypt('alter Text', $legacyKey);
        $token = self::legacyEncrypt('7+' . $legacyKey, self::SERVER_KEY);

        $parsed = $this->subject->parseToken($token, self::SERVER_KEY);

        self::assertSame(['uid' => 7, 'key' => $legacyKey, 'legacy' => true], $parsed);
        self::assertSame('alter Text', $this->subject->decryptSecret($storedSecret, $parsed['key']));
    }

    #[Test]
    public function legacyTokenWithWrongHmacIsRejected(): void
    {
        $token = self::legacyEncrypt('7+aB3$xQ', 'another-server-key-0123456789');

        self::assertNull($this->subject->parseToken($token, self::SERVER_KEY));
    }

    #[Test]
    public function legacyTokenWithInvalidPayloadIsRejected(): void
    {
        self::assertNull($this->subject->parseToken(self::legacyEncrypt('no-separator', self::SERVER_KEY), self::SERVER_KEY));
        self::assertNull($this->subject->parseToken(self::legacyEncrypt('abc+key', self::SERVER_KEY), self::SERVER_KEY));
        self::assertNull($this->subject->parseToken(self::legacyEncrypt('7+', self::SERVER_KEY), self::SERVER_KEY));
    }

    public static function serverKeyDataProvider(): array
    {
        return [
            'null' => [null, false],
            'empty' => ['', false],
            'whitespace' => ['    ', false],
            'fallback default' => ['default', false],
            'formerly shipped default key' => ['QGWVZYJJCrnm2JM4bNhX', false],
            'formerly shipped default key with spaces' => [' QGWVZYJJCrnm2JM4bNhX ', false],
            'too short' => ['abcdefghijklmno', false],
            '16 characters' => ['abcdefghijklmnop', true],
            'long random key' => [self::SERVER_KEY, true],
        ];
    }

    #[Test]
    #[DataProvider('serverKeyDataProvider')]
    public function isUsableServerKeyRejectsInsecureKeys(?string $key, bool $expected): void
    {
        self::assertSame($expected, CryptoService::isUsableServerKey($key));
    }

    /**
     * Same format as Resources/Public/JavaScript/E2E.js creates in the browser
     */
    public static function clientEncrypt(string $plaintext, string $browserKey, string $passphrase = '', int $iterations = 1000): string
    {
        $data = $plaintext;
        $header = chr(1) . chr($passphrase === '' ? 0 : 1);
        if ($passphrase !== '') {
            $salt = random_bytes(16);
            $header .= pack('N', $iterations) . $salt;
            $innerKey = hash_pbkdf2('sha256', $passphrase, $salt, $iterations, 32, true);
            $innerIv = random_bytes(12);
            $tag = '';
            $data = $innerIv . openssl_encrypt($data, 'aes-256-gcm', $innerKey, OPENSSL_RAW_DATA, $innerIv, $tag, '', 16) . $tag;
        }
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($data, 'aes-256-gcm', $browserKey, OPENSSL_RAW_DATA, $iv, $tag, $header, 16);
        return 'e2e1.' . rtrim(strtr(base64_encode($header . $iv . $ciphertext . $tag), '+/', '-_'), '=');
    }

    /**
     * Counterpart for tests: decrypts a browser payload like E2E.js does
     */
    public static function clientDecrypt(string $payload, string $browserKey, string $passphrase = ''): ?string
    {
        $raw = base64_decode(strtr(substr($payload, 5), '-_', '+/'));
        $flags = ord($raw[1]);
        $headerLength = ($flags & 1) ? 22 : 2;
        $header = substr($raw, 0, $headerLength);
        $iv = substr($raw, $headerLength, 12);
        $body = substr($raw, $headerLength + 12);
        $data = openssl_decrypt(substr($body, 0, -16), 'aes-256-gcm', $browserKey, OPENSSL_RAW_DATA, $iv, substr($body, -16), $header);
        if ($data === false) {
            return null;
        }
        if ($flags & 1) {
            $iterations = unpack('N', substr($header, 2, 4))[1];
            $innerKey = hash_pbkdf2('sha256', $passphrase, substr($header, 6, 16), $iterations, 32, true);
            $data = openssl_decrypt(substr($data, 12, -16), 'aes-256-gcm', $innerKey, OPENSSL_RAW_DATA, substr($data, 0, 12), substr($data, -16));
        }
        return $data === false ? null : $data;
    }

    #[Test]
    public function clientPayloadIsWrappedAndReturnedUnchanged(): void
    {
        $key = $this->subject->generateSecretKey();
        $payload = self::clientEncrypt('geheim', random_bytes(32));

        $stored = $this->subject->wrapClientPayload($payload, $key);

        self::assertStringStartsWith('v2e:', $stored);
        self::assertTrue($this->subject->isClientEncrypted($stored));
        self::assertFalse($this->subject->isClientEncrypted($this->subject->encryptSecret('x', $key)));
        self::assertFalse($this->subject->requiresPassphrase($stored, $key));
        self::assertSame($payload, $this->subject->decryptSecret($stored, $key));
        self::assertNull($this->subject->decryptSecret($stored, $this->subject->generateSecretKey()));
    }

    #[Test]
    public function clientPayloadRoundTrip(): void
    {
        $browserKey = random_bytes(32);

        self::assertSame('Grüße', self::clientDecrypt(self::clientEncrypt('Grüße', $browserKey), $browserKey));
        self::assertSame('Grüße', self::clientDecrypt(self::clientEncrypt('Grüße', $browserKey, 'pw'), $browserKey, 'pw'));
        self::assertNull(self::clientDecrypt(self::clientEncrypt('Grüße', $browserKey, 'pw'), $browserKey, 'falsch'));
    }

    public static function clientPayloadDataProvider(): array
    {
        $key = random_bytes(32);
        return [
            'valid' => [self::clientEncrypt('x', $key), true, false],
            'valid with passphrase' => [self::clientEncrypt('x', $key, 'pw'), true, true],
            'plaintext' => ['Mein Passwort', false, false],
            'prefix only' => ['e2e1.', false, false],
            'invalid characters' => ['e2e1.abc+/=', false, false],
            'too short' => ['e2e1.AQA', false, false],
            'wrong version' => ['e2e1.' . rtrim(strtr(base64_encode(chr(2) . chr(0) . random_bytes(40)), '+/', '-_'), '='), false, false],
            'unknown flag' => ['e2e1.' . rtrim(strtr(base64_encode(chr(1) . chr(2) . random_bytes(40)), '+/', '-_'), '='), false, false],
            'passphrase flag without salt' => ['e2e1.' . rtrim(strtr(base64_encode(chr(1) . chr(1) . random_bytes(30)), '+/', '-_'), '='), false, false],
            'too long' => ['e2e1.' . str_repeat('A', CryptoService::CLIENT_PAYLOAD_MAX_LENGTH), false, false],
        ];
    }

    #[Test]
    #[DataProvider('clientPayloadDataProvider')]
    public function clientPayloadIsValidatedStructurally(string $payload, bool $valid, bool $passphrase): void
    {
        self::assertSame($valid, CryptoService::isValidClientPayload($payload));
        self::assertSame($passphrase, CryptoService::clientPayloadHasPassphrase($payload));
    }

    #[Test]
    public function wrapClientPayloadRejectsPlaintext(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->subject->wrapClientPayload('Mein Passwort', $this->subject->generateSecretKey());
    }

    #[Test]
    public function maximumPlaintextFitsIntoClientPayloadLimit(): void
    {
        $payload = self::clientEncrypt(str_repeat('😀', \WACON\Secrets\Domain\Validator\SecretsValidator::MAX_LENGTH), random_bytes(32), 'pw');

        self::assertTrue(CryptoService::isValidClientPayload($payload));
    }

    /**
     * Format of extension versions <= 3.0 (AES-128-CBC, HMAC over the ciphertext)
     */
    public static function legacyEncrypt(string $plaintext, string $key): string
    {
        $iv = random_bytes(16);
        $ciphertext = openssl_encrypt($plaintext, 'AES-128-CBC', $key, OPENSSL_RAW_DATA, $iv);
        return base64_encode($iv . hash_hmac('sha256', $ciphertext, $key, true) . $ciphertext);
    }
}
