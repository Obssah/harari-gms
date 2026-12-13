/*
 * The adaptive proof-of-work check on the citizen site's forms (ADR-0014;
 * issue #846; Q238). Loaded only on a form the server marked with
 * data-proof-of-work, which holds the challenge address on this site. On
 * submit it fetches a challenge, finds the number whose SHA-256 with the
 * salt gives the challenge, puts the ALTCHA payload in the hidden "altcha"
 * field and sends the form. No cookies, no other origin, nothing kept.
 */
(function () {
  'use strict';

  var form = document.querySelector('form[data-proof-of-work]');
  if (!form || !window.crypto || !window.crypto.subtle || !window.fetch) {
    return;
  }

  function hex(buffer) {
    return Array.prototype.map.call(new Uint8Array(buffer), function (b) {
      return ('0' + b.toString(16)).slice(-2);
    }).join('');
  }

  async function solve(challenge) {
    var encoder = new TextEncoder();
    for (var n = 0; n <= challenge.maxnumber; n++) {
      var digest = await window.crypto.subtle.digest('SHA-256', encoder.encode(challenge.salt + n));
      if (hex(digest) === challenge.challenge) {
        return n;
      }
    }
    return null;
  }

  form.addEventListener('submit', async function (event) {
    var field = form.querySelector('input[name="altcha"]');
    if (!field || field.value !== '') {
      return;
    }
    event.preventDefault();

    var button = form.querySelector('button[type="submit"]');
    if (button) {
      button.disabled = true;
      button.textContent = button.getAttribute('data-checking') || button.textContent;
    }

    try {
      var response = await fetch(form.getAttribute('data-proof-of-work'), { credentials: 'omit', cache: 'no-store' });
      var challenge = await response.json();
      var number = await solve(challenge);
      if (number !== null) {
        field.value = btoa(JSON.stringify({
          algorithm: challenge.algorithm,
          challenge: challenge.challenge,
          number: number,
          salt: challenge.salt,
          signature: challenge.signature
        }));
      }
    } catch (e) {
      field.value = '';
    }

    // Sent either way: without a solution the server answers as before.
    HTMLFormElement.prototype.submit.call(form);
  });
})();
