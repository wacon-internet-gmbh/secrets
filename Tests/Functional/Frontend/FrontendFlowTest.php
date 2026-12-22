<?php

declare(strict_types=1);

namespace WACON\Secrets\Tests\Functional\Frontend;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\Stream;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use WACON\Secrets\Tests\Unit\Service\CryptoServiceTest;

/**
 * Complete flow in the frontend: create form -> link -> confirmation page -> reveal
 */
final class FrontendFlowTest extends FunctionalTestCase
{
    private const BASE = 'https://website.local';

    protected array $testExtensionsToLoad = [
        'wacon/secrets',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/Fixtures/Pages.csv');

        $sitePath = Environment::getConfigPath() . '/sites/test';
        @mkdir($sitePath, 0777, true);
        file_put_contents($sitePath . '/config.yaml', implode("\n", [
            'rootPageId: 1',
            "base: '" . self::BASE . "/'",
            'languages:',
            '  - languageId: 0',
            "    title: English",
            "    locale: en_US.UTF-8",
            "    base: /",
            '',
        ]));

        $this->get(ConnectionPool::class)->getConnectionForTable('sys_template')->insert('sys_template', [
            'pid' => 1,
            'root' => 1,
            'clear' => 3,
            'constants' => implode("\n", [
                "@import 'EXT:secrets/Configuration/TypoScript/constants.typoscript'",
                'plugin.tx_secrets.settings.secretkey = functional-test-key-0123456789',
                'plugin.tx_secrets.settings.showPid = 2',
                'plugin.tx_secrets.settings.createPid = 1',
                'plugin.tx_secrets.settings.passphraseAttempts = 2',
                'plugin.tx_secrets.persistence.storagePid = 1',
            ]),
            'config' => implode("\n", [
                "@import 'EXT:secrets/Configuration/TypoScript/setup.typoscript'",
                'page = PAGE',
                'page.10 = CONTENT',
                'page.10 {',
                '  table = tt_content',
                '  select.orderBy = sorting',
                '  renderObj = CASE',
                '  renderObj.key.field = CType',
                '  renderObj.secrets_create = EXTBASEPLUGIN',
                '  renderObj.secrets_create.extensionName = Secrets',
                '  renderObj.secrets_create.pluginName = Create',
                '  renderObj.secrets_show = EXTBASEPLUGIN',
                '  renderObj.secrets_show.extensionName = Secrets',
                '  renderObj.secrets_show.pluginName = Show',
                '}',
            ]),
        ]);
    }

    #[Test]
    public function secretCanBeCreatedAndRevealedExactlyOnce(): void
    {
        $link = $this->createSecret('Mein geheimes Passwort', 168);

        // Opening the link (also by a link scanner) does not consume the secret
        $ask = $this->fetch($link);
        self::assertStringContainsString('You can now access the encrypted text', $ask);
        $ask = $this->fetch($link);
        self::assertStringNotContainsString('Mein geheimes Passwort', $ask);
        self::assertStringNotContainsString('id="secret-passphrase"', $ask);

        $reveal = $this->submitForm($ask, 'tx_secrets_show[secretid]');
        self::assertStringContainsString('Mein geheimes Passwort', $reveal);
        self::assertStringContainsString('data-secrets-copy="secretplain"', $reveal);
        self::assertStringContainsString('Clipboard.js', $reveal);

        // Second attempt: gone
        self::assertStringContainsString('link is invalid, has expired or has already been used', $this->fetch($link));
        self::assertStringContainsString('link is invalid, has expired or has already been used', $this->submitForm($ask, 'tx_secrets_show[secretid]'));
        self::assertSame(0, $this->countSecrets());
    }

    #[Test]
    public function createPageShowsExpiryAndPassphraseOptionsAndValidatesInput(): void
    {
        $form = $this->fetch(self::BASE . '/');
        self::assertStringContainsString('name="tx_secrets_create[expiry]"', $form);
        self::assertStringContainsString('<option selected="selected" value="24">1 day</option>', $form);
        self::assertStringContainsString('<option value="168">7 days</option>', $form);
        self::assertStringContainsString('name="tx_secrets_create[passphrase]"', $form);

        $result = $this->submitForm($form, 'tx_secrets_create[newSecrets][secret]', [
            'tx_secrets_create[newSecrets][secret]' => '   ',
        ]);
        self::assertStringContainsString('Please enter the text to be encrypted.', $result);
        self::assertStringNotContainsString('An error occurred', $result);
        self::assertSame(0, $this->countSecrets());
    }

