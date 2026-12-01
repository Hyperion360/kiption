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
        return;
      }
      if (panel.matches(':target')) { e.preventDefault(); window.location.hash = 'sheet-close'; }
    });
  });
})(window.Kip);
