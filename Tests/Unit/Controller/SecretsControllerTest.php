<?php

declare(strict_types=1);

namespace WACON\Secrets\Tests\Unit\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Http\PropagateResponseException;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\ResponseFactory;
use TYPO3\CMS\Core\View\ViewInterface;
use TYPO3\CMS\Extbase\Http\ForwardResponse;
use TYPO3\CMS\Extbase\Mvc\Controller\Arguments;
use TYPO3\CMS\Extbase\Mvc\RequestInterface;
use TYPO3\CMS\Extbase\Mvc\Web\Routing\UriBuilder;
use TYPO3\CMS\Extbase\Persistence\PersistenceManagerInterface;
use TYPO3\CMS\Extbase\Validation\Validator\ConjunctionValidator;
use TYPO3\CMS\Extbase\Validation\Validator\StringLengthValidator;
use TYPO3\CMS\Extbase\Validation\ValidatorResolver;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;
use WACON\Secrets\Controller\SecretsController;
use WACON\Secrets\Domain\Model\Secrets;
use WACON\Secrets\Domain\Repository\SecretsRepository;
use WACON\Secrets\Domain\Validator\SecretsValidator;
use WACON\Secrets\Service\CryptoService;
use WACON\Secrets\Tests\Unit\Service\CryptoServiceTest;

final class SecretsControllerTest extends UnitTestCase
{
    private const SERVER_KEY = 'unit-test-server-key-0123456789';

    private SecretsRepository&MockObject $repository;
    private PersistenceManagerInterface&MockObject $persistenceManager;
    private CryptoService $crypto;
    private SecretsController&MockObject $subject;

    /**
     * @var array<string, mixed> values assigned to the view
     */
    private array $assigned = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = $this->createMock(SecretsRepository::class);
        $this->persistenceManager = $this->createMock(PersistenceManagerInterface::class);
        $this->crypto = new CryptoService(1000);

        $this->subject = $this->getMockBuilder(SecretsController::class)
            ->setConstructorArgs([$this->repository, $this->persistenceManager, $this->crypto])
            ->onlyMethods(['htmlResponse'])
            ->getMock();
        $this->subject->method('htmlResponse')->willReturn(new Response());
        $this->subject->injectResponseFactory(new ResponseFactory());

