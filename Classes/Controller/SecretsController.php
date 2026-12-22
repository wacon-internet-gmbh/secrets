<?php

declare(strict_types=1);

namespace WACON\Secrets\Controller;

use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Http\PropagateResponseException;
use TYPO3\CMS\Extbase\Http\ForwardResponse;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use TYPO3\CMS\Extbase\Persistence\PersistenceManagerInterface;
use TYPO3\CMS\Extbase\Validation\Validator\ConjunctionValidator;
use TYPO3\CMS\Extbase\Validation\Validator\StringLengthValidator;
use WACON\Secrets\Domain\Model\Secrets;
use WACON\Secrets\Domain\Repository\SecretsRepository;
use WACON\Secrets\Domain\Validator\SecretsValidator;
use WACON\Secrets\Service\CryptoService;

/**
 * This file is part of the "Secrets" Extension for TYPO3 CMS.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 *
 * (c) 2024 Kerstin Schmitt <info@wacon.de>, WACON Internet GmbH
 */

/**
 * SecretsController
 */
class SecretsController extends ActionController
{
    public function __construct(
        protected readonly SecretsRepository $secretsRepository,
        protected readonly PersistenceManagerInterface $persistenceManager,
        protected readonly CryptoService $cryptoService,
    ) {}

    /**
     * Maximum expiry in hours. Matches the table garbage collection (14 days) in ext_localconf.php.
     */
    public const MAX_EXPIRY_HOURS = 336;

    public const MAX_PASSPHRASE_LENGTH = 1000;

    public const MODE_SERVER = 'server';
    public const MODE_CLIENT = 'client';
    public const MODE_SELECTABLE = 'selectable';

    /**
     * Form plus the generated link (after create)
     */
    public function listAction(): ResponseInterface
    {
        $secret = $this->getStringArgument('show');
        $this->view->assignMultiple([
            'pid' => $this->settings['showPid'] ?? '1',
            'secret' => $secret,
            'expires' => $secret !== '' && $this->request->hasArgument('expires') ? (int)$this->request->getArgument('expires') : 0,
            'protected' => $secret !== '' && $this->request->hasArgument('protected') && (bool)$this->request->getArgument('protected'),
            'clientEncrypted' => $secret !== '' && $this->request->hasArgument('e2e') && (bool)$this->request->getArgument('e2e'),
        ]);
        $this->assignFormSettings();
        return $this->htmlResponse();
    }

    /**
     * Confirmation page: checks the link without revealing or deleting the secret
     */
    public function askAction(): ResponseInterface
    {
        $this->view->assign('pid', $this->settings['createPid'] ?? '1');
        $token = $this->getTokenFromQuery();
        $record = $this->findSecretForToken($token);
        $requiresPassphrase = $record === null
            ? null
            : $this->cryptoService->requiresPassphrase($record['secrets']->getSecret(), $record['key']);
        if ($requiresPassphrase === null) {
            $this->view->assign('failed', '1');
        } else {
            $clientEncrypted = $this->cryptoService->isClientEncrypted($record['secrets']->getSecret());
            $this->view->assignMultiple([
                'secret' => $token,
                'requiresPassphrase' => $requiresPassphrase,
                'clientEncrypted' => $clientEncrypted,
            ]);
        }
        return $this->htmlResponse();
    }

