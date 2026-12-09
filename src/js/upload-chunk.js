/*
 * Upload a pezzi per i form con data-chunk-upload="<url endpoint>".
 * Il reverse proxy accetta richieste fino a 1 MB: il file viene diviso in pezzi
 * da 512 KB inviati uno alla volta; poi il form parte senza il file, con
 * upload_id / upload_parti / upload_nome, e il server lo ricompone.
 */
(function () {
  'use strict';

  var CHUNK = 512 * 1024;

  function hex(bytes) {
    return Array.prototype.map.call(bytes, function (b) {
      return ('0' + b.toString(16)).slice(-2);
    }).join('');
  }

  function nascosto(form, nome, valore) {
    var input = document.createElement('input');
    input.type = 'hidden';
    input.name = nome;
    input.value = valore;
    form.appendChild(input);
  }

  function stato(form, testo, errore) {
    var el = form.querySelector('.chunk-stato');
    if (!el) {
      el = document.createElement('div');
      el.className = 'chunk-stato small mt-2';
      el.setAttribute('role', 'status');
      form.appendChild(el);
    }
    el.className = 'chunk-stato small mt-2 ' + (errore ? 'text-danger' : 'text-muted');
    el.textContent = testo;
  }

  async function invia(form, file, submitter) {
    var url = form.getAttribute('data-chunk-upload');
    var csrf = form.querySelector('input[name="csrf_token"]').value;
    var id = hex(crypto.getRandomValues(new Uint8Array(16)));
    var parti = Math.max(1, Math.ceil(file.size / CHUNK));
    var pulsanti = form.querySelectorAll('button, input[type="submit"]');
    pulsanti.forEach(function (b) { b.disabled = true; });

    try {
      for (var i = 0; i < parti; i++) {
        stato(form, 'Invio del file: ' + Math.round((i / parti) * 100) + '%');
        var dati = new FormData();
        dati.append('csrf_token', csrf);
        dati.append('upload_id', id);
        dati.append('indice', String(i));
        dati.append('totale', String(parti));
        dati.append('chunk', file.slice(i * CHUNK, (i + 1) * CHUNK), 'chunk');
        var risposta = await fetch(url, { method: 'POST', body: dati, credentials: 'same-origin' });
        if (!risposta.ok) {
          var messaggio = 'Invio non riuscito (HTTP ' + risposta.status + ').';
          try { messaggio = (await risposta.json()).errore || messaggio; } catch (e) { /* non JSON */ }
          throw new Error(messaggio);
        }
      }
    } catch (e) {
      pulsanti.forEach(function (b) { b.disabled = false; });
      stato(form, e.message || 'Invio non riuscito.', true);
      return;
    }

    stato(form, 'File inviato, elaborazione in corso…');
    form.querySelectorAll('input[type="file"]').forEach(function (f) { f.disabled = true; });
    nascosto(form, 'upload_id', id);
    nascosto(form, 'upload_parti', String(parti));
    nascosto(form, 'upload_nome', file.name);
    // form.submit() non invia il pulsante premuto: lo aggiungiamo a mano
    if (submitter && submitter.name) {
      nascosto(form, submitter.name, submitter.value || '1');
    }
    form.submit();
  }

  document.querySelectorAll('form[data-chunk-upload]').forEach(function (form) {
    form.addEventListener('submit', function (evento) {
      if (evento.defaultPrevented) {
        return; // es. confirm() annullato
      }
      var input = form.querySelector('input[type="file"]');
      var file = input && input.files && input.files[0];
      if (!file || !window.fetch || !window.crypto) {
        return; // upload normale
      }
      evento.preventDefault();
      invia(form, file, evento.submitter);
    });
  });
})();
