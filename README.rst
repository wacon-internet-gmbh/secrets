==================================================
WACON Secrets
==================================================


secrets is used to encrypt messages and share them as a one-time link. The extension is suitable for organizations that place particular emphasis on security and trustworthiness. Since all communication takes place via your own web server, no third-party tools from servers whose location is not known (DSGVO) are necessary. Your own domain name in the link is more trustworthy and makes a more professional impression.

Minimal Dependencies
====================
* TYPO3 CMS 13.4 or 14 for Secrets 4.x
* TYPO3 CMS 12.4 or 13.4 for Secrets 2.x


Quick Install Guide
===================

1. Installation
--------------------------------------------

1.1. Download the extension secrets from the TYPO3 Repository or GitHub. Install the extension and activate it with the extension manager.

1.2 Installation with composer
composer req wacon/secrets

2. Configuration
--------------------------------------------

2.1. Add the site set "Secrets" to your site configuration (or include the TypoScript template "Secrets" in your root template)

2.2. **Set your own secret key** (``plugin.tx_secrets.settings.secretkey``, at least 16 random characters).
The plugins do not work without an individual key.

2.3. Use a separate storage folder and set its id (``plugin.tx_secrets.persistence.storagePid``)

2.4. Insert the plugin "Create Secret" on a page and set its id (``createPid``)

2.5. Insert the plugin "Show Secret" on another page and set its id (``showPid``)

2.6. Optional: add the scheduler task "Table garbage collection" for ``tx_secrets_domain_model_secrets`` to remove unread secrets after 14 days


3. Settings
--------------------------------------------

All settings are available as site settings (site set "Secrets") or TypoScript constants ``plugin.tx_secrets.settings.*``.

==================== =========== ===============================================================
Setting              Default     Description
==================== =========== ===============================================================
secretkey            (empty)     Required. Individual random key, at least 16 characters
showPid              1           Page with the plugin "Show Secret"
createPid            1           Page with the plugin "Create Secret"
enableExpiry         1           Let the creator choose how long the link is valid
expiryOptions        1,24,168    Selectable expiry times in hours (max. 336 = 14 days)
expiryDefault        24          Preselected expiry time in hours
enablePassphrase     1           Allow an additional passphrase. It is never stored on the server,
                                 the text is encrypted with a key derived from it (PBKDF2-SHA256)
passphraseAttempts   5           Wrong passphrase attempts before the secret is deleted (0 = unlimited,
                                 server encryption only)
encryptionMode       selectable  selectable = the creator chooses, client = only in the browser,
                                 server = only on the server
encryptionModeDefault client     Preselected encryption if selectable
==================== =========== ===============================================================


4. Encryption in the browser (end-to-end)
--------------------------------------------

With ``client`` the text is encrypted in the browser (Web Crypto API, AES-256-GCM) before the form is sent.
The key is only part of the link after the ``#`` sign, which browsers never send to the server. An optional
passphrase is applied in the browser as well (PBKDF2-SHA256). The server only stores and hands out the
encrypted data once and never sees the text, the key or the passphrase.

* Requires JavaScript and HTTPS.
* The server cannot count wrong passphrases: whoever gets hold of the link first can try passphrases
  offline – choose a strong passphrase. The recipient notices this, because the link is used up then.
* With ``server`` everything works without JavaScript, the text is encrypted and decrypted on the server.


5. Upgrade from 3.x
--------------------------------------------

* The formerly shipped default secret key is no longer accepted. Set an individual key – links created with the old key stop working.
* Run the database analyzer (new field ``failed_attempts``, field ``secret`` is now MEDIUMTEXT).
* Links created with version 3.x stay readable until they expire.


Find more information on our website
-------

https://www.wacon.de/typo3-service/secrets.html
