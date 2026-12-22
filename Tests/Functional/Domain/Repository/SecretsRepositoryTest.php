<?php

declare(strict_types=1);

namespace WACON\Secrets\Tests\Functional\Domain\Repository;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\TypoScript\AST\Node\RootNode;
use TYPO3\CMS\Core\TypoScript\FrontendTypoScript;
use TYPO3\CMS\Extbase\Persistence\PersistenceManagerInterface;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use WACON\Secrets\Domain\Model\Secrets;
use WACON\Secrets\Domain\Repository\SecretsRepository;

final class SecretsRepositoryTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'wacon/secrets',
    ];

    private SecretsRepository $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/Fixtures/Secrets.csv');
        $this->subject = $this->get(SecretsRepository::class);
    }

    #[Test]
    public function deletePermanentlyRemovesRecordPhysically(): void
    {
        self::assertTrue($this->subject->deletePermanently(1));

        self::assertSame([2, 5], $this->getAllUids());
    }

    #[Test]
    public function deletePermanentlyAlsoPurgesSoftDeletedRecords(): void
    {
        $this->subject->deletePermanently(2);

        self::assertSame([1, 5], $this->getAllUids());
    }

    #[Test]
    public function deletePermanentlyReturnsFalseIfRecordWasAlreadyDeleted(): void
    {
        self::assertTrue($this->subject->deletePermanently(1));
        self::assertFalse($this->subject->deletePermanently(1));
    }

    #[Test]
    public function deletePermanentlyReturnsFalseForSoftDeletedRecord(): void
    {
        self::assertFalse($this->subject->deletePermanently(3));
    }

    #[Test]
    public function registerFailedAttemptIncrementsCounter(): void
    {
        self::assertSame(1, $this->subject->registerFailedAttempt(1));
        self::assertSame(2, $this->subject->registerFailedAttempt(1));
        self::assertSame(1, $this->subject->registerFailedAttempt(2));
    }

    #[Test]
    public function purgeExpiredRemovesOnlyExpiredSecrets(): void
    {
        self::assertSame(1, $this->subject->purgeExpired());

        self::assertSame([1, 2, 3, 5], $this->getAllUids());
    }

    #[Test]
    public function endtimeIsPersistedAndExpiredSecretsAreNotFoundInFrontend(): void
    {
        $frontendTypoScript = new FrontendTypoScript(new RootNode(), [], [], []);
        $frontendTypoScript->setSetupArray([]);
        $GLOBALS['TYPO3_REQUEST'] = (new ServerRequest('https://example.com/'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_FE)
            ->withAttribute('frontend.typoscript', $frontendTypoScript);

        $secret = new Secrets();
        $secret->setSecret('v2:new');
        $secret->setEndtime(4102444800);
        $this->subject->add($secret);
        $this->get(PersistenceManagerInterface::class)->persistAll();
        $this->get(PersistenceManagerInterface::class)->clearState();

        $row = $this->get(ConnectionPool::class)->getConnectionForTable('tx_secrets_domain_model_secrets')
            ->select(['endtime'], 'tx_secrets_domain_model_secrets', ['uid' => $secret->getUid()])->fetchAssociative();
        self::assertSame(4102444800, (int)$row['endtime']);

        self::assertInstanceOf(Secrets::class, $this->subject->findByUid(5));
        self::assertNull($this->subject->findByUid(4), 'Expired secret must not be found');
    }

    /**
     * @return list<int> uids of all rows, including soft deleted ones
     */
    private function getAllUids(): array
    {
        $queryBuilder = $this->get(ConnectionPool::class)->getQueryBuilderForTable('tx_secrets_domain_model_secrets');
        $queryBuilder->getRestrictions()->removeAll();
        $uids = $queryBuilder->select('uid')
            ->from('tx_secrets_domain_model_secrets')
            ->orderBy('uid')
            ->executeQuery()
            ->fetchFirstColumn();
        return array_map('intval', $uids);
    }
}
