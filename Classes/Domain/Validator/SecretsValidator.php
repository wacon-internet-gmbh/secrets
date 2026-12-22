<?php

declare(strict_types=1);

namespace WACON\Secrets\Domain\Validator;

use TYPO3\CMS\Extbase\Validation\Validator\AbstractValidator;
use WACON\Secrets\Domain\Model\Secrets;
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
 * Validates a new secret before it is encrypted and stored.
 *
 * Registered for the "newSecrets" argument in SecretsController::initializeCreateAction().
 */
final class SecretsValidator extends AbstractValidator
{
    /**
     * Maximum length of the plaintext in characters. Even with 4 byte UTF-8 characters the
     * encrypted value (base64 of IV + tag + ciphertext) still fits into the TEXT column (65535 bytes).
     */
    public const MAX_LENGTH = 10000;

    public const ERROR_EMPTY = 1760610001;
    public const ERROR_TOO_LONG = 1760610002;
    public const ERROR_CLIENT_PAYLOAD = 1760610004;

    /**
     * @var array<string, array{0: mixed, 1: string, 2: string}>
     */
    protected $supportedOptions = [
        'clientEncrypted' => [false, 'The secret was encrypted in the browser and must be a valid payload', 'boolean'],
    ];

    protected function isValid(mixed $value): void
    {
        if (!$value instanceof Secrets) {
            $this->addError('The given object is not a secret.', 1760610003);
            return;
        }

        $secret = $value->getSecret();
        if ($this->options['clientEncrypted'] ?? false) {
            // Plaintext checks (empty, length) are done in the browser, the server only sees the payload
            if (!CryptoService::isValidClientPayload($secret)) {
                $this->addErrorForProperty(
                    'secret',
                    $this->translateErrorMessage('tx_secrets_domain_model_secrets.error.client_payload', 'secrets'),
                    self::ERROR_CLIENT_PAYLOAD
                );
            }
            return;
        }
        if (trim($secret) === '') {
            $this->addErrorForProperty(
                'secret',
                $this->translateErrorMessage('tx_secrets_domain_model_secrets.error.empty', 'secrets'),
                self::ERROR_EMPTY
            );
            return;
        }
        if (mb_strlen($secret, 'UTF-8') > self::MAX_LENGTH) {
            $this->addErrorForProperty(
                'secret',
                $this->translateErrorMessage('tx_secrets_domain_model_secrets.error.too_long', 'secrets', [self::MAX_LENGTH]),
                self::ERROR_TOO_LONG,
                [self::MAX_LENGTH]
            );
        }
    }
}
