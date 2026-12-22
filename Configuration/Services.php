<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use TYPO3\CMS\Core\Information\Typo3Version;

return static function (ContainerConfigurator $containerConfigurator): void {
    $services = $containerConfigurator->services();
    $services->defaults()
        ->autowire()
        ->autoconfigure()
        ->private();

    // Only register the upgrade wizard matching the TYPO3 version: the wizard API moved from
    // EXT:install (v13) to EXT:core (v14), the v13 classes are only deprecated aliases in v14.
    $unusedUpgradeWizard = (new Typo3Version())->getMajorVersion() < 14
        ? 'SecretsListTypeToCTypeUpdate.php'
        : 'SecretsListTypeToCTypeUpdateV13.php';

    $services->load('WACON\\Secrets\\', '../Classes/*')
        ->exclude(['../Classes/Upgrades/' . $unusedUpgradeWizard]);
};
