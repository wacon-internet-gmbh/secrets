## Version 4.0.1
- [BUGFIX] Upgrade wizard (list_type -> CType) also works in TYPO3 v13 (separate wizard class for the EXT:install API, Configuration/Services.php registers the one matching the TYPO3 version)
- [TASK] Table garbage collection task: TCA based configuration for TYPO3 v14 (TYPO3_CONF_VARS only for v13, deprecated in v14)
- [TASK] Remove leftovers: Extension Builder files, outdated documentation configuration, CSH language file, unused partial and icons, composer "replace" of typo3-ter/secrets
- [TASK] Remove empty ext_tables.php (deprecated in TYPO3 v14.3)

## Version 4.0.0
BREAKING: an individual secret key (plugin.tx_secrets.settings.secretkey, min. 16 characters) is required. Run the database analyzer after the update.

- [BUGFIX] E2E.js: look up form fields on use, so the browser encryption also works when other scripts of the website re-create page elements ("Please enter the text" although a text was entered)
- [FEATURE] Optional end-to-end encryption in the browser (Web Crypto API): key only in the URL fragment, the server never sees text, key or passphrase; setting encryptionMode = selectable (default) / client / server
- [TASK] Field "secret" is now MEDIUMTEXT (database analyzer)
- [FEATURE] Optional expiry time selectable in the create form (options and default via settings, max. 14 days)
- [FEATURE] Optional passphrase: never stored, the text is additionally encrypted with a PBKDF2-derived key; secret is deleted after too many wrong attempts (configurable)
- [BUGFIX] Redirect after create is propagated as response (no longer depends on header() calls)
- [TASK] Frontend functional tests for the complete create/reveal flow
- [SECURITY] Remove publicly reachable delete action (anyone could delete secrets by uid)
- [SECURITY] Remove shipped default secret key; plugin refuses to work until an individual key is set (BREAKING)
- [SECURITY] New encryption format v2 (AES-256-GCM, random 32 byte key per secret, HKDF-derived link key); v1 links stay readable
- [SECURITY] Delete a secret only after successful decryption and physically remove it from the database
- [SECURITY] Plaintext is no longer written to the database before encryption
- [BUGFIX] TypeError when show/ask is called without or with an array parameter
- [BUGFIX] Undefined variable in list action, link box only shown after creating a secret
- [BUGFIX] Redirect after create uses 303 instead of 307 (no re-POST of the plaintext)
- [BUGFIX] Validate new secrets (not empty, max. 10000 characters) and show translated errors on the create page
- [SECURITY] Secret is only revealed via POST button on the confirmation page; GET requests (link scanners) no longer consume it
- [TASK] Copy buttons without inline JavaScript (CSP compatible), Clipboard API with fallback
- [TASK] Remove page.tsconfig: plugins are added to the content element wizard automatically (group "plugins"), translated titles/descriptions
- [TASK] TCA: remove language fields without language configuration from showitem
- [TASK] All controller actions return ResponseInterface
- [TASK] Rewrite unit and functional tests for TYPO3 13/14 (testing-framework ^8.2 || ^9.0, PHPUnit attributes)
- [BUGFIX] Message when calling the decrypt action without parameters
## Version 2.1.0
- [FEATURE] Add site set configuration

