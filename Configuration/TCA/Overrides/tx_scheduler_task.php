<?php

defined('TYPO3') || die();

// Scheduler task "Table garbage collection" (TYPO3 v14+, TCA based task configuration):
// removes secrets that were never opened after 14 days. TYPO3 v13 is configured in ext_localconf.php
if (isset($GLOBALS['TCA']['tx_scheduler_task']['types'][\TYPO3\CMS\Scheduler\Task\TableGarbageCollectionTask::class])) {
    $GLOBALS['TCA']['tx_scheduler_task']['types'][\TYPO3\CMS\Scheduler\Task\TableGarbageCollectionTask::class]['taskOptions']['tables']['tx_secrets_domain_model_secrets'] = [
        'dateField' => 'tstamp',
        'expirePeriod' => 14,
    ];
}