    #[Test]
    public function createdLinkShowsExpiryDateAndStoresEndtime(): void
    {
        $before = time();
        $this->createSecret('abc', 1);

        $row = $this->get(ConnectionPool::class)->getConnectionForTable('tx_secrets_domain_model_secrets')
            ->select(['endtime', 'secret', 'pid'], 'tx_secrets_domain_model_secrets')->fetchAssociative();
        self::assertGreaterThanOrEqual($before + 3600, (int)$row['endtime']);
        self::assertLessThanOrEqual(time() + 3600, (int)$row['endtime']);
        self::assertStringStartsWith('v2:', $row['secret']);
        self::assertSame(1, (int)$row['pid']);
    }

    #[Test]
    public function expiredSecretCannotBeOpened(): void
    {
        $link = $this->createSecret('abc', 1);
        $this->get(ConnectionPool::class)->getConnectionForTable('tx_secrets_domain_model_secrets')
            ->update('tx_secrets_domain_model_secrets', ['endtime' => time() - 1], ['deleted' => 0]);

        self::assertStringContainsString('link is invalid, has expired or has already been used', $this->fetch($link));
    }

    #[Test]
    public function passphraseProtectedSecretNeedsPassphraseAndIsDeletedAfterTooManyAttempts(): void
    {
        $link = $this->createSecret('Mit Passphrase', 24, 'Korrekt Pferd', $listPage);
        self::assertStringContainsString('protected with a passphrase', $listPage);

        $ask = $this->fetch($link);
        self::assertStringContainsString('id="secret-passphrase"', $ask);
        self::assertStringContainsString('Please enter the passphrase', $ask);

        $wrong = $this->submitForm($ask, 'tx_secrets_show[secretid]', ['tx_secrets_show[passphrase]' => 'falsch']);
        self::assertStringContainsString('The passphrase is wrong.', $wrong);
        self::assertStringContainsString('Remaining attempts: 1', $wrong);
        self::assertStringNotContainsString('Mit Passphrase', $wrong);

        $locked = $this->submitForm($wrong, 'tx_secrets_show[secretid]', ['tx_secrets_show[passphrase]' => 'auch falsch']);
        self::assertStringContainsString('Too many wrong passphrase attempts', $locked);
        self::assertSame(0, $this->countSecrets());

        $tooLate = $this->submitForm($ask, 'tx_secrets_show[secretid]', ['tx_secrets_show[passphrase]' => 'Korrekt Pferd']);
        self::assertStringNotContainsString('Mit Passphrase', $tooLate);
    }

    #[Test]
    public function passphraseProtectedSecretIsRevealedWithCorrectPassphrase(): void
    {
        $link = $this->createSecret('Mit Passphrase', 24, 'Korrekt Pferd');
        $ask = $this->fetch($link);

        $wrong = $this->submitForm($ask, 'tx_secrets_show[secretid]', ['tx_secrets_show[passphrase]' => 'falsch']);
        $reveal = $this->submitForm($wrong, 'tx_secrets_show[secretid]', ['tx_secrets_show[passphrase]' => 'Korrekt Pferd']);

        self::assertStringContainsString('Mit Passphrase', $reveal);
        self::assertSame(0, $this->countSecrets());
    }

    #[Test]
    public function createPageOffersEncryptionModeAndLoadsBrowserScript(): void
    {
        $form = $this->fetch(self::BASE . '/');

        self::assertMatchesRegularExpression('/<input[^>]*checked="checked"[^>]*value="client"|<input[^>]*value="client"[^>]*checked="checked"/', $form);
        self::assertStringContainsString('name="tx_secrets_create[mode]"', $form);
        self::assertStringContainsString('data-secrets-form="1"', $form);
        self::assertStringContainsString('data-secrets-mode="selectable"', $form);
        self::assertStringContainsString('E2E.js', $form);
    }

    #[Test]
    public function endToEndEncryptedSecretIsOnlyHandedOutAsCiphertext(): void
    {
        $browserKey = random_bytes(32);
        $payload = CryptoServiceTest::clientEncrypt('Ende zu Ende', $browserKey, 'pw');
        $link = $this->createSecret($payload, 24, 'darf nicht ankommen', $listPage, 'client');

        self::assertStringContainsString('data-secrets-e2e-link="1"', $listPage);
        self::assertStringContainsString('End-to-end encrypted', $listPage);
        self::assertStringContainsString('protected with a passphrase', $listPage);

        $row = $this->get(ConnectionPool::class)->getConnectionForTable('tx_secrets_domain_model_secrets')
            ->select(['secret'], 'tx_secrets_domain_model_secrets')->fetchAssociative();
        self::assertStringStartsWith('v2e:', $row['secret']);
        self::assertStringNotContainsString($payload, $row['secret']);

        $ask = $this->fetch($link);
        self::assertStringContainsString('data-secrets-e2e-reveal="1"', $ask);
        self::assertStringNotContainsString('id="secret-passphrase"', $ask, 'Passphrase is checked in the browser only');

        $reveal = $this->submitForm($ask, 'tx_secrets_show[secretid]');
        self::assertStringContainsString('data-secrets-ciphertext="' . $payload . '"', $reveal);
        self::assertStringNotContainsString('Ende zu Ende', $reveal);
        self::assertSame(0, $this->countSecrets());

        // The browser can decrypt what the server handed out
        self::assertSame('Ende zu Ende', CryptoServiceTest::clientDecrypt($payload, $browserKey, 'pw'));
    }

