/* Kiption enhancement layer, Epigraph loader. Mounts the vendored Epigraph
 * editor (epigraph.js) over a chapter textarea marked epigraph-boot. The
 * textarea stays the form field that is submitted; if the editor is missing
 * or fails to start, the textarea is left visible and the page works as it
 * does with scripting off. */
'use strict';
(function (root, factory) {
  var api = factory();
  if (typeof module !== 'undefined' && module.exports) { module.exports = api; }
  if (root.document && typeof root.addEventListener === 'function') {
    var run = function () { api.init(root.document, root); };
    if (root.document.readyState === 'loading') { root.document.addEventListener('DOMContentLoaded', run); } else { run(); }
  }
})(typeof window !== 'undefined' ? window : globalThis, function () {
  /* The editor's mode button asks for Formatted mode and drops the answer.
   * A chapter that holds markup Formatted mode cannot show is "blocked", and
   * one whose markup it would rewrite (a "* * *" scene break becomes "---")
   * waits for "review". Either way the click did nothing visible, so say why
   * and, for a rewrite, let the writer choose. Nothing converts unasked. */
  function explainMode(doc, box, api) {
    if (!api || typeof api.mode !== 'function' || typeof api.review !== 'function') { return; }
    var wrap = box.nextElementSibling;
    var button = wrap && wrap.querySelector ? wrap.querySelector('.epigraph-mode') : null;
    if (!button) { return; }
    var labels = {};
    try { labels = JSON.parse(box.getAttribute('data-writer-labels') || '{}') || {}; } catch (e) { labels = {}; }
    var note = doc.createElement('div');
    note.className = 'epigraph-mode-note';
    note.setAttribute('role', 'status');
    note.hidden = true;
    button.after(note);
    var clear = function () { note.hidden = true; note.replaceChildren(); };
    var action = function (text, cls, run) {
      var b = doc.createElement('button');
      b.type = 'button';
      b.className = cls;
      b.textContent = text;
      b.addEventListener('click', function () { run(); clear(); });
      return b;
    };
    /* Registered after the editor's own handler, so the mode is settled. */
    var explain = function () {
      clear();
      if (api.mode() === 'rich') { return; }
      var text = doc.createElement('p');
      if (typeof api.blocker === 'function' && api.blocker()) {
        text.textContent = labels.modeBlocked || '';
        note.append(text);
      } else if (api.review()) {
        text.textContent = labels.modeReview || '';
        note.append(text,
          action(labels.convert || '', 'btn-primary', function () { api.acceptConversion(); if (typeof api.focus === 'function') { api.focus(); } }),
          action(labels.keepSource || '', 'btn-secondary', function () { api.cancelConversion(); if (typeof api.focus === 'function') { api.focus(); } }));
      } else {
        return;
      }
      note.hidden = false;
      /* A keyboard writer cannot see the note appear, so put focus on the first answer. */
      var first = note.querySelector('button');
      if (first && first.focus) { first.focus(); }
    };
    button.addEventListener('click', explain);
    /* The editor's own Ctrl or Cmd + / shortcut toggles without clicking the button, so it needs the same explanation. */
    if (wrap.addEventListener) {
      wrap.addEventListener('keydown', function (e) {
        if ((e.metaKey || e.ctrlKey) && !e.shiftKey && !e.altKey && e.key === '/') { explain(); }
      }, false);
    }
  }

  /* Comic pages usually come from a phone's photo library, where there is
   * nothing to paste or drag: a button opens the file picker and hands the
   * files to the editor. Built here so the scriptless form stays as it was. */
  function addPages(doc, box, api, choice, isComic) {
    var label = box.getAttribute ? box.getAttribute('data-epigraph-add-pages') : null;
    if (!label || !api || typeof api.addImages !== 'function' || (!choice && !isComic())) { return; }
    var wrap = doc.createElement('div');
    wrap.className = 'epigraph-add';
    var button = doc.createElement('button');
    button.type = 'button';
    button.className = 'ed-btn';
    button.textContent = label;
    var input = doc.createElement('input');
    input.type = 'file';
    input.multiple = true;
    input.accept = 'image/png,image/jpeg,image/webp,image/gif';
    input.hidden = true;
    button.addEventListener('click', function () { input.click(); });
    input.addEventListener('change', function () {
      var files = Array.prototype.slice.call(input.files || []);
      input.value = '';
      if (files.length) { api.addImages(files); }
    });
    wrap.append(button, input);
    var show = function () { wrap.hidden = !isComic(); };
    show();
    if (choice) { choice.addEventListener('change', show); }
    /* Outside the textarea's label, so a tap on the button is only that. */
    ((box.closest && box.closest('label')) || box).before(wrap);
  }

  function init(doc, win) {
    var editor = win.EpigraphAuthor;
    if (!editor || typeof editor.mount !== 'function') { return 0; }
    var mounted = 0;
    Array.prototype.forEach.call(doc.querySelectorAll('textarea[data-js-module~="epigraph-boot"]'), function (box) {
      try {
        /* Images are on only when the server says so: it renders the upload
         * address and token onto the textarea when the site allows them. */
        var uploadUrl = box.getAttribute ? box.getAttribute('data-epigraph-upload-url') : null;
        var token = box.getAttribute ? box.getAttribute('data-epigraph-csrf') : null;
        var images = !!(uploadUrl && token);
        /* The story form's Comic field answers live while it is on the page. */
        var choice = box.form && box.form.elements ? box.form.elements.namedItem('comic_view') : null;
        var isComic = function () {
          return choice ? choice.value !== '' : !!(box.getAttribute && box.getAttribute('data-epigraph-comic') !== null);
        };
        var options = {
          imagesAllowed: images,
          /* A comic page needs no description; the reader names it by episode and page. */
          imageAltRequired: function () { return !isComic(); },
          /* The editor cancelled the submit, so the page must stop waiting for it. */
          onSaveRefused: function () {
            if (typeof win.CustomEvent === 'function') { box.dispatchEvent(new win.CustomEvent('kip-submit-refused', { bubbles: true })); }
          },
          /* The word count and draft modules listen for input on the textarea. */
          onChange: function () { box.dispatchEvent(new win.Event('input', { bubbles: true })); }
        };
        if (images) {
          options.imageLibrary = { uploadUrl: uploadUrl, csrfToken: token };
          /* The server's intake cap, before it shrinks the image; junk or zero leaves the editor's own default. */
          var maxBytes = parseInt(box.getAttribute('data-epigraph-max-bytes') || '', 10);
          if (maxBytes > 0) { options.imageMaxBytes = maxBytes; }
        } else {
          var offNote = box.getAttribute ? box.getAttribute('data-epigraph-images-off') : null;
          if (offNote) { options.imagesOffMessage = offNote; }
        }
        var api = editor.mount(box, options);
        mounted += 1;
        /* The page chrome (preview, selection count) drives the editor through its API. */
        box.kipEpigraph = api;
        explainMode(doc, box, api);
        if (images) { addPages(doc, box, api, choice, isComic); }
        if (typeof win.CustomEvent === 'function') { box.dispatchEvent(new win.CustomEvent('epigraph-ready', { bubbles: true })); }
      } catch (e) {
        box.hidden = false;
      }
    });
    return mounted;
  }
  return { init: init };
});
