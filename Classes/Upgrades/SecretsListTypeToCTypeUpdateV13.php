<?php

declare(strict_types=1);

namespace WACON\Secrets\Upgrades;

use TYPO3\CMS\Install\Attribute\UpgradeWizard;
use TYPO3\CMS\Install\Updates\AbstractListTypeToCTypeUpdate;

/**
 * Upgrade wizard for TYPO3 v13 (classes in EXT:install, moved to EXT:core in v14).
 * Remove this class when support for TYPO3 v13 is dropped.
 */
#[UpgradeWizard('SecretsListTypeToCTypeUpdate')]
final class SecretsListTypeToCTypeUpdateV13 extends AbstractListTypeToCTypeUpdate
{
    use ListTypeToCTypeMappingTrait;
}
