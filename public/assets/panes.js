/* Kiption enhancement layer, panes module. On the desktop reader the
 * Contents and Text panels sit beside the chapter, and the top bar's two
 * controls collapse and restore them: the panel and its grid column go
 * away, the text re-centers, and the control stops reading pressed. The
 * bytes stay script-free (both panels open, both controls pressed, plain
 * #contents and #text links), so a reader without script keeps the open
 * panels. Below the desktop width, and in focus mode, the same links open
 * the overlay sheets; a second tap on the link of a sheet that is already
 * open closes it, the same #sheet-close move Escape makes in keys.js. The
 * state is per page view: nothing is stored, so cached pages stay cached. */
'use strict';
(function (Kip) {
  if (!Kip) { return; }
  Kip.init(function () {
    var reader = Kip.$('[data-js-module~="panes"]');
    if (!reader) { return; }
    Kip.$$('.rt-ctl[href="#contents"], .rt-ctl[href="#text"]', reader).forEach(function (a) {
      /* A disclosure button now, not a jump link: Space activates it too. */
      a.setAttribute('role', 'button');
      a.setAttribute('aria-controls', a.getAttribute('href').slice(1));
      a.setAttribute('aria-expanded', 'true');
      a.addEventListener('keydown', function (e) {
        if (e.key === ' ') { e.preventDefault(); a.click(); }
      });
    });
    /* The Contents list opens on the chapter being read, not on chapter I:
       the current row scrolls to the middle of whichever box scrolls it
       (the desktop panel or the open sheet), and only when it is out of
       view, so a reader browsing the list is never yanked back. */
    var contents = document.getElementById('contents');
    var showCurrent = function () {
      var row = contents && Kip.$('li.is-current', contents);
      if (!row) { return; }
      var box = row.parentNode;
      while (box && box !== document.body && !(box.scrollHeight > box.clientHeight + 1 && /auto|scroll/.test(getComputedStyle(box).overflowY))) { box = box.parentNode; }
      if (!box || box === document.body) { return; }
      var b = box.getBoundingClientRect(), r = row.getBoundingClientRect();
      if (r.top >= b.top && r.bottom <= b.bottom) { return; }
      box.scrollTop += r.top - b.top - (box.clientHeight - r.height) / 2;
    };
    showCurrent();
    window.addEventListener('hashchange', function () { if (window.location.hash === '#contents') { showCurrent(); } });
    /* infinite scroll moves .is-current as the next chapter comes up; other
       class changes in the list (hover, read state) never scroll it */
    if (contents && window.MutationObserver) {
      var shown = Kip.$('li.is-current', contents);
      new MutationObserver(function () {
        var row = Kip.$('li.is-current', contents);
        if (row && row !== shown) { shown = row; showCurrent(); }
      }).observe(contents, { subtree: true, attributes: true, attributeFilter: ['class'] });
    }
    document.addEventListener('click', function (e) {
      if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) { return; }
      var a = e.target && e.target.closest ? e.target.closest('a[href="#contents"], a[href="#text"]') : null;
      if (!a) { return; }
      var id = a.getAttribute('href').slice(1);
      var panel = document.getElementById(id);
      if (!panel) { return; }
      if (a.classList.contains('rt-ctl')) {
        e.preventDefault();
        var closed = reader.classList.toggle('no-' + id);
        a.classList.toggle('is-open', !closed);
        a.setAttribute('aria-expanded', closed ? 'false' : 'true');
        if (!closed && id === 'contents') { showCurrent(); } /* infinite scroll may have moved on while it was shut */
        return;
      }
      if (panel.matches(':target')) { e.preventDefault(); window.location.hash = 'sheet-close'; }
    });
  });
})(window.Kip);