    #[Test]
    public function plaintextIsRejectedIfBrowserEncryptionWasChosen(): void
    {
        $form = $this->fetch(self::BASE . '/');
        $result = $this->submitForm($form, 'tx_secrets_create[newSecrets][secret]', [
            'tx_secrets_create[newSecrets][secret]' => 'Klartext ohne JavaScript',
            'tx_secrets_create[mode]' => 'client',
        ]);

        self::assertStringContainsString('has to be encrypted in the browser', $result);
        self::assertSame(0, $this->countSecrets());
    }

    /**
     * Fills the create form and returns the one-time link
     */
    private function createSecret(string $text, int $expiry, string $passphrase = '', ?string &$listPage = null, string $mode = 'server'): string
    {
        $form = $this->fetch(self::BASE . '/');
        $values = [
            'tx_secrets_create[newSecrets][secret]' => $text,
            'tx_secrets_create[expiry]' => (string)$expiry,
            'tx_secrets_create[mode]' => $mode,
        ];
        // Like E2E.js: in client mode the passphrase field is not sent
        if ($mode === 'server') {
            $values['tx_secrets_create[passphrase]'] = $passphrase;
        }
        $response = $this->submitFormResponse($form, 'tx_secrets_create[newSecrets][secret]', $values);
        self::assertSame(303, $response->getStatusCode());
        $listPage = $this->fetch($response->getHeaderLine('Location'));

        self::assertStringContainsString('The link is valid until', $listPage);
        $xpath = $this->xpath($listPage);
        $link = trim((string)$xpath->query('//textarea[@id="secretopen"]')->item(0)?->textContent);
        self::assertStringStartsWith(self::BASE . '/show?secretid=v2.', $link);
        foreach ($this->get(ConnectionPool::class)->getConnectionForTable('tx_secrets_domain_model_secrets')->select(['secret'], 'tx_secrets_domain_model_secrets')->fetchFirstColumn() as $stored) {
            self::assertStringNotContainsString($text, (string)$stored, 'Plaintext must not be stored');
        }
        return $link;
    }

    private function fetch(string $url): string
    {
        $url = str_starts_with($url, '/') ? self::BASE . $url : $url;
        $response = $this->executeFrontendSubRequest(new InternalRequest($url));
        self::assertSame(200, $response->getStatusCode(), "GET " . $url . "\n" . substr(strip_tags((string)$response->getBody()), 0, 600));
        return (string)$response->getBody();
    }

    /**
     * Submits the form containing the field $fieldName with all its hidden fields plus $values
     */
    private function submitForm(string $html, string $fieldName, array $values = []): string
    {
        $response = $this->submitFormResponse($html, $fieldName, $values);
        if ($response->getStatusCode() === 303) {
            return $this->fetch($response->getHeaderLine('Location'));
        }
        self::assertSame(200, $response->getStatusCode());
        return (string)$response->getBody();
    }

    private function submitFormResponse(string $html, string $fieldName, array $values): ResponseInterface
    {
        $xpath = $this->xpath($html);
        $form = $xpath->query('//form[.//*[@name="' . $fieldName . '"]]')->item(0);
        self::assertNotNull($form, 'Form with field ' . $fieldName . ' not found');
        self::assertSame('post', strtolower($form->getAttribute('method')));

        $body = [];
        foreach ($xpath->query('.//input[@type="hidden"]', $form) as $input) {
            $body[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        $stream = new Stream('php://temp', 'rw');
        $stream->write(http_build_query(array_merge($body, $values)));

        $action = html_entity_decode($form->getAttribute('action'));
        $url = str_starts_with($action, 'http') ? $action : self::BASE . $action;
        $request = (new InternalRequest($url))->withMethod('POST')->withBody($stream);
        return $this->executeFrontendSubRequest($request);
    }

    private function xpath(string $html): \DOMXPath
    {
        $document = new \DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        return new \DOMXPath($document);
    }

    private function countSecrets(): int
    {
        $queryBuilder = $this->get(ConnectionPool::class)->getQueryBuilderForTable('tx_secrets_domain_model_secrets');
        $queryBuilder->getRestrictions()->removeAll();
        return (int)$queryBuilder->count('uid')->from('tx_secrets_domain_model_secrets')->executeQuery()->fetchOne();
    }
}
