<?php
defined('TYPO3') || die();

use \TYPO3\CMS\Extbase\Utility\ExtensionUtility;
use \WACON\Secrets\Controller\SecretsController;

(static function() {
    ExtensionUtility::configurePlugin(
        'secrets',
        'Create',
        [
            SecretsController::class => 'new, create,list'
        ],
        // non-cacheable actions
        [
            SecretsController::class => 'create,list'
        ],
        ExtensionUtility::PLUGIN_TYPE_CONTENT_ELEMENT,
    );

    ExtensionUtility::configurePlugin(
        'secrets',
        'Show',
        [
            SecretsController::class => 'ask, show'
        ],
        // non-cacheable actions
        [
            SecretsController::class => 'ask, show',
     
        ],   
        ExtensionUtility::PLUGIN_TYPE_CONTENT_ELEMENT,
    );


    

})();

// Scheduler task "Table garbage collection": removes secrets that were never opened after 14 days.
// TYPO3 v14+ is configured in Configuration/TCA/Overrides/tx_scheduler_task.php
if ((new \TYPO3\CMS\Core\Information\Typo3Version())->getMajorVersion() < 14) {
    $GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['scheduler']['tasks'][\TYPO3\CMS\Scheduler\Task\TableGarbageCollectionTask::class]['options']['tables']['tx_secrets_domain_model_secrets'] = [
        'dateField' => 'tstamp',
        'expirePeriod' => 14,
    ];
}
