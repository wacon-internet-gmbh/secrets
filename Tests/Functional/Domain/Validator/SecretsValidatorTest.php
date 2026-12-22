<?php

declare(strict_types=1);

namespace WACON\Secrets\Tests\Functional\Domain\Validator;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Extbase\Validation\ValidatorResolver;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use WACON\Secrets\Domain\Model\Secrets;
use WACON\Secrets\Domain\Validator\SecretsValidator;

final class SecretsValidatorTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'wacon/secrets',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->create('default');
    }

    public static function invalidSecretsDataProvider(): array
    {
        return [
            'empty' => ['', SecretsValidator::ERROR_EMPTY, 'Please enter the text to be encrypted.'],
            'only whitespace' => [" \n\t ", SecretsValidator::ERROR_EMPTY, 'Please enter the text to be encrypted.'],
            'too long' => [str_repeat('a', SecretsValidator::MAX_LENGTH + 1), SecretsValidator::ERROR_TOO_LONG, 'The text is too long (maximum 10000 characters).'],
        ];
    }

    #[Test]
    #[DataProvider('invalidSecretsDataProvider')]
    public function invalidSecretsAreRejectedWithTranslatedMessage(string $secret, int $expectedCode, string $expectedMessage): void
    {
        $errors = $this->validate($secret)->forProperty('secret')->getErrors();

        self::assertCount(1, $errors);
        self::assertSame($expectedCode, $errors[0]->getCode());
        self::assertSame($expectedMessage, $errors[0]->getMessage());
    }

    public static function validSecretsDataProvider(): array
    {
        return [
            'password' => ['S3cr3t!'],
            'multi line with umlauts' => ["Zugang: Müller\nPasswort: Äöü ß"],
            'maximum length' => [str_repeat('a', SecretsValidator::MAX_LENGTH)],
            'maximum length with 4 byte characters' => [str_repeat('😀', SecretsValidator::MAX_LENGTH)],
        ];
    }

    #[Test]
    #[DataProvider('validSecretsDataProvider')]
    public function validSecretsAreAccepted(string $secret): void
    {
        self::assertFalse($this->validate($secret)->hasErrors());
    }

    #[Test]
    public function encryptedValueOfLongestSecretFitsIntoTextColumn(): void
    {
        $crypto = new \WACON\Secrets\Service\CryptoService();
        $stored = $crypto->encryptSecret(str_repeat('😀', SecretsValidator::MAX_LENGTH), $crypto->generateSecretKey());

        self::assertLessThanOrEqual(65535, strlen($stored));
    }

    #[Test]
    public function clientModeAcceptsOnlyBrowserPayloads(): void
    {
        $validator = $this->get(ValidatorResolver::class)->createValidator(SecretsValidator::class, ['clientEncrypted' => true]);
        $model = new Secrets();

        $model->setSecret(\WACON\Secrets\Tests\Unit\Service\CryptoServiceTest::clientEncrypt(str_repeat('a', 20000), random_bytes(32)));
        self::assertFalse($validator->validate($model)->hasErrors(), 'Length of the plaintext is checked in the browser');

        $model->setSecret('Klartext');
        $errors = $validator->validate($model)->forProperty('secret')->getErrors();
        self::assertCount(1, $errors);
        self::assertSame(SecretsValidator::ERROR_CLIENT_PAYLOAD, $errors[0]->getCode());
        self::assertStringContainsString('has to be encrypted in the browser', $errors[0]->getMessage());
    }

    #[Test]
    public function nonSecretObjectsAreRejected(): void
    {
        $validator = $this->get(ValidatorResolver::class)->createValidator(SecretsValidator::class);

        self::assertTrue($validator->validate(new \stdClass())->hasErrors());
    }

    private function validate(string $secret): \TYPO3\CMS\Extbase\Error\Result
    {
        $model = new Secrets();
        $model->setSecret($secret);
        return $this->get(ValidatorResolver::class)->createValidator(SecretsValidator::class)->validate($model);
    }
}