    /**
     * Reveals the secret once and deletes it permanently.
     *
     * Only reacts to the POST request of the button on the confirmation page. A GET request
     * (e.g. a link scanner of a mail system following a link) only gets the confirmation page,
     * so the secret is not consumed before the recipient has seen it.
     */
    public function showAction(): ResponseInterface
    {
        if ($this->request->getMethod() !== 'POST') {
            return new ForwardResponse('ask');
        }
        $this->view->assign('pid', $this->settings['createPid'] ?? '1');
        $token = $this->getStringArgument('secretid');
        $record = $this->findSecretForToken($token);
        $requiresPassphrase = $record === null
            ? null
            : $this->cryptoService->requiresPassphrase($record['secrets']->getSecret(), $record['key']);

        // Link invalid, expired or already used: nothing is changed
        if ($requiresPassphrase === null) {
            $this->view->assign('failed', '1');
            return $this->htmlResponse();
        }

        $uid = (int)$record['secrets']->getUid();
        $passphrase = $requiresPassphrase ? $this->getStringArgument('passphrase') : '';
        if ($requiresPassphrase && $passphrase === '') {
            $this->view->assignMultiple(['secret' => $token, 'requiresPassphrase' => true]);
            return $this->htmlResponse();
        }

        $plaintext = $this->cryptoService->decryptSecret($record['secrets']->getSecret(), $record['key'], $passphrase);
        if ($plaintext === null) {
            if (!$requiresPassphrase) {
                $this->view->assign('failed', '1');
                return $this->htmlResponse();
            }
            // Wrong passphrase: count the attempt, destroy the secret when the limit is reached
            $attempts = $this->secretsRepository->registerFailedAttempt($uid);
            $maxAttempts = max(0, (int)($this->settings['passphraseAttempts'] ?? 5));
            if ($maxAttempts > 0 && $attempts >= $maxAttempts) {
                $this->secretsRepository->deletePermanently($uid);
                $this->view->assign('locked', '1');
                return $this->htmlResponse();
            }
            $this->view->assignMultiple([
                'secret' => $token,
                'requiresPassphrase' => true,
                'wrongPassphrase' => true,
                'attemptsLeft' => $maxAttempts > 0 ? $maxAttempts - $attempts : null,
            ]);
            return $this->htmlResponse();
        }

        // Only show the plaintext if this request actually deleted the record (one-time guarantee).
        if ($this->secretsRepository->deletePermanently($uid)) {
            if ($this->cryptoService->isClientEncrypted($record['secrets']->getSecret())) {
                // End-to-end encrypted: hand the payload to the browser, which decrypts it with the key from the URL fragment
                $this->view->assignMultiple([
                    'clientCiphertext' => $plaintext,
                    'clientPassphrase' => CryptoService::clientPayloadHasPassphrase($plaintext),
                ]);
            } else {
                $this->view->assign('plaintext', $plaintext);
            }
        } else {
            $this->view->assign('failed', '1');
        }
        return $this->htmlResponse();
    }

    public function newAction(): ResponseInterface
    {
        $this->assignFormSettings();
        return $this->htmlResponse();
    }

    /**
     * Registers the SecretsValidator (not empty, maximum length) for the submitted secret.
     * Done explicitly because Extbase no longer picks up model validators by naming convention,
     * and the #[Validate] attribute syntax differs between TYPO3 v13 and v14.
     */
    public function initializeCreateAction(): void
    {
        $argument = $this->arguments->getArgument('newSecrets');
        $requestedMode = $this->request->hasArgument('mode') ? $this->request->getArgument('mode') : '';
        $clientEncrypted = $this->resolveEncryptionMode(is_string($requestedMode) ? $requestedMode : '') === self::MODE_CLIENT;
        $secretsValidator = $this->validatorResolver->createValidator(
            SecretsValidator::class,
            $clientEncrypted ? ['clientEncrypted' => true] : [],
            $this->request
        );
        $validator = $argument->getValidator();
        if ($validator instanceof ConjunctionValidator) {
            $validator->addValidator($secretsValidator);
        } else {
            $argument->setValidator($secretsValidator);
        }

        if ($this->arguments->hasArgument('passphrase')) {
            $this->arguments->getArgument('passphrase')->setValidator(
                $this->validatorResolver->createValidator(StringLengthValidator::class, ['maximum' => self::MAX_PASSPHRASE_LENGTH], $this->request)
            );
        }
    }

