<?php

declare(strict_types=1);

namespace WACON\Secrets\Tests\Functional\Upgrades;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use WACON\Secrets\Upgrades\SecretsListTypeToCTypeUpdate;
use WACON\Secrets\Upgrades\SecretsListTypeToCTypeUpdateV13;

final class SecretsListTypeToCTypeUpdateTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = [
        'install',
        'scheduler',
    ];

    protected array $testExtensionsToLoad = [
        'wacon/secrets',
    ];

    private function isV13(): bool
    {
        return (new Typo3Version())->getMajorVersion() < 14;
    }

    #[Test]
    public function upgradeWizardMatchingTheTypo3VersionIsRegistered(): void
    {
        $registry = $this->get($this->isV13()
            ? \TYPO3\CMS\Install\Updates\UpgradeWizardRegistry::class
            : \TYPO3\CMS\Core\Upgrades\UpgradeWizardRegistry::class);

        self::assertTrue($registry->hasUpgradeWizard('SecretsListTypeToCTypeUpdate'));
        self::assertInstanceOf(
            $this->isV13() ? SecretsListTypeToCTypeUpdateV13::class : SecretsListTypeToCTypeUpdate::class,
            $registry->getUpgradeWizard('SecretsListTypeToCTypeUpdate')
        );
        self::assertSame('Migrates Secrets plugins', $registry->getUpgradeWizard('SecretsListTypeToCTypeUpdate')->getTitle());
    }

    #[Test]
    public function upgradeWizardMigratesListTypePluginsInTypo3V13(): void
    {
        if (!$this->isV13()) {
            self::markTestSkipped('tt_content.list_type no longer exists in TYPO3 v14');
        }
        $this->importCSVDataSet(__DIR__ . '/Fixtures/ListTypePlugins.csv');
        $wizard = $this->get(SecretsListTypeToCTypeUpdateV13::class);

        self::assertTrue($wizard->updateNecessary());
        self::assertTrue($wizard->executeUpdate());

        $rows = $this->get(ConnectionPool::class)->getConnectionForTable('tt_content')
            ->select(['uid', 'CType', 'list_type'], 'tt_content', [], [], ['uid' => 'ASC'])->fetchAllAssociative();
        self::assertSame('secrets_create', $rows[0]['CType']);
        self::assertSame('secrets_show', $rows[1]['CType']);
        self::assertSame('list', $rows[2]['CType'], 'Other plugins are not touched');
        self::assertFalse($wizard->updateNecessary());
    }

    #[Test]
    public function garbageCollectionTaskKnowsTheSecretsTable(): void
    {
        $task = \TYPO3\CMS\Scheduler\Task\TableGarbageCollectionTask::class;
        if ($this->isV13()) {
            $tables = $GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['scheduler']['tasks'][$task]['options']['tables'];
        } else {
            self::assertArrayNotHasKey(
                'tx_secrets_domain_model_secrets',
                $GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['scheduler']['tasks'][$task]['options']['tables'] ?? [],
                'The configuration via TYPO3_CONF_VARS is deprecated in TYPO3 v14'
            );
            $tables = $GLOBALS['TCA']['tx_scheduler_task']['types'][$task]['taskOptions']['tables'];
            self::assertArrayHasKey('sys_log', $tables, 'Core configuration must not be overwritten');
        }

        self::assertSame(['dateField' => 'tstamp', 'expirePeriod' => 14], $tables['tx_secrets_domain_model_secrets']);
    }
}
