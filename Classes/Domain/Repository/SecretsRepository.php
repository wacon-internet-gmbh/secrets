<?php

declare(strict_types=1);

namespace WACON\Secrets\Domain\Repository;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * This file is part of the "Secrets" Extension for TYPO3 CMS.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 *
 * (c) 2024 Kerstin Schmitt <info@wacon.de>, WACON Internet GmbH
 */

/**
 * The repository for Secrets
 */
class SecretsRepository extends \TYPO3\CMS\Extbase\Persistence\Repository
{
    private const TABLE = 'tx_secrets_domain_model_secrets';

    /**
     * Removes the record physically from the database (no soft delete) and also purges
     * records that were only soft deleted by earlier versions of the extension.
     *
     * @return bool true if the record still existed and was deleted by this call
     */
    public function deletePermanently(int $uid): bool
    {
        $connection = GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable(self::TABLE);
        $affected = $connection->delete(self::TABLE, ['uid' => $uid, 'deleted' => 0]);
        $connection->delete(self::TABLE, ['deleted' => 1]);
        $this->purgeExpired();
        return $affected > 0;
    }

    /**
     * Counts a wrong passphrase for the record and returns the new number of failed attempts
     * (atomic increment, so parallel requests cannot bypass the limit).
     */
    public function registerFailedAttempt(int $uid): int
    {
        $connectionPool = GeneralUtility::makeInstance(ConnectionPool::class);
        $queryBuilder = $connectionPool->getQueryBuilderForTable(self::TABLE);
        $queryBuilder->update(self::TABLE)
            ->set('failed_attempts', $queryBuilder->quoteIdentifier('failed_attempts') . ' + 1', false)
            ->where($queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($uid, Connection::PARAM_INT)))
            ->executeStatement();

        $queryBuilder = $connectionPool->getQueryBuilderForTable(self::TABLE);
        $queryBuilder->getRestrictions()->removeAll();
        return (int)$queryBuilder->select('failed_attempts')
            ->from(self::TABLE)
            ->where($queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($uid, Connection::PARAM_INT)))
            ->executeQuery()
            ->fetchOne();
    }

    /**
     * Physically removes all secrets whose expiry time has passed.
     */
    public function purgeExpired(): int
    {
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable(self::TABLE);
        $queryBuilder->getRestrictions()->removeAll();
        return $queryBuilder->delete(self::TABLE)
            ->where(
                $queryBuilder->expr()->gt('endtime', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
                $queryBuilder->expr()->lt('endtime', $queryBuilder->createNamedParameter(time(), Connection::PARAM_INT))
            )
            ->executeStatement();
    }
}
