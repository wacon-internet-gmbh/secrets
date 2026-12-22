/**
 * EXT:secrets - end-to-end encryption in the browser.
 *
 * The text is encrypted with a random key (AES-256-GCM, Web Crypto API) before the form is sent.
 * The key is only transported in the URL fragment (#...), which browsers never send to the server.
 * An optional passphrase adds a second layer (PBKDF2-SHA256) and never leaves the browser either.
 *
 * Payload: "e2e1." + base64url(header + iv(12) + ciphertext+tag)
 * header:  version(1) + flags(1) [+ iterations(4, big endian) + salt(16) if flag 1 = passphrase]
 * The header is authenticated as additional data of the outer layer.
 * Must stay in sync with \WACON\Secrets\Service\CryptoService::isValidClientPayload().
 */
(function () {
  'use strict';

  var PREFIX = 'e2e1.';
  var VERSION = 1;
  var FLAG_PASSPHRASE = 1;
  var encoder = new TextEncoder();
  var decoder = new TextDecoder();

  function isSupported() {
    return !!(window.crypto && window.crypto.subtle && window.isSecureContext);
  }

  function toBase64Url(bytes) {
    var binary = '';
    for (var i = 0; i < bytes.length; i++) {
      binary += String.fromCharCode(bytes[i]);
    }
    return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  }

  function fromBase64Url(text) {
    if (!/^[A-Za-z0-9_-]+$/.test(text)) {
      throw new Error('Invalid base64url');
    }
    var base64 = text.replace(/-/g, '+').replace(/_/g, '/');
    while (base64.length % 4) {
      base64 += '=';
    }
    var binary = atob(base64);
    var bytes = new Uint8Array(binary.length);
    for (var i = 0; i < binary.length; i++) {
      bytes[i] = binary.charCodeAt(i);
    }
    return bytes;
  }

  function concat(parts) {
    var length = parts.reduce(function (sum, part) { return sum + part.length; }, 0);
    var result = new Uint8Array(length);
    var offset = 0;
    parts.forEach(function (part) {
      result.set(part, offset);
      offset += part.length;
    });
    return result;
  }

  function random(length) {
    return window.crypto.getRandomValues(new Uint8Array(length));
  }

  function importKey(raw) {
    return window.crypto.subtle.importKey('raw', raw, { name: 'AES-GCM' }, false, ['encrypt', 'decrypt']);
  }

  function derivePassphraseKey(passphrase, salt, iterations) {
    return window.crypto.subtle.importKey('raw', encoder.encode(passphrase), 'PBKDF2', false, ['deriveKey'])
      .then(function (baseKey) {
        return window.crypto.subtle.deriveKey(
          { name: 'PBKDF2', hash: 'SHA-256', salt: salt, iterations: iterations },
          baseKey,
          { name: 'AES-GCM', length: 256 },
          false,
          ['encrypt', 'decrypt']
        );
      });
  }

  function aesEncrypt(key, data, additionalData) {
    var iv = random(12);
    var params = { name: 'AES-GCM', iv: iv, tagLength: 128 };
    if (additionalData) {
      params.additionalData = additionalData;
    }
    return window.crypto.subtle.encrypt(params, key, data).then(function (ciphertext) {
      return concat([iv, new Uint8Array(ciphertext)]);
    });
  }

  function aesDecrypt(key, data, additionalData) {
    var params = { name: 'AES-GCM', iv: data.slice(0, 12), tagLength: 128 };
    if (additionalData) {
      params.additionalData = additionalData;
    }
    return window.crypto.subtle.decrypt(params, key, data.slice(12)).then(function (plaintext) {
      return new Uint8Array(plaintext);
    });
  }

  /**
   * @return Promise<{payload: string, key: string}> key is base64url, for the URL fragment
   */
  function encrypt(plaintext, passphrase, iterations) {
    var rawKey = random(32);
    var header;
    var inner;
    if (passphrase) {
      var salt = random(16);
      var iterationBytes = new Uint8Array(4);
      new DataView(iterationBytes.buffer).setUint32(0, iterations);
      header = concat([new Uint8Array([VERSION, FLAG_PASSPHRASE]), iterationBytes, salt]);
      inner = derivePassphraseKey(passphrase, salt, iterations).then(function (key) {
        return aesEncrypt(key, encoder.encode(plaintext));
      });
    } else {
      header = new Uint8Array([VERSION, 0]);
      inner = Promise.resolve(encoder.encode(plaintext));
    }
    return inner.then(function (data) {
      return importKey(rawKey).then(function (key) {
        return aesEncrypt(key, data, header);
      });
    }).then(function (outer) {
      return { payload: PREFIX + toBase64Url(concat([header, outer])), key: toBase64Url(rawKey) };
    });
  }

  function parsePayload(payload) {
    if (payload.indexOf(PREFIX) !== 0) {
      throw new Error('Invalid payload');
    }
    var raw = fromBase64Url(payload.substring(PREFIX.length));
    if (raw.length < 2 || raw[0] !== VERSION) {
      throw new Error('Unsupported payload version');
    }
    var hasPassphrase = (raw[1] & FLAG_PASSPHRASE) !== 0;
    var headerLength = hasPassphrase ? 22 : 2;
    var header = raw.slice(0, headerLength);
    return {
      header: header,
      body: raw.slice(headerLength),
      hasPassphrase: hasPassphrase,
      iterations: hasPassphrase ? new DataView(header.buffer, header.byteOffset + 2, 4).getUint32(0) : 0,
      salt: hasPassphrase ? header.slice(6, 22) : null
    };
  }

  /**
   * @return Promise<string> rejects if key or passphrase are wrong
   */
  function decrypt(payload, keyText, passphrase) {
    var parsed;
    try {
      parsed = parsePayload(payload);
    } catch (e) {
      return Promise.reject(e);
    }
    return importKey(fromBase64Url(keyText))
      .then(function (key) { return aesDecrypt(key, parsed.body, parsed.header); })
      .then(function (data) {
        if (!parsed.hasPassphrase) {
          return data;
        }
        return derivePassphraseKey(passphrase || '', parsed.salt, parsed.iterations).then(function (key) {
          return aesDecrypt(key, data);
        });
      })
      .then(function (data) { return decoder.decode(data); });
  }

  function hasPassphrase(payload) {
    return parsePayload(payload).hasPassphrase;
  }

  function keyFromFragment() {
    var key = window.location.hash.replace(/^#/, '');
    return /^[A-Za-z0-9_-]{43}$/.test(key) ? key : '';
  }

  function removeFragment() {
    if (window.location.hash && window.history && window.history.replaceState) {
      window.history.replaceState(null, '', window.location.pathname + window.location.search);
    }
  }

  function show(element, text) {
    if (!element) {
      return;
    }
    if (typeof text === 'string') {
      element.textContent = text;
    }
    element.hidden = false;
  }

  // All page elements are looked up when they are needed (and the state is re-applied after
  // DOMContentLoaded/load): other scripts of a website may replace elements, e.g. by rewriting
  // the innerHTML of paragraphs, so references taken during initialisation would become stale.

  var fragmentKey = keyFromFragment();
  var reveal = { payload: null, plaintext: null, error: null, needsPassphrase: false, busy: false };

  function message(element, name) {
    return element ? element.getAttribute('data-secrets-msg-' + name) : '';
  }

  // ------------------------------------------------------------ create form

  function createFormMode(form) {
    var setting = form.getAttribute('data-secrets-mode');
    if (setting !== 'selectable') {
      return setting;
    }
    var checked = form.querySelector('input[name$="[mode]"]:checked');
    return checked ? checked.value : 'client';
  }

  function applyCreateForms() {
    document.querySelectorAll('form[data-secrets-form]').forEach(function (form) {
      var textarea = form.querySelector('textarea[name$="[newSecrets][secret]"]');
      // After a server side validation error Extbase would put the payload back into the field
      if (textarea && textarea.value.indexOf(PREFIX) === 0) {
        textarea.value = '';
        textarea.textContent = '';
      }
      if (form.getAttribute('data-secrets-mode') === 'client') {
        if (isSupported()) {
          form.querySelectorAll('[data-secrets-requires-js]').forEach(function (element) {
            element.disabled = false;
          });
        } else {
          show(form.querySelector('[data-secrets-e2e-error]'), message(form, 'unsupported'));
        }
      }
    });
  }

  function onCreateSubmit(event, form) {
    if (createFormMode(form) !== 'client') {
      return;
    }
    event.preventDefault();
    var errorBox = form.querySelector('[data-secrets-e2e-error]');
    if (errorBox) {
      errorBox.hidden = true;
    }
    if (!isSupported()) {
      show(errorBox, message(form, 'unsupported'));
      return;
    }
    var textarea = form.querySelector('textarea[name$="[newSecrets][secret]"]');
    var passphraseInput = form.querySelector('input[name$="[passphrase]"]');
    var maxLength = parseInt(form.getAttribute('data-secrets-max-length') || '10000', 10);
    var iterations = parseInt(form.getAttribute('data-secrets-iterations') || '600000', 10);
    var plaintext = textarea ? textarea.value : '';
    if (plaintext.trim() === '') {
      show(errorBox, message(form, 'empty'));
      return;
    }
    if (Array.from(plaintext).length > maxLength) {
      show(errorBox, message(form, 'too-long'));
      return;
    }
    var submitButtons = form.querySelectorAll('[type="submit"]');
    submitButtons.forEach(function (button) { button.disabled = true; });

    encrypt(plaintext, passphraseInput ? passphraseInput.value : '', iterations).then(function (result) {
      // Neither the plaintext nor the passphrase are sent: remove the names of the fields
      var hidden = document.createElement('input');
      hidden.type = 'hidden';
      hidden.name = textarea.name;
      hidden.value = result.payload;
      textarea.removeAttribute('name');
      if (passphraseInput) {
        passphraseInput.removeAttribute('name');
      }
      form.appendChild(hidden);
      // The fragment survives the redirect after saving, the server never receives it
      form.action = form.action.split('#')[0] + '#' + result.key;
      form.submit();
    }).catch(function () {
      submitButtons.forEach(function (button) { button.disabled = false; });
      show(errorBox, message(form, 'error'));
    });
  }

  // ----------------------------------------------- link after creation

  function applyLinks() {
    document.querySelectorAll('textarea[data-secrets-e2e-link]').forEach(function (textarea) {
      var link = textarea.value.split('#')[0].trim();
      if (!fragmentKey) {
        show(document.querySelector('[data-secrets-e2e-missing]'));
        textarea.value = '';
        textarea.textContent = '';
        return;
      }
      // textContent as well: survives scripts that re-create the element from its HTML
      textarea.value = link + '#' + fragmentKey;
      textarea.textContent = textarea.value;
    });
  }

  // ------------------------------------------------- confirmation page

  function applyRevealForms() {
    document.querySelectorAll('form[data-secrets-e2e-reveal="1"]').forEach(function (form) {
      if (fragmentKey && isSupported()) {
        return;
      }
      form.querySelectorAll('[type="submit"]').forEach(function (button) { button.disabled = true; });
      show(document.querySelector(fragmentKey ? '[data-secrets-e2e-unsupported]' : '[data-secrets-e2e-missing]'));
    });
  }

  function onRevealFormSubmit(event, form) {
    if (!fragmentKey || !isSupported()) {
      // Never consume the secret without the key: it could not be decrypted anyway
      event.preventDefault();
      applyRevealForms();
      return;
    }
    form.action = form.action.split('#')[0] + '#' + fragmentKey;
  }

  // ------------------------------------------------------- reveal page

  function revealContainer() {
    return document.querySelector('[data-secrets-reveal-container]');
  }

  function applyReveal() {
    var container = revealContainer();
    if (!container || reveal.payload === null) {
      return;
    }
    var errorBox = container.querySelector('[data-secrets-e2e-error]');
    var passphraseBox = container.querySelector('[data-secrets-e2e-passphrase]');
    var result = container.querySelector('[data-secrets-e2e-result]');
    if (reveal.error) {
      show(errorBox, message(container, reveal.error));
    } else if (errorBox) {
      errorBox.hidden = true;
    }
    if (passphraseBox) {
      passphraseBox.hidden = !(reveal.needsPassphrase && reveal.plaintext === null);
      passphraseBox.querySelectorAll('button').forEach(function (button) { button.disabled = reveal.busy; });
    }
    if (reveal.plaintext !== null) {
      var output = container.querySelector('textarea');
      if (output) {
        output.value = reveal.plaintext;
        output.textContent = reveal.plaintext;
      }
      show(result);
    }
  }

  function decryptReveal(passphrase) {
    reveal.busy = true;
    applyReveal();
    return decrypt(reveal.payload, fragmentKey, passphrase).then(function (plaintext) {
      reveal.plaintext = plaintext;
      reveal.error = null;
    }).catch(function () {
      reveal.error = reveal.needsPassphrase ? 'wrong' : 'error';
    }).then(function () {
      reveal.busy = false;
      applyReveal();
    });
  }

  function initReveal() {
    var container = document.querySelector('[data-secrets-ciphertext]');
    if (!container) {
      return;
    }
    reveal.payload = container.getAttribute('data-secrets-ciphertext');
    container.removeAttribute('data-secrets-ciphertext');
    container.setAttribute('data-secrets-reveal-container', '1');
    removeFragment();
    if (!fragmentKey) {
      reveal.error = 'missing';
    } else if (!isSupported()) {
      reveal.error = 'unsupported';
    } else {
      try {
        reveal.needsPassphrase = hasPassphrase(reveal.payload);
      } catch (e) {
        reveal.error = 'error';
      }
    }
    applyReveal();
    if (!reveal.error && !reveal.needsPassphrase) {
      decryptReveal('');
    }
  }

  function onPassphraseSubmit(event) {
    var container = revealContainer();
    var box = container ? container.querySelector('[data-secrets-e2e-passphrase]') : null;
    if (!box || reveal.busy || reveal.plaintext !== null) {
      return;
    }
    event.preventDefault();
    var input = box.querySelector('input');
    decryptReveal(input ? input.value : '');
  }

  // ------------------------------------------------------------- wiring

  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!(form instanceof HTMLFormElement)) {
      return;
    }
    if (form.matches('form[data-secrets-form]')) {
      onCreateSubmit(event, form);
    } else if (form.matches('form[data-secrets-e2e-reveal="1"]')) {
      onRevealFormSubmit(event, form);
    }
  });

  document.addEventListener('click', function (event) {
    if (event.target.closest && event.target.closest('[data-secrets-reveal-container] [data-secrets-e2e-passphrase] button')) {
      onPassphraseSubmit(event);
    }
  });

  document.addEventListener('keydown', function (event) {
    if (event.key === 'Enter' && event.target.closest && event.target.closest('[data-secrets-reveal-container] [data-secrets-e2e-passphrase] input')) {
      onPassphraseSubmit(event);
    }
  });

  function applyAll() {
    applyCreateForms();
    applyLinks();
    applyRevealForms();
    applyReveal();
  }

  function init() {
    initReveal();
    if (document.querySelector('textarea[data-secrets-e2e-link]')) {
      // The key is only needed once to complete the link, keep it out of the browser history
      removeFragment();
    }
    applyAll();
    // Re-apply after other scripts of the website had the chance to modify the page
    window.setTimeout(applyAll, 0);
    window.addEventListener('load', applyAll);
  }

  window.TxSecretsE2E = { encrypt: encrypt, decrypt: decrypt, isSupported: isSupported };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    // Deferred script: other DOMContentLoaded handlers may still follow
    init();
    document.addEventListener('DOMContentLoaded', applyAll);
  }
})();