    /**
     * @param int $expiry expiry in hours, must be one of the configured options
     * @param string $passphrase optional passphrase, never stored
     * @param string $mode "client" (encrypted in the browser) or "server", only used if selectable
     */
    public function createAction(Secrets $newSecrets, int $expiry = 0, string $passphrase = '', string $mode = ''): ResponseInterface
    {
        $serverKey = $this->getServerKey();
        if ($serverKey === null) {
            throw new \RuntimeException(
                'EXT:secrets: plugin.tx_secrets.settings.secretkey is not configured or uses the publicly known default value. Please set an individual random key (at least 16 characters).',
                1760600002
            );
        }
        $clientEncrypted = $this->resolveEncryptionMode($mode) === self::MODE_CLIENT;
        if (!$this->isEnabled('enablePassphrase') || $clientEncrypted) {
            // In client mode the passphrase is handled in the browser only
            $passphrase = '';
        }
        $expiryHours = $this->resolveExpiryHours($expiry);
        $expires = $expiryHours > 0 ? time() + $expiryHours * 3600 : 0;

        // Never write the plaintext to the database: persist an empty record first to get the uid.
        $plaintext = $newSecrets->getSecret();
        $newSecrets->setSecret('');
        $newSecrets->setEndtime($expires);
        $this->secretsRepository->add($newSecrets);
        $this->persistenceManager->persistAll();

        $secretKey = $this->cryptoService->generateSecretKey();
        $newSecrets->setSecret(
            $clientEncrypted
                ? $this->cryptoService->wrapClientPayload($plaintext, $secretKey)
                : $this->cryptoService->encryptSecret($plaintext, $secretKey, $passphrase)
        );
        $this->secretsRepository->update($newSecrets);
        $this->persistenceManager->persistAll();
        $this->secretsRepository->purgeExpired();

        $token = $this->cryptoService->createToken((int)$newSecrets->getUid(), $secretKey, $serverKey);
        $uriArguments = ['show' => $token];
        if ($expires > 0) {
            $uriArguments['expires'] = $expires;
        }
        if ($passphrase !== '' || ($clientEncrypted && CryptoService::clientPayloadHasPassphrase($plaintext))) {
            $uriArguments['protected'] = 1;
        }
        if ($clientEncrypted) {
            $uriArguments['e2e'] = 1;
        }
        $uri = $this->uriBuilder->reset()->uriFor('list', $uriArguments);

        // 303: the browser follows with GET and does not re-send the form data.
        // Propagated through the middleware stack, so the redirect does not depend on header() calls.
        throw new PropagateResponseException(
            $this->responseFactory->createResponse(303)->withHeader('Location', $uri),
            1760620002
        );
    }

    /**
     * Allowed expiry options in hours (setting "expiryOptions", comma separated)
     *
     * @return list<int>
     */
    protected function getExpiryOptions(): array
    {
        $options = [];
        foreach (explode(',', (string)($this->settings['expiryOptions'] ?? '1,24,168')) as $option) {
            $hours = (int)trim($option);
            if ($hours > 0 && $hours <= self::MAX_EXPIRY_HOURS) {
                $options[$hours] = $hours;
            }
        }
        sort($options);
        return array_values($options);
    }

    /**
     * Returns the expiry in hours for a new secret, 0 if the expiry option is disabled.
     * Values that are not configured as option (manipulated form) fall back to the default.
     */
    protected function resolveExpiryHours(int $requested): int
    {
        $options = $this->getExpiryOptions();
        if (!$this->isEnabled('enableExpiry') || $options === []) {
            return 0;
        }
        if (in_array($requested, $options, true)) {
            return $requested;
        }
        $default = (int)($this->settings['expiryDefault'] ?? 24);
        return in_array($default, $options, true) ? $default : $options[0];
    }

