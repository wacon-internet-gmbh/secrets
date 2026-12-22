<?php

defined('TYPO3') || die();

use TYPO3\CMS\Extbase\Utility\ExtensionUtility;

(static function (): void {
    // Since TYPO3 v13 the plugins are added to the "New content element" wizard automatically
    // (group "plugins"), no page TSconfig is required.
    ExtensionUtility::registerPlugin(
        'secrets',
        'Create',
        'LLL:EXT:secrets/Resources/Private/Language/locallang_db.xlf:tx_secrets_create.name',
        'secrets-plugin-create',
        'plugins',
        'LLL:EXT:secrets/Resources/Private/Language/locallang_db.xlf:tx_secrets_create.description'
    );

    ExtensionUtility::registerPlugin(
        'secrets',
        'Show',
        'LLL:EXT:secrets/Resources/Private/Language/locallang_db.xlf:tx_secrets_show.name',
        'secrets-plugin-show',
        'plugins',
        'LLL:EXT:secrets/Resources/Private/Language/locallang_db.xlf:tx_secrets_show.description'
    );
})();