        $view = $this->createMock(ViewInterface::class);
        $view->method('assign')->willReturnCallback(function (string $key, mixed $value) use ($view) {
            $this->assigned[$key] = $value;
            return $view;
        });
        $view->method('assignMultiple')->willReturnCallback(function (array $values) use ($view) {
            $this->assigned = array_merge($this->assigned, $values);
            return $view;
        });
        $this->setProperty('view', $view);
        $this->setSettings(self::SERVER_KEY);
        $this->setRequest([]);
    }

    // ---------------------------------------------------------------- show

    #[Test]
    public function showActionViaGetOnlyForwardsToConfirmationPage(): void
    {
        [$token] = $this->storeSecret(42, 'Mein Passwort');
        $this->setRequest(['secretid' => $token], ['secretid' => $token], 'GET');
        $this->repository->expects(self::never())->method('deletePermanently');

        $response = $this->subject->showAction();

        self::assertInstanceOf(ForwardResponse::class, $response);
        self::assertSame('ask', $response->getActionName());
        self::assertArrayNotHasKey('plaintext', $this->assigned);
    }

    #[Test]
    public function showActionIgnoresTokenInQueryString(): void
    {
        [$token] = $this->storeSecret(42, 'Mein Passwort');
        $this->setRequest(['secretid' => $token], [], 'POST');
        $this->repository->expects(self::never())->method('deletePermanently');

        $this->subject->showAction();

        self::assertSame('1', $this->assigned['failed'] ?? null);
    }

    #[Test]
    public function showActionRevealsSecretAndDeletesItPermanently(): void
    {
        [$token] = $this->storeSecret(42, 'Mein Passwort');
        $this->setRequest([], ['secretid' => $token], 'POST');
        $this->repository->expects(self::once())->method('deletePermanently')->with(42)->willReturn(true);

        $this->subject->showAction();

        self::assertSame('Mein Passwort', $this->assigned['plaintext'] ?? null);
        self::assertArrayNotHasKey('failed', $this->assigned);
    }

    #[Test]
    public function showActionWithoutParameterFailsWithoutError(): void
    {
        $this->setRequest([], [], 'POST');
        $this->repository->expects(self::never())->method('findByUid');
        $this->repository->expects(self::never())->method('deletePermanently');

        $this->subject->showAction();

        self::assertSame('1', $this->assigned['failed'] ?? null);
    }

    #[Test]
    public function showActionWithArrayParameterFailsWithoutError(): void
    {
        $this->setRequest([], ['secretid' => ['x']], 'POST');
        $this->repository->expects(self::never())->method('deletePermanently');

        $this->subject->showAction();

        self::assertSame('1', $this->assigned['failed'] ?? null);
    }

    #[Test]
    public function showActionDoesNotDeleteSecretIfDecryptionFails(): void
    {
        // Token points to uid 42, but the stored record was encrypted with another key
        // (e.g. a manipulated link pointing to someone else's secret).
        $token = $this->crypto->createToken(42, $this->crypto->generateSecretKey(), self::SERVER_KEY);
        $this->repository->method('findByUid')->with(42)->willReturn(
            $this->createSecret(42, $this->crypto->encryptSecret('fremd', $this->crypto->generateSecretKey()))
        );
        $this->setRequest([], ['secretid' => $token], 'POST');
        $this->repository->expects(self::never())->method('deletePermanently');

        $this->subject->showAction();

        self::assertSame('1', $this->assigned['failed'] ?? null);
        self::assertArrayNotHasKey('plaintext', $this->assigned);
    }

    #[Test]
    public function showActionRejectsTokenOfOtherServerKey(): void
    {
        $token = $this->crypto->createToken(42, $this->crypto->generateSecretKey(), 'another-server-key-0123456789');
        $this->setRequest([], ['secretid' => $token], 'POST');
        $this->repository->expects(self::never())->method('findByUid');
        $this->repository->expects(self::never())->method('deletePermanently');

        $this->subject->showAction();

        self::assertSame('1', $this->assigned['failed'] ?? null);
    }

    #[Test]
    public function showActionFailsForUnknownRecord(): void
    {
        $token = $this->crypto->createToken(99, $this->crypto->generateSecretKey(), self::SERVER_KEY);
        $this->setRequest([], ['secretid' => $token], 'POST');
        $this->repository->method('findByUid')->willReturn(null);
        $this->repository->expects(self::never())->method('deletePermanently');

        $this->subject->showAction();

        self::assertSame('1', $this->assigned['failed'] ?? null);
    }

    #[Test]
    public function showActionRejectsExpiredSecret(): void
    {
        [$token, $secret] = $this->storeSecret(42, 'Mein Passwort');
        $secret->setEndtime(time() - 1);
        $this->setRequest([], ['secretid' => $token], 'POST');
        $this->repository->expects(self::never())->method('deletePermanently');

        $this->subject->showAction();

        self::assertSame('1', $this->assigned['failed'] ?? null);
    }

    #[Test]
    public function showActionAcceptsSecretThatIsNotExpiredYet(): void
    {
        [$token, $secret] = $this->storeSecret(42, 'Mein Passwort');
        $secret->setEndtime(time() + 60);
        $this->setRequest([], ['secretid' => $token], 'POST');
        $this->repository->method('deletePermanently')->willReturn(true);

        $this->subject->showAction();

        self::assertSame('Mein Passwort', $this->assigned['plaintext'] ?? null);
    }

    #[Test]
    public function showActionDoesNotRevealSecretIfItWasAlreadyDeletedByAnotherRequest(): void
    {
        [$token] = $this->storeSecret(42, 'Mein Passwort');
        $this->setRequest([], ['secretid' => $token], 'POST');
        $this->repository->method('deletePermanently')->willReturn(false);

        $this->subject->showAction();

        self::assertSame('1', $this->assigned['failed'] ?? null);
        self::assertArrayNotHasKey('plaintext', $this->assigned);
    }

    #[Test]
    public function showActionStillSupportsLegacyLinks(): void
    {
        $legacyKey = 'aB3$xQ';
        $this->repository->method('findByUid')->with(7)->willReturn(
            $this->createSecret(7, CryptoServiceTest::legacyEncrypt('alter Text', $legacyKey))
        );
        $this->repository->expects(self::once())->method('deletePermanently')->with(7)->willReturn(true);
        $this->setRequest([], ['secretid' => CryptoServiceTest::legacyEncrypt('7+' . $legacyKey, self::SERVER_KEY)], 'POST');

        $this->subject->showAction();

        self::assertSame('alter Text', $this->assigned['plaintext'] ?? null);
    }

    #[Test]
    public function showActionRefusesToWorkWithFormerDefaultKey(): void
    {
        $this->setSettings('QGWVZYJJCrnm2JM4bNhX');
        $key = $this->crypto->generateSecretKey();
        $this->setRequest([], ['secretid' => $this->crypto->createToken(42, $key, 'QGWVZYJJCrnm2JM4bNhX')], 'POST');
        $this->repository->method('findByUid')->willReturn($this->createSecret(42, $this->crypto->encryptSecret('x', $key)));
        $this->repository->expects(self::never())->method('deletePermanently');

        $this->subject->showAction();

        self::assertSame('1', $this->assigned['failed'] ?? null);
    }

    // ---------------------------------------------------------- passphrase

    #[Test]
    public function showActionAsksForPassphraseWithoutCountingAnAttempt(): void
    {
        [$token] = $this->storeSecret(42, 'Mein Passwort', 'richtig');
        $this->setRequest([], ['secretid' => $token], 'POST');
        $this->repository->expects(self::never())->method('registerFailedAttempt');
        $this->repository->expects(self::never())->method('deletePermanently');

        $this->subject->showAction();

        self::assertTrue($this->assigned['requiresPassphrase'] ?? false);
        self::assertSame($token, $this->assigned['secret'] ?? null);
        self::assertArrayNotHasKey('plaintext', $this->assigned);
        self::assertArrayNotHasKey('failed', $this->assigned);
    }

    #[Test]
    public function showActionRevealsSecretWithCorrectPassphrase(): void
    {
        [$token] = $this->storeSecret(42, 'Mein Passwort', 'richtig');
        $this->setRequest([], ['secretid' => $token, 'passphrase' => 'richtig'], 'POST');
        $this->repository->expects(self::never())->method('registerFailedAttempt');
        $this->repository->expects(self::once())->method('deletePermanently')->with(42)->willReturn(true);

        $this->subject->showAction();

        self::assertSame('Mein Passwort', $this->assigned['plaintext'] ?? null);
    }

    #[Test]
    public function showActionCountsWrongPassphraseAndKeepsSecret(): void
    {
        [$token] = $this->storeSecret(42, 'Mein Passwort', 'richtig');
        $this->setRequest([], ['secretid' => $token, 'passphrase' => 'falsch'], 'POST');
        $this->repository->expects(self::once())->method('registerFailedAttempt')->with(42)->willReturn(2);
        $this->repository->expects(self::never())->method('deletePermanently');

        $this->subject->showAction();

        self::assertTrue($this->assigned['wrongPassphrase'] ?? false);
        self::assertSame(3, $this->assigned['attemptsLeft'] ?? null);
        self::assertSame($token, $this->assigned['secret'] ?? null);
        self::assertArrayNotHasKey('plaintext', $this->assigned);
    }

    #[Test]
    public function showActionDeletesSecretAfterMaximumWrongPassphrases(): void
    {
        [$token] = $this->storeSecret(42, 'Mein Passwort', 'richtig');
        $this->setRequest([], ['secretid' => $token, 'passphrase' => 'falsch'], 'POST');
        $this->repository->method('registerFailedAttempt')->willReturn(5);
        $this->repository->expects(self::once())->method('deletePermanently')->with(42);

        $this->subject->showAction();

        self::assertSame('1', $this->assigned['locked'] ?? null);
        self::assertArrayNotHasKey('plaintext', $this->assigned);
    }

    #[Test]
    public function showActionRespectsConfiguredNumberOfAttempts(): void
    {
        $this->setSettings(self::SERVER_KEY, ['passphraseAttempts' => '2']);
        [$token] = $this->storeSecret(42, 'Mein Passwort', 'richtig');
        $this->setRequest([], ['secretid' => $token, 'passphrase' => 'falsch'], 'POST');
        $this->repository->method('registerFailedAttempt')->willReturn(2);
        $this->repository->expects(self::once())->method('deletePermanently');

        $this->subject->showAction();

        self::assertSame('1', $this->assigned['locked'] ?? null);
    }

    #[Test]
    public function showActionWithUnlimitedAttemptsNeverDeletes(): void
    {
        $this->setSettings(self::SERVER_KEY, ['passphraseAttempts' => '0']);
        [$token] = $this->storeSecret(42, 'Mein Passwort', 'richtig');
        $this->setRequest([], ['secretid' => $token, 'passphrase' => 'falsch'], 'POST');
        $this->repository->method('registerFailedAttempt')->willReturn(100);
        $this->repository->expects(self::never())->method('deletePermanently');

        $this->subject->showAction();

        self::assertTrue($this->assigned['wrongPassphrase'] ?? false);
        self::assertNull($this->assigned['attemptsLeft']);
    }

    #[Test]
    public function wrongLinkKeyIsNotCountedAsPassphraseAttempt(): void
    {
        // Record protected with a passphrase, but the link carries another key (manipulated link)
        $token = $this->crypto->createToken(42, $this->crypto->generateSecretKey(), self::SERVER_KEY);
        $this->repository->method('findByUid')->willReturn(
            $this->createSecret(42, $this->crypto->encryptSecret('fremd', $this->crypto->generateSecretKey(), 'pw'))
        );
        $this->setRequest([], ['secretid' => $token, 'passphrase' => 'pw'], 'POST');
        $this->repository->expects(self::never())->method('registerFailedAttempt');
        $this->repository->expects(self::never())->method('deletePermanently');

        $this->subject->showAction();

        self::assertSame('1', $this->assigned['failed'] ?? null);
    }

    #[Test]
    public function askActionTellsWhetherPassphraseIsRequired(): void
    {
        [$token] = $this->storeSecret(42, 'Mein Passwort', 'richtig');
        $this->setRequest(['secretid' => $token]);

        $this->subject->askAction();

        self::assertTrue($this->assigned['requiresPassphrase']);
        self::assertSame($token, $this->assigned['secret']);
    }

    // ----------------------------------------------------------------- ask

    #[Test]
    public function askActionAssignsTokenForValidLinkWithoutDeleting(): void
    {
        [$token] = $this->storeSecret(42, 'Mein Passwort');
        $this->setRequest(['secretid' => $token]);
        $this->repository->expects(self::never())->method('deletePermanently');
        $this->repository->expects(self::never())->method('remove');

        $this->subject->askAction();

        self::assertSame($token, $this->assigned['secret'] ?? null);
        self::assertFalse($this->assigned['requiresPassphrase']);
        self::assertArrayNotHasKey('failed', $this->assigned);
        self::assertArrayNotHasKey('plaintext', $this->assigned);
    }

    #[Test]
    public function askActionFailsForInvalidLink(): void
    {
        $this->setRequest(['secretid' => 'kaputt']);

        $this->subject->askAction();

        self::assertSame('1', $this->assigned['failed'] ?? null);
        self::assertArrayNotHasKey('secret', $this->assigned);
    }

    #[Test]
    public function askActionWithoutParameterFails(): void
    {
        $this->subject->askAction();

        self::assertSame('1', $this->assigned['failed'] ?? null);
    }

    // ---------------------------------------------------------- list / new

    #[Test]
    public function listActionWithoutShowArgumentAssignsEmptySecret(): void
    {
        $this->subject->listAction();

        self::assertSame('', $this->assigned['secret']);
        self::assertSame('7', $this->assigned['pid']);
        self::assertFalse($this->assigned['configError']);
    }

    #[Test]
    public function newActionAssignsExpiryOptionsAndPassphraseSetting(): void
    {
        $this->setSettings(self::SERVER_KEY, ['expiryOptions' => '168, 1,abc,24,0,9999,24', 'expiryDefault' => '24']);

        $this->subject->newAction();

        self::assertSame([
            ['hours' => 1, 'amount' => 1, 'labelKey' => 'tx_secrets_domain_model_secrets.expiry.hour'],
            ['hours' => 24, 'amount' => 1, 'labelKey' => 'tx_secrets_domain_model_secrets.expiry.day'],
            ['hours' => 168, 'amount' => 7, 'labelKey' => 'tx_secrets_domain_model_secrets.expiry.days'],
        ], $this->assigned['expiryOptions']);
        self::assertSame(24, $this->assigned['expiryDefault']);
        self::assertTrue($this->assigned['enablePassphrase']);
    }

    #[Test]
    public function newActionHidesDisabledOptions(): void
    {
        $this->setSettings(self::SERVER_KEY, ['enableExpiry' => '0', 'enablePassphrase' => '0']);

        $this->subject->newAction();

        self::assertSame([], $this->assigned['expiryOptions']);
        self::assertFalse($this->assigned['enablePassphrase']);
    }

    #[Test]
    public function listActionAssignsExpiryAndProtectionInfoAfterCreate(): void
    {
        $this->setRequest([], ['show' => 'v2.token', 'expires' => '1800000000', 'protected' => '1']);

        $this->subject->listAction();

        self::assertSame(1800000000, $this->assigned['expires']);
        self::assertTrue($this->assigned['protected']);
    }

    #[Test]
    public function listActionAssignsTokenFromShowArgument(): void
    {
        $this->setRequest([], ['show' => 'v2.token']);

        $this->subject->listAction();

        self::assertSame('v2.token', $this->assigned['secret']);
    }

    #[Test]
    public function listActionAndNewActionReportMissingConfiguration(): void
    {
        $this->setSettings('');

        $this->subject->listAction();
        self::assertTrue($this->assigned['configError']);

        $this->assigned = [];
        $this->subject->newAction();
        self::assertTrue($this->assigned['configError']);
    }

    // -------------------------------------------------------------- create

    /**
     * Prepares repository, persistence and UriBuilder mocks for createAction()
     * and returns the arguments passed to the redirect URI (filled after the call).
     */
    private function expectCreate(Secrets $secret): \ArrayObject
    {
        $this->persistenceManager->method('persistAll')->willReturnCallback(static function () use ($secret): void {
            $secret->_setProperty('uid', 42);
        });
        $this->repository->expects(self::once())->method('purgeExpired');
        $uriArguments = new \ArrayObject();
        $uriBuilder = $this->createMock(UriBuilder::class);
        $uriBuilder->method('reset')->willReturnSelf();
        $uriBuilder->method('uriFor')->willReturnCallback(static function (?string $action, array $arguments) use ($uriArguments): string {
            $uriArguments->exchangeArray($arguments);
            return '/create';
        });
        $this->setProperty('uriBuilder', $uriBuilder);
        return $uriArguments;
    }

    #[Test]
    public function createActionNeverPersistsPlaintextAndRedirectsWith303(): void
    {
        $secret = new Secrets();
        $secret->setSecret('Mein Passwort');
        $valuesAtPersist = [];
        $this->repository->expects(self::once())->method('add')->with($secret);
        $this->repository->expects(self::once())->method('update')->with($secret);
        $this->persistenceManager->expects(self::exactly(2))->method('persistAll')
            ->willReturnCallback(static function () use ($secret, &$valuesAtPersist): void {
                $valuesAtPersist[] = $secret->getSecret();
                $secret->_setProperty('uid', 42);
            });

        $uriArguments = null;
        $uriBuilder = $this->createMock(UriBuilder::class);
        $uriBuilder->method('reset')->willReturnSelf();
        $uriBuilder->expects(self::once())->method('uriFor')
            ->willReturnCallback(static function (?string $action, array $arguments) use (&$uriArguments): string {
                self::assertSame('list', $action);
                $uriArguments = $arguments;
                return '/create?show=token';
            });
        $this->setProperty('uriBuilder', $uriBuilder);

        $response = $this->callCreateAction($secret);

        self::assertInstanceOf(ResponseInterface::class, $response);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/create?show=token', $response->getHeaderLine('Location'));

        foreach ($valuesAtPersist as $value) {
            self::assertStringNotContainsString('Mein Passwort', $value, 'Plaintext must never be written to the database');
        }
        self::assertSame('', $valuesAtPersist[0]);
        self::assertStringStartsWith('v2:', $secret->getSecret());

        $parsed = $this->crypto->parseToken($uriArguments['show'], self::SERVER_KEY);
        self::assertSame(42, $parsed['uid']);
        self::assertSame('Mein Passwort', $this->crypto->decryptSecret($secret->getSecret(), $parsed['key']));
    }

    public static function expiryDataProvider(): array
    {
        return [
            'configured option' => [[], 168, 168],
            'option not configured falls back to default' => [[], 5, 24],
            'no option submitted uses default' => [[], 0, 24],
            'invalid default uses first option' => [['expiryDefault' => '3'], 0, 1],
            'expiry disabled' => [['enableExpiry' => '0'], 168, 0],
            'more than 14 days is never allowed' => [['expiryOptions' => '1000'], 1000, 0],
        ];
    }

    #[Test]
    #[DataProvider('expiryDataProvider')]
    public function createActionSetsExpiry(array $settings, int $requested, int $expectedHours): void
    {
        $this->setSettings(self::SERVER_KEY, $settings);
        $secret = new Secrets();
        $secret->setSecret('Mein Passwort');
        $uriArguments = $this->expectCreate($secret);

        $before = time();
        $this->callCreateAction($secret, $requested);
        $after = time();

        if ($expectedHours === 0) {
            self::assertSame(0, $secret->getEndtime());
            self::assertArrayNotHasKey('expires', $uriArguments->getArrayCopy());
        } else {
            self::assertGreaterThanOrEqual($before + $expectedHours * 3600, $secret->getEndtime());
            self::assertLessThanOrEqual($after + $expectedHours * 3600, $secret->getEndtime());
            self::assertSame($secret->getEndtime(), $uriArguments['expires']);
        }
    }

    #[Test]
    public function createActionEncryptsWithPassphraseWithoutStoringIt(): void
    {
        $secret = new Secrets();
        $secret->setSecret('Mein Passwort');
        $uriArguments = $this->expectCreate($secret);

        $this->callCreateAction($secret, 0, 'Korrekt Pferd Batterie');

        self::assertStringNotContainsString('Korrekt', $secret->getSecret());
        self::assertSame(1, $uriArguments['protected']);
        $parsed = $this->crypto->parseToken($uriArguments['show'], self::SERVER_KEY);
        self::assertTrue($this->crypto->requiresPassphrase($secret->getSecret(), $parsed['key']));
        self::assertNull($this->crypto->decryptSecret($secret->getSecret(), $parsed['key']));
        self::assertSame('Mein Passwort', $this->crypto->decryptSecret($secret->getSecret(), $parsed['key'], 'Korrekt Pferd Batterie'));
    }

    #[Test]
    public function createActionIgnoresPassphraseIfDisabled(): void
    {
        $this->setSettings(self::SERVER_KEY, ['enablePassphrase' => '0']);
        $secret = new Secrets();
        $secret->setSecret('Mein Passwort');
        $uriArguments = $this->expectCreate($secret);

        $this->callCreateAction($secret, 0, 'egal');

        self::assertArrayNotHasKey('protected', $uriArguments->getArrayCopy());
        $parsed = $this->crypto->parseToken($uriArguments['show'], self::SERVER_KEY);
        self::assertFalse($this->crypto->requiresPassphrase($secret->getSecret(), $parsed['key']));
    }

    #[Test]
    public function initializeCreateActionLimitsPassphraseLength(): void
    {
        $arguments = new Arguments();
        $arguments->addNewArgument('newSecrets', Secrets::class, true);
        $arguments->addNewArgument('passphrase', 'string', false, '');
        $this->setProperty('arguments', $arguments);
        $validatorResolver = $this->createMock(ValidatorResolver::class);
        $validatorResolver->method('createValidator')->willReturnCallback(
            static function (string $type, array $options = []) {
                if ($type === StringLengthValidator::class) {
                    self::assertSame(['maximum' => SecretsController::MAX_PASSPHRASE_LENGTH], $options);
                    return new StringLengthValidator();
                }
                return new SecretsValidator();
            }
        );
        $this->subject->injectValidatorResolver($validatorResolver);

        $this->subject->initializeCreateAction();

        self::assertInstanceOf(StringLengthValidator::class, $arguments->getArgument('passphrase')->getValidator());
    }

    // ------------------------------------------------- end-to-end (client)

    public static function encryptionModeDataProvider(): array
    {
        return [
            'selectable, client chosen' => [['encryptionMode' => 'selectable'], 'client', true],
            'selectable, server chosen' => [['encryptionMode' => 'selectable'], 'server', false],
            'selectable, nothing chosen uses default client' => [['encryptionMode' => 'selectable'], '', true],
            'selectable, default server' => [['encryptionMode' => 'selectable', 'encryptionModeDefault' => 'server'], '', false],
            'selectable, invalid value uses default' => [['encryptionMode' => 'selectable'], 'foo', true],
            'client only ignores choice' => [['encryptionMode' => 'client'], 'server', true],
            'server only ignores choice' => [['encryptionMode' => 'server'], 'client', false],
            'missing setting means selectable' => [['encryptionMode' => null], 'client', true],
        ];
    }

    #[Test]
    #[DataProvider('encryptionModeDataProvider')]
    public function createActionUsesConfiguredEncryptionMode(array $settings, string $mode, bool $expectClient): void
    {
        $this->setSettings(self::SERVER_KEY, array_filter($settings, static fn($v) => $v !== null));
        if (array_key_exists('encryptionMode', $settings) && $settings['encryptionMode'] === null) {
            $current = (new \ReflectionProperty($this->subject, 'settings'))->getValue($this->subject);
            unset($current['encryptionMode']);
            $this->setProperty('settings', $current);
        }
        $browserKey = random_bytes(32);
        $secret = new Secrets();
        $secret->setSecret($expectClient ? CryptoServiceTest::clientEncrypt('Mein Passwort', $browserKey) : 'Mein Passwort');
        $uriArguments = $this->expectCreate($secret);

        $this->callCreateAction($secret, 0, '', $mode);

        $parsed = $this->crypto->parseToken($uriArguments['show'], self::SERVER_KEY);
        self::assertSame($expectClient, $this->crypto->isClientEncrypted($secret->getSecret()));
        self::assertSame($expectClient, ($uriArguments['e2e'] ?? 0) === 1);
        $stored = $this->crypto->decryptSecret($secret->getSecret(), $parsed['key']);
        self::assertSame('Mein Passwort', $expectClient ? CryptoServiceTest::clientDecrypt($stored, $browserKey) : $stored);
    }

    #[Test]
    public function createActionInClientModeIgnoresServerPassphraseAndDetectsBrowserPassphrase(): void
    {
        $this->setSettings(self::SERVER_KEY, ['encryptionMode' => 'client']);
        $browserKey = random_bytes(32);
        $secret = new Secrets();
        $secret->setSecret(CryptoServiceTest::clientEncrypt('Mein Passwort', $browserKey, 'im Browser'));
        $uriArguments = $this->expectCreate($secret);

        $this->callCreateAction($secret, 0, 'darf nicht ankommen', 'client');

        $parsed = $this->crypto->parseToken($uriArguments['show'], self::SERVER_KEY);
        self::assertFalse($this->crypto->requiresPassphrase($secret->getSecret(), $parsed['key']));
        self::assertSame(1, $uriArguments['protected']);
        self::assertSame(1, $uriArguments['e2e']);
    }

    #[Test]
    public function initializeCreateActionValidatesClientPayloadInClientMode(): void
    {
        $this->setSettings(self::SERVER_KEY, ['encryptionMode' => 'selectable']);
        $this->setRequest([], ['mode' => 'client']);
        $arguments = new Arguments();
        $arguments->addNewArgument('newSecrets', Secrets::class, true);
        $this->setProperty('arguments', $arguments);
        $validatorResolver = $this->createMock(ValidatorResolver::class);
        $validatorResolver->expects(self::once())->method('createValidator')
            ->with(SecretsValidator::class, ['clientEncrypted' => true])
            ->willReturn(new SecretsValidator());
        $this->subject->injectValidatorResolver($validatorResolver);

        $this->subject->initializeCreateAction();
    }

    #[Test]
    public function showActionHandsClientPayloadToBrowserAndDeletesSecret(): void
    {
        $browserKey = random_bytes(32);
        $payload = CryptoServiceTest::clientEncrypt('Mein Passwort', $browserKey, 'pw');
        $key = $this->crypto->generateSecretKey();
        $this->repository->method('findByUid')->willReturn($this->createSecret(42, $this->crypto->wrapClientPayload($payload, $key)));
        $this->repository->expects(self::once())->method('deletePermanently')->with(42)->willReturn(true);
        $this->repository->expects(self::never())->method('registerFailedAttempt');
        $this->setRequest([], ['secretid' => $this->crypto->createToken(42, $key, self::SERVER_KEY)], 'POST');

        $this->subject->showAction();

        self::assertSame($payload, $this->assigned['clientCiphertext'] ?? null);
        self::assertTrue($this->assigned['clientPassphrase']);
        self::assertArrayNotHasKey('plaintext', $this->assigned);
        self::assertArrayNotHasKey('requiresPassphrase', $this->assigned);
    }

    #[Test]
    public function askActionMarksClientEncryptedSecrets(): void
    {
        $key = $this->crypto->generateSecretKey();
        $this->repository->method('findByUid')->willReturn(
            $this->createSecret(42, $this->crypto->wrapClientPayload(CryptoServiceTest::clientEncrypt('x', random_bytes(32)), $key))
        );
        $this->setRequest(['secretid' => $this->crypto->createToken(42, $key, self::SERVER_KEY)]);

        $this->subject->askAction();

        self::assertTrue($this->assigned['clientEncrypted']);
        self::assertFalse($this->assigned['requiresPassphrase']);
    }

    #[Test]
    public function newActionAssignsEncryptionMode(): void
    {
        $this->setSettings(self::SERVER_KEY, ['encryptionMode' => 'selectable', 'encryptionModeDefault' => 'server']);

        $this->subject->newAction();

        self::assertSame('selectable', $this->assigned['encryptionMode']);
        self::assertSame('server', $this->assigned['encryptionModeDefault']);
        self::assertSame(SecretsValidator::MAX_LENGTH, $this->assigned['clientMaxLength']);
    }

    #[Test]
    public function createActionThrowsExceptionWithoutUsableServerKey(): void
    {
        $this->setSettings('QGWVZYJJCrnm2JM4bNhX');
        $this->repository->expects(self::never())->method('add');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionCode(1760600002);

        $this->subject->createAction(new Secrets());
    }

    #[Test]
    public function initializeCreateActionAddsSecretsValidatorToExistingConjunction(): void
    {
        $conjunction = new ConjunctionValidator();
        $arguments = $this->prepareCreateArguments();
        $arguments->getArgument('newSecrets')->setValidator($conjunction);

        $this->subject->initializeCreateAction();

        $validators = iterator_to_array($conjunction->getValidators());
        self::assertCount(1, $validators);
        self::assertInstanceOf(SecretsValidator::class, $validators[0]);
    }

    #[Test]
    public function initializeCreateActionSetsSecretsValidatorIfArgumentHasNone(): void
    {
        $arguments = $this->prepareCreateArguments();

        $this->subject->initializeCreateAction();

        self::assertInstanceOf(SecretsValidator::class, $arguments->getArgument('newSecrets')->getValidator());
    }

    #[Test]
    public function noTechnicalFlashMessageIsAddedOnValidationErrors(): void
    {
        $method = new \ReflectionMethod($this->subject, 'getErrorFlashMessage');

        self::assertFalse($method->invoke($this->subject));
    }

    // ------------------------------------------------------------- helpers

    /**
     * @return array{0: string, 1: Secrets}
     */
    private function callCreateAction(Secrets $secret, int $expiry = 0, string $passphrase = '', string $mode = ''): ResponseInterface
    {
        try {
            $this->subject->createAction($secret, $expiry, $passphrase, $mode);
        } catch (PropagateResponseException $exception) {
            return $exception->getResponse();
        }
        self::fail('createAction() must redirect');
    }

    private function storeSecret(int $uid, string $plaintext, string $passphrase = ''): array
    {
        $key = $this->crypto->generateSecretKey();
        $secret = $this->createSecret($uid, $this->crypto->encryptSecret($plaintext, $key, $passphrase));
        $this->repository->method('findByUid')->with($uid)->willReturn($secret);
        return [$this->crypto->createToken($uid, $key, self::SERVER_KEY), $secret];
    }

    private function createSecret(int $uid, string $stored): Secrets
    {
        $secret = new Secrets();
        $secret->setSecret($stored);
        $secret->_setProperty('uid', $uid);
        return $secret;
    }

    private function prepareCreateArguments(): Arguments
    {
        $arguments = new Arguments();
        $arguments->addNewArgument('newSecrets', Secrets::class, true);
        $this->setProperty('arguments', $arguments);

        $validatorResolver = $this->createMock(ValidatorResolver::class);
        $validatorResolver->expects(self::once())->method('createValidator')
            ->with(SecretsValidator::class)
            ->willReturn(new SecretsValidator());
        $this->subject->injectValidatorResolver($validatorResolver);
        return $arguments;
    }

    private function setSettings(string $serverKey, array $additional = []): void
    {
        $this->setProperty('settings', array_merge([
            'secretkey' => $serverKey,
            'showPid' => '7',
            'createPid' => '8',
            'enableExpiry' => '1',
            'expiryOptions' => '1,24,168',
            'expiryDefault' => '24',
            'enablePassphrase' => '1',
            'passphraseAttempts' => '5',
            'encryptionMode' => 'server',
        ], $additional));
    }

    private function setRequest(array $queryParams, array $arguments = [], string $method = 'GET'): void
    {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getMethod')->willReturn($method);
        $request->method('getQueryParams')->willReturn($queryParams);
        $request->method('hasArgument')->willReturnCallback(static fn(string $name): bool => array_key_exists($name, $arguments));
        $request->method('getArgument')->willReturnCallback(static fn(string $name): mixed => $arguments[$name] ?? null);
        $this->setProperty('request', $request);
    }

    private function setProperty(string $name, mixed $value): void
    {
        $property = new \ReflectionProperty($this->subject, $name);
        $property->setValue($this->subject, $value);
    }
}
