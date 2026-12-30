/* Kiption enhancement layer, comic module. The server renders both comic
 * layouts complete (anchors turn the pages, a swipe scrolls the strip), so
 * this only adds: arrow keys and tap zones that follow the reading
 * direction, the page remembered per episode on this device, view links
 * that keep the current page, and the progress bar moving as pages turn. It
 * reads page ids, links, and the episode's percent span the server wrote
 * and sends nothing anywhere. The loader appends this file only when the page
 * carries [data-js-module~="comic"], and window.Kip exists before any module
 * runs. */
'use strict';
(function (Kip) {
  if (!Kip) { return; }
  Kip.init(function () {
    var reader = Kip.$('[data-js-module~="comic"]');
    if (!reader) { return; }
    var story = reader.getAttribute('data-comic');
    var strip = Kip.$('.comic-strip', reader);
    var rtl = !!strip && strip.getAttribute('dir') === 'rtl';

    var key = function (article) { return 'kip:comic:' + story + ':' + article.getAttribute('data-episode'); };
    var recall = function (article) {
      try { return window.localStorage.getItem(key(article)); } catch (e) { return null; }
    };
    var keep = function (article, id) {
      try { window.localStorage.setItem(key(article), id); } catch (e) { /* storage refused: nothing to keep */ }
    };

    /* Where the reader is: the slide filling the strip, or the last page
       whose top has passed the middle of the screen. */
    var slides = strip ? Kip.$$('.comic-slide', strip) : [];
    var slideAt = function () {
      var w = strip.clientWidth || 1;
      return Math.min(slides.length - 1, Math.round(Math.abs(strip.scrollLeft) / w));
    };
    var current = function () {
      if (strip) {
        var i = slideAt();
        return { article: strip.closest('.h-entry'), id: slides[i] ? slides[i].id : '' };
      }
      var mid = window.innerHeight / 2, found = null;
      Kip.$$('.comic-page', reader).forEach(function (p) {
        if (p.getBoundingClientRect().top <= mid) { found = p; }
      });
      found = found || Kip.$('.comic-page', reader);
      return found ? { article: found.closest('.h-entry'), id: found.id } : null;
    };

    /* Pages View has no page scroll for the position module to follow, so
       the bar and the percent move here, across the span the server stamped. */
    var bar = strip ? Kip.$('.reader-progress', reader) : null;
    var pct = strip ? Kip.$('.reader-pct', reader) : null;
    var paint = function () {
      if (!bar || slides.length < 2) { return; }
      var start = parseFloat(bar.getAttribute('data-p-start')) || 0;
      var end = parseFloat(bar.getAttribute('data-p-end')) || 0;
      var at = Math.round(start + (end - start) * slideAt() / (slides.length - 1));
      bar.style.setProperty('--p-end', at + '%');
      bar.setAttribute('aria-valuenow', String(at));
      if (pct) { pct.textContent = at + '%'; }
    };

    var queued = false;
    var note = function () {
      if (queued) { return; }
      queued = true;
      window.requestAnimationFrame(function () {
        queued = false;
        var at = current();
        if (at && at.article && at.id) { keep(at.article, at.id); }
        paint();
      });
    };

    /* A link into a page wins; otherwise open where this device left the
       episode. */
    var first = Kip.$('.h-entry', reader);
    var saved = first && !window.location.hash ? recall(first) : null;
    var target = saved ? document.getElementById(saved) : null;
    if (target) { target.scrollIntoView({ block: 'start', inline: 'start' }); }
    paint();
    (strip || window).addEventListener('scroll', note, { passive: true });

    var turn = function (step) {
      var next = slides[slideAt() + step];
      if (next) { next.scrollIntoView({ block: 'nearest', inline: 'start' }); }
    };
    var toward = function (side) { turn((side === 'left') === rtl ? 1 : -1); };

    if (strip) {
      document.addEventListener('keydown', function (e) {
        if (e.metaKey || e.ctrlKey || e.altKey || e.shiftKey || e.defaultPrevented) { return; }
        if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') { return; }
        var el = e.target;
        if (el && el.closest && (el.closest('[role="dialog"]') || el.closest('input, textarea, select'))) { return; }
        if (Kip.$('.sheet:target')) { return; }
        e.preventDefault();
        toward(e.key === 'ArrowLeft' ? 'left' : 'right');
      });
      /* Tap zones: the outer thirds of a page turn it, the middle stays. */
      strip.addEventListener('click', function (e) {
        var el = e.target;
        if (!el || !el.tagName || el.tagName.toLowerCase() !== 'img') { return; }
        var box = strip.getBoundingClientRect();
        var x = (e.clientX - box.left) / (box.width || 1);
        if (x < 1 / 3) { toward('left'); } else if (x > 2 / 3) { toward('right'); }
      });
    }

    /* Switching view keeps the page in hand. */
    Kip.$$('[data-comic-view]', reader).forEach(function (a) {
      a.addEventListener('click', function () {
        var at = current();
        if (!at || !at.article || !at.id) { return; }
        var unit = at.article.closest('.chapter-unit');
        var url = unit && unit.getAttribute('data-read-url');
        if (url) { a.setAttribute('href', url + '?view=' + a.getAttribute('data-comic-view') + '#' + at.id); }
      });
    });
  });
})(window.Kip);
