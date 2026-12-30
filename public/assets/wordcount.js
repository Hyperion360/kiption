/* Kiption enhancement layer, word count. The same rule as
 * App\Markdown::wordCount in PHP: a word is a run of letters, digits and
 * marks, joined across an apostrophe (straight or curly) or hyphen. Link
 * syntax, scene breaks and emphasis markers do not count. The parity test
 * reads tests/fixtures/wordcount.json to keep the two in step. */
'use strict';
(function (root, factory) {
  var api = factory();
  if (typeof module !== 'undefined' && module.exports) { module.exports = api; }
  if (root.Kip) { root.Kip.wordCount = api.wordCount; root.Kip.pageCount = api.pageCount; }
})(typeof window !== 'undefined' ? window : globalThis, function () {
  var WORD = /[\p{L}\p{N}\p{M}]+(?:['\u2019-][\p{L}\p{N}\p{M}]+)*/gu;

  function wordCount(md) {
    var t = String(md).replace(/\r\n?/g, '\n');
    t = t.replace(/^\s*(?:-{3,}|\*{3,}|_{3,})\s*$/gm, ' ');
    t = t.replace(/!?\[([^\]]*)\]\((?:https?:\/\/[^\s)]+|\/uploads\/[0-9a-f]{16}\.(?:png|jpe?g|webp|gif))\)/g, '$1');
    var m = t.match(WORD);
    return m ? m.length : 0;
  }

  /* A comic's page count: its Markdown images, as App\Comic::pagesSql counts them. */
  function pageCount(md) { return String(md).split('![').length - 1; }

  return { wordCount: wordCount, pageCount: pageCount };
});
