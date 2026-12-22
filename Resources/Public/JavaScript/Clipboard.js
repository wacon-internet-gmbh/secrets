/**
 * EXT:secrets - copy buttons without inline JavaScript (works with a Content Security Policy).
 *
 * Usage: <button type="button" data-secrets-copy="id-of-textarea" data-secrets-copied="Copied!">Copy</button>
 */
(function () {
  'use strict';

  function legacyCopy(element) {
    element.focus();
    element.select();
    element.setSelectionRange(0, element.value.length);
    try {
      return document.execCommand('copy');
    } catch (e) {
      return false;
    }
  }

  function showFeedback(button) {
    var copiedLabel = button.getAttribute('data-secrets-copied');
    if (!copiedLabel || button.getAttribute('data-secrets-label')) {
      return;
    }
    button.setAttribute('data-secrets-label', button.textContent);
    button.textContent = copiedLabel;
    window.setTimeout(function () {
      button.textContent = button.getAttribute('data-secrets-label');
      button.removeAttribute('data-secrets-label');
    }, 2000);
  }

  document.addEventListener('click', function (event) {
    var button = event.target.closest ? event.target.closest('[data-secrets-copy]') : null;
    if (!button) {
      return;
    }
    var target = document.getElementById(button.getAttribute('data-secrets-copy'));
    if (!target) {
      return;
    }
    event.preventDefault();

    // The Clipboard API is only available in secure contexts (HTTPS)
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(target.value).then(
        function () { showFeedback(button); },
        function () { if (legacyCopy(target)) { showFeedback(button); } }
      );
    } else if (legacyCopy(target)) {
      showFeedback(button);
    }
  });
})();
