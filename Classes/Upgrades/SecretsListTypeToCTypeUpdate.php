<?php

declare(strict_types=1);

namespace WACON\Secrets\Upgrades;

use TYPO3\CMS\Core\Attribute\UpgradeWizard;
use TYPO3\CMS\Core\Upgrades\AbstractListTypeToCTypeUpdate;

/**
 * Upgrade wizard for TYPO3 v14 (classes in EXT:core).
 * For TYPO3 v13 see SecretsListTypeToCTypeUpdateV13. Only the class matching the installed
 * TYPO3 version can be loaded, the other one is skipped by the dependency injection container.
 */
#[UpgradeWizard('SecretsListTypeToCTypeUpdate')]
final class SecretsListTypeToCTypeUpdate extends AbstractListTypeToCTypeUpdate
{
    use ListTypeToCTypeMappingTrait;
}