    /**
     * Encryption mode for a new secret. Setting "encryptionMode": server, client or selectable
     * (creator chooses, preselection "encryptionModeDefault").
     */
    protected function resolveEncryptionMode(string $requested): string
    {
        $setting = (string)($this->settings['encryptionMode'] ?? self::MODE_SELECTABLE);
        if ($setting === self::MODE_SERVER || $setting === self::MODE_CLIENT) {
            return $setting;
        }
        if ($requested === self::MODE_SERVER || $requested === self::MODE_CLIENT) {
            return $requested;
        }
        return ($this->settings['encryptionModeDefault'] ?? self::MODE_CLIENT) === self::MODE_SERVER ? self::MODE_SERVER : self::MODE_CLIENT;
    }

    private function assignFormSettings(): void
    {
        $expiryOptions = [];
        if ($this->isEnabled('enableExpiry')) {
            foreach ($this->getExpiryOptions() as $hours) {
                $days = intdiv($hours, 24);
                $expiryOptions[] = $hours % 24 === 0
                    ? ['hours' => $hours, 'amount' => $days, 'labelKey' => $days === 1 ? 'tx_secrets_domain_model_secrets.expiry.day' : 'tx_secrets_domain_model_secrets.expiry.days']
                    : ['hours' => $hours, 'amount' => $hours, 'labelKey' => $hours === 1 ? 'tx_secrets_domain_model_secrets.expiry.hour' : 'tx_secrets_domain_model_secrets.expiry.hours'];
            }
        }
        $this->view->assignMultiple([
            'configError' => $this->getServerKey() === null,
            'expiryOptions' => $expiryOptions,
            'expiryDefault' => $expiryOptions === [] ? 0 : $this->resolveExpiryHours(0),
            'enablePassphrase' => $this->isEnabled('enablePassphrase'),
            'encryptionMode' => in_array($this->settings['encryptionMode'] ?? '', [self::MODE_SERVER, self::MODE_CLIENT], true)
                ? $this->settings['encryptionMode']
                : self::MODE_SELECTABLE,
            'encryptionModeDefault' => $this->resolveEncryptionMode(''),
            'clientModeDefault' => $this->resolveEncryptionMode('') === self::MODE_CLIENT,
            'clientMaxLength' => SecretsValidator::MAX_LENGTH,
            'passphraseIterations' => CryptoService::DEFAULT_PASSPHRASE_ITERATIONS,
        ]);
    }

    private function isEnabled(string $setting): bool
    {
        return (bool)(int)($this->settings[$setting] ?? 1);
    }

    /**
     * No technical flash message on validation errors, the form shows the translated errors itself
     */
    protected function getErrorFlashMessage(): bool|string
    {
        return false;
    }

    private function getServerKey(): ?string
    {
        $key = $this->settings['secretkey'] ?? null;
        return is_string($key) && CryptoService::isUsableServerKey($key) ? trim($key) : null;
    }

    /**
     * Token from the one-time link (?secretid=...)
     */
    private function getTokenFromQuery(): string
    {
        $token = $this->request->getQueryParams()['secretid'] ?? '';
        return is_string($token) ? $token : '';
    }

    /**
     * String argument of the plugin namespace (e.g. tx_secrets_show[secretid]), '' if missing or not a string
     */
    private function getStringArgument(string $name): string
    {
        $value = $this->request->hasArgument($name) ? $this->request->getArgument($name) : '';
        return is_string($value) ? $value : '';
    }

    /**
     * @return array{secrets: Secrets, key: string}|null
     */
    private function findSecretForToken(string $token): ?array
    {
        $serverKey = $this->getServerKey();
        if ($serverKey === null) {
            return null;
        }
        $parsed = $this->cryptoService->parseToken($token, $serverKey);
        if ($parsed === null) {
            return null;
        }
        $secrets = $this->secretsRepository->findByUid($parsed['uid']);
        // Expired secrets are already filtered by the "endtime" enable field, which TYPO3 checks
        // with minute precision (SIM_ACCESS_TIME). The explicit check makes the expiry exact.
        if (!$secrets instanceof Secrets || ($secrets->getEndtime() > 0 && $secrets->getEndtime() <= time())) {
            return null;
        }
        return ['secrets' => $secrets, 'key' => $parsed['key']];
    }
}
