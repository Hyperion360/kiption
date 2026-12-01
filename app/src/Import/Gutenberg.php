<?php // app/src/Import/Gutenberg.php
namespace App\Import;

/** Turns a Project Gutenberg EPUB's spine documents into chapters.
 *
 *  A Gutenberg book is not laid out one chapter per document. The first
 *  document holds the licence header, then the title page, often the table
 *  of contents and sometimes the first chapter. The last holds the final
 *  chapter and the full licence. A short book packs several chapters into
 *  each document. So the documents are read as one stream: the licence
 *  blocks come out, the stream splits at the book's chapter headings, and
 *  the title page and contents lists are dropped.
 *
 *  Every rule keys on Gutenberg's own markup (the pg-header and pg-footer
 *  ids, the pg-boilerplate class, pginternal links), never on prose, and
 *  none of it runs unless a document carries the pg-header block. */
final class Gutenberg
{
    /** A section with fewer prose words than this is a stray heading, a
     *  dedication or an epigraph, not a chapter of its own. */
    private const SMALL = 40;

    /** An untitled passage under this many words (a dedication, a notice,
     *  an epigraph) opens the chapter after it instead of standing alone. */
    private const FRONT = 200;

    /** A heading with fewer words than this under it ("Part Two", with a
     *  one-line motto) is a divider, shown above the chapter after it. */
    private const STRAY = 25;

    /** Before the first chapter, an untitled passage or one under the
     *  book's main title is the title page when it is shorter than this. */
    private const TITLE_PAGE = 600;

    /** A contents or illustrations list that carries no links is known by
     *  its heading alone, so a longer passage under that heading is kept. */
    private const LIST_MAX = 2500;

    /** @param list<string> $docs raw spine documents */
    public static function matches(array $docs): bool
    {
        foreach ($docs as $xhtml) {
            if (self::matchesDoc($xhtml)) { return true; }
        }
        return false;
    }

    /** The cheap per-document gate: the pg-header block plus the pg-boilerplate
     *  class, no parse. The importer runs it document by document so the verdict
     *  is known before any archive is held in memory. */
    public static function matchesDoc(string $xhtml): bool
    {
        return (bool) preg_match('~\bid=(["\'])pg-header\1~', $xhtml) && str_contains($xhtml, 'pg-boilerplate');
    }

    /** @param list<string> $docs raw spine documents, in reading order
     *  @param string $author the book's dc:creator, when known: a front passage headed by a byline or the author's name is the title page, not a chapter
     *  @param list<string>|null $removed filled with one line per removed section, for the import report
     *  @return list<array{title:string,html:string}> */
    public static function sections(array $docs, string $bookTitle, ?array &$removed = null, string $author = ''): array
    {
        $book = self::key($bookTitle);
        $parsed = [];
        $wrapper = '';
        $levels = [1 => 0, 2 => 0, 3 => 0];
        foreach ($docs as $xhtml) {
            $front = (bool) preg_match('~\bid=(["\'])pg-header\1~', $xhtml);
            $read = self::blocks($xhtml);
            $blocks = $read['blocks'];
            foreach ($blocks as $b) {
                if ($b['level'] >= 1 && $b['level'] <= 3 && !self::names($b['text'], $book)) { $levels[$b['level']]++; }
            }
            $headed = $blocks !== [] && $blocks[0]['level'] > 0;
            $parsed[] = ['front' => $front, 'blocks' => $blocks, 'opens' => $headed || ($read['opens'] && ($read['wrapper'] === '' || $read['wrapper'] !== $wrapper))];
            if ($blocks !== []) { $wrapper = $read['wrapper']; }
        }
        // A few older transcriptions set "Chapter II. Tom's early life." as a
        // plain paragraph. When the book has next to no real headings, those
        // lines are its chapter headings.
        $plain = 0;
        foreach ($parsed as $doc) {
            foreach ($doc['blocks'] as $b) { $plain += self::plainHeading($b) ? 1 : 0; }
        }
        if ($plain >= 3 && array_sum($levels) < $plain) {
            foreach ($parsed as $d => $doc) {
                foreach ($doc['blocks'] as $i => $b) {
                    if (!self::plainHeading($b)) { continue; }
                    $text = self::text2($b['text']);
                    $parsed[$d]['blocks'][$i] = self::block(2, $text, '', 0, 0);
                    $levels[2]++;
                }
                $parsed[$d]['opens'] = $parsed[$d]['opens'] || ($parsed[$d]['blocks'] !== [] && $parsed[$d]['blocks'][0]['level'] > 0);
            }
        }
        // The level the book uses most is its chapter level; a tie goes to the larger heading.
        $chapterLevel = 2;
        foreach ([1, 2, 3] as $l) {
            if ($levels[$l] > $levels[$chapterLevel]) { $chapterLevel = $l; }
        }

        $raw = [];
        foreach ($parsed as $doc) {
            $current = (!$doc['opens'] && !$doc['front'] && $raw !== [] && $raw[count($raw) - 1]['words'] > 0) ? array_pop($raw) : null; // a cut document carries on the chapter before it
            $foot = count($doc['blocks']) - 1;
            foreach ($doc['blocks'] as $i => $b) {
                $starts = $b['level'] >= 1 && $b['level'] <= $chapterLevel;
                // The book's name printed again at the foot of a chapter's file is a running title.
                if ($i === $foot && !$starts && $b['level'] > 0 && $current !== null && $current['words'] > 0 && self::names($b['text'], $book)) { continue; }
                if ($current === null || ($starts && ($current['words'] > 0 || $current['contents'] || $b['level'] <= $current['level']))) {
                    if ($current !== null) { $raw[] = $current; }
                    $current = ['front' => $doc['front'], 'heads' => [], 'level' => 9, 'body' => [], 'words' => 0, 'links' => 0, 'linkWords' => 0, 'contents' => false, 'bookHead' => ''];
                }
                // A smaller heading that opens an untitled passage is that passage's title.
                if ($b['level'] > 0 && $current['words'] === 0 && ($b['level'] <= $chapterLevel || ($current['heads'] === [] && $current['body'] === [] && $b['text'] !== ''))) {
                    $current['level'] = min($current['level'], $b['level']);
                    if (self::names($b['text'], $book)) { $current['bookHead'] = $b['text']; } elseif ($b['text'] !== '') { $current['heads'][] = $b['text']; }
                    continue;
                }
                if ($b['contents']) {
                    $current['contents'] = true;
                    continue;
                }
                $current['body'][] = $b['html'];
                $current['words'] += $b['words'];
                $current['links'] += $b['links'];
                $current['linkWords'] += $b['linkWords'];
            }
            if ($current !== null) { $raw[] = $current; }
        }

        $removed = [];
        $note = static function (string $why, array $s) use (&$removed): void {
            $removed[] = sprintf('%s (%d words)%s', $why, $s['words'], $s['heads'] === [] ? '' : ': ' . mb_substr(implode(' / ', $s['heads']), 0, 80));
        };
        $out = [];
        $carry = [];      // headings of a heading-only section ("Part One"), shown above the next chapter
        $carryBody = [];  // a short untitled passage (a dedication), shown the same way
        $titlePage = true;
        $act = '';
        $part = '';       // the part, book or volume heading the current chapters sit under
        foreach ($raw as $s) {
            $isContents = $s['links'] >= 5 && $s['linkWords'] * 2 >= $s['words'];
            if ($isContents || ($s['contents'] && $s['words'] < self::SMALL)) {
                $note('contents list', $s);
                continue; // heading and all
            }
            if ($s['heads'] !== [] && $s['words'] < self::LIST_MAX && preg_match('/^(table of contents|contents|list of illustrations|illustrations)$/', trim((string) preg_replace('/[^a-z]+/', ' ', mb_strtolower(end($s['heads'])))))) {
                $note('contents list', $s);
                continue; // one that carries no links
            }
            // A headed section is a chapter, however short: poetry and story
            // collections start their first piece inside the header document
            // under an h1 of its own. Only an untitled passage, or one headed
            // by a byline or the author's name ("By Herman Melville", holding
            // the edition's notes), reads as the title page.
            if ($s['front'] && $titlePage && ($s['words'] < self::SMALL
                    || ($s['words'] < self::TITLE_PAGE && ($s['heads'] === [] || self::furniture($s['heads'], $author))))) {
                $note('title page', $s);
                continue; // title, byline, publisher's line, the edition's own note
            }
            if ($s['words'] >= self::SMALL) { $titlePage = false; }
            if ($s['words'] < self::STRAY && $s['heads'] !== []) {
                foreach ($s['heads'] as $h) { $carry[] = $h; }
                foreach ($s['body'] as $h) { $carryBody[] = $h; }
                continue;
            }
            if ($s['heads'] === [] && $s['words'] < self::FRONT) {
                foreach ($s['body'] as $h) { $carryBody[] = $h; }
                continue;
            }
            $heads = array_merge($carry, $s['heads']);
            // A passage headed only by the book's own name keeps that name; the first passage of a book takes it too.
            $title = $heads === [] ? ($s['bookHead'] !== '' ? $s['bookHead'] : ($out === [] ? $bookTitle : '')) : (string) array_pop($heads);
            // A play's scenes restart at one in every act, so a scene's title names its act.
            foreach (array_merge($heads, [$title]) as $h) {
                if (preg_match('/^act\s+([ivx]+|\d+|[a-z]+)\.?$/iu', $h)) { $act = rtrim($h, '.'); }
            }
            if ($act !== '' && preg_match('/^scene\b/iu', $title)) {
                $heads = array_values(array_filter($heads, static fn (string $h): bool => rtrim($h, '.') !== $act));
                $title = $act . ', ' . $title;
            }
            $lead = '';
            foreach ($heads as $h) {
                $lead .= '<p><strong>' . htmlspecialchars($h, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</strong></p>';
            }
            if ($heads !== []) { $part = rtrim((string) end($heads), '.'); }
            $out[] = ['title' => $title, 'part' => $part, 'html' => implode('', $carryBody) . $lead . implode('', $s['body'])];
            $carry = [];
            $carryBody = [];
        }
        if (($carry !== [] || $carryBody !== []) && $out !== []) {
            $tail = implode('', $carryBody);
            foreach ($carry as $h) {
                $tail .= '<p><strong>' . htmlspecialchars($h, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</strong></p>';
            }
            $out[count($out) - 1]['html'] .= $tail;
        }
        // Chapters restart at one in every part, so a chapter name the book
        // uses twice also names its part.
        $seen = array_count_values(array_map(static fn (array $o): string => self::key($o['title']), $out));
        $paired = array_count_values(array_map(static fn (array $o): string => self::key($o['part']) . '|' . self::key($o['title']), $out));
        // (only where the part tells the two apart: two fables of one name in one collection stay as they are)
        $told = static fn (array $o): bool => $o['title'] !== '' && $o['part'] !== '' && $seen[self::key($o['title'])] > 1 && $paired[self::key($o['part']) . '|' . self::key($o['title'])] === 1;
        $numbered = [];
        foreach ($out as $o) {
            if ($told($o)) { $numbered[$o['part']] = true; }
        }
        $sections = [];
        foreach ($out as $o) {
            // a bare number in such a part takes the part too, so one part reads the same all the way down
            $bare = isset($numbered[$o['part']]) && preg_match('/^((chapter|letter|canto|section|stave)\s+)?([ivxlcdm]+|\d+)\.?$/iu', $o['title']);
            $sections[] = ['title' => ($told($o) || $bare) ? $o['part'] . ', ' . $o['title'] : $o['title'], 'html' => $o['html']];
        }
        return $sections;
    }

    /** One document as a flat run of blocks, licence blocks and page
     *  numbers removed. A wrapper that holds a heading is opened up, so
     *  every heading is a block of its own wherever the markup nested it.
     *  @return array{blocks:list<array{level:int,text:string,html:string,words:int,links:int,linkWords:int,contents:bool}>,opens:bool,wrapper:string} */
    private static function blocks(string $xhtml): array
    {
        if (preg_match('~<body[^>]*>(.*)</body>~is', $xhtml, $b)) { $xhtml = $b[1]; }
        $doc = new \DOMDocument();
        libxml_use_internal_errors(true);
        $ok = $doc->loadHTML('<?xml encoding="utf-8"?><body>' . $xhtml . '</body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        if (!$ok) { return ['blocks' => [], 'opens' => false, 'wrapper' => '']; }
        $xp = new \DOMXPath($doc);
        $cls = static fn (string $c): string => 'contains(concat(" ", normalize-space(@class), " "), " ' . $c . ' ")';
        $drop = '//*[@id="pg-header" or @id="pg-footer" or ' . $cls('pg-boilerplate') . ' or ' . $cls('x-ebookmaker-pageno') . ' or ' . $cls('pagenum') . ' or ' . $cls('pageno') . ' or ' . $cls('linenum') . ']';
        // The edition's own closing box ("Transcriber's Notes: new cover art
        // is granted to the public domain") sits right above the licence.
        // (An empty self-closed div between the two parses as the licence's parent, hence the climb.)
        $at = $xp->query('//*[@id="pg-footer"]')->item(0);
        while ($at !== null && $at->nodeName !== 'body') {
            $before = $at->previousSibling;
            while ($before !== null && self::text($before) === '') { $before = $before->previousSibling; }
            if ($before === null) { $at = $at->parentNode; continue; }
            $text = self::text($before);
            if ($before instanceof \DOMElement && preg_match('/^Transcriber(\'|\x{2019})?s?\s+Notes?/iu', $text) && self::words($text) < 150) { $before->parentNode?->removeChild($before); }
            break;
        }
        foreach (iterator_to_array($xp->query($drop) ?: []) as $node) {
            $node->parentNode?->removeChild($node);
        }
        // A marginal note set between the lines of a poem has no margin to
        // sit in here: it becomes a short italic paragraph of its own.
        foreach (iterator_to_array($xp->query('//span[' . $cls('sidenote') . '][not(ancestor::p)]') ?: []) as $note) {
            if (self::text($note) === '') { $note->parentNode?->removeChild($note); continue; }
            $para = $doc->createElement('p');
            $italic = $doc->createElement('i');
            while ($note->firstChild !== null) { $italic->appendChild($note->firstChild); }
            $para->appendChild($italic);
            $note->parentNode?->replaceChild($para, $note);
        }
        // Under a picture the illustrated edition links to the full-size
        // scan. With the picture gone the link is one stray word.
        foreach (iterator_to_array($xp->query('//div[normalize-space(.) = "Original"][.//a[not(@href)]][preceding-sibling::*[1][starts-with(@class, "fig")]]') ?: []) as $link) {
            $link->parentNode?->removeChild($link);
        }
        // The no-images edition leaves each picture's alt text in a span. A
        // one-letter span is a drop capital, the first letter of a sentence.
        foreach (iterator_to_array($xp->query('//span[starts-with(@id, "img_images_")]') ?: []) as $node) {
            if (mb_strlen(trim($node->textContent)) <= 2) { continue; }
            $heading = $xp->query('ancestor::*[self::h1 or self::h2 or self::h3][1]', $node)->item(0);
            if ($heading !== null && self::text($heading) === self::text($node)) { continue; } // a heading set as a picture: the alt text is the heading
            $node->parentNode?->removeChild($node);
        }
        $out = [];
        $body = $doc->getElementsByTagName('body')->item(0);
        if ($body === null) { return ['blocks' => [], 'opens' => false, 'wrapper' => '']; }
        self::flatten($doc, $xp, $body, $out);
        // Gutenberg starts a new document at each chapter wrapper, and cuts an
        // over-long one wherever the size limit falls. A document that opens
        // with neither a chapter wrapper nor a heading is the cut kind. So is
        // one that reopens the wrapper it was cut from, which keeps its id.
        $first = $xp->query('/html/body/body/*[1] | /html/body/*[1]')->item(0);
        $wrapper = $first instanceof \DOMElement && preg_match('/(^|\s)chapter(\s|$)/', $first->getAttribute('class'));
        return ['blocks' => $out, 'opens' => ($out !== [] && $out[0]['level'] > 0) || $wrapper, 'wrapper' => $wrapper ? $first->getAttribute('id') : ''];
    }

    private static function flatten(\DOMDocument $doc, \DOMXPath $xp, \DOMNode $node, array &$out): void
    {
        for ($child = $node->firstChild; $child !== null; $child = $child->nextSibling) {
            if ($child instanceof \DOMText) {
                if (trim($child->wholeText) !== '') {
                    $out[] = self::block(0, $child->wholeText, htmlspecialchars($child->wholeText, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 0, 0);
                }
                continue;
            }
            if (!$child instanceof \DOMElement) { continue; }
            $tag = strtolower($child->tagName);
            if (preg_match('/^h([1-6])$/', $tag, $m)) {
                foreach (iterator_to_array($xp->query('.//*[' . 'contains(concat(" ", normalize-space(@class), " "), " caption ")' . ']', $child) ?: []) as $caption) {
                    $caption->parentNode?->removeChild($caption); // an illustration's caption set inside the heading
                }
                $text = self::text($child);
                $out[] = self::block((int) $m[1], $text, (string) $doc->saveHTML($child), 0, 0);
                continue;
            }
            if ($xp->query('.//h1|.//h2|.//h3', $child)->length > 0) {
                self::flatten($doc, $xp, $child, $out);
                continue;
            }
            $links = 0;
            $linkWords = 0;
            foreach ($xp->query('.//a[contains(concat(" ", normalize-space(@class), " "), " pginternal ")]', $child) ?: [] as $a) {
                $links++;
                $linkWords += self::words($a->textContent);
            }
            $out[] = self::block(0, $child->textContent, (string) $doc->saveHTML($child), $links, $linkWords);
        }
    }

    private static function block(int $level, string $text, string $html, int $links, int $linkWords): array
    {
        $words = $level > 0 ? 0 : self::words($text);
        return [
            'level' => $level,
            'text' => $text,
            'html' => $html,
            'words' => $words,
            'links' => $links,
            'linkWords' => $linkWords,
            // a list, table or line made of links into the book is a contents entry
            'contents' => $level === 0 && $links > 0 && $words > 0 && $linkWords * 10 >= $words * 6,
        ];
    }

    private static function text(\DOMNode $n): string
    {
        return self::text2($n->textContent);
    }

    private static function text2(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace("\xc2\xa0", ' ', $text)));
    }

    /** A one-line paragraph that reads "Chapter IV. ..." or "CHAPTER 4". */
    private static function plainHeading(array $b): bool
    {
        return $b['level'] === 0 && $b['links'] === 0 && $b['words'] > 0 && $b['words'] <= 14
            && (bool) preg_match('/^\s*chapter\s+([ivxlc]+|\d+)\b/iu', str_replace("\xc2\xa0", ' ', $b['text']));
    }

    private static function words(string $text): int
    {
        return (int) preg_match_all('/[\p{L}\p{N}]+/u', $text);
    }

    /** Letters and digits only, lower case: "Treasure Island" and "TREASURE ISLAND." are the same title. */
    private static function key(string $text): string
    {
        return mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $text));
    }

    /** True when a heading is the book's own name: all of it, or the short
     *  name a long catalogue title opens with ("Aesop's Fables; a new translation"). */
    private static function names(string $heading, string $book): bool
    {
        $key = self::key($heading);
        return $key !== '' && ($key === $book || (mb_strlen($key) >= 6 && str_starts_with($book, $key)));
    }

    /** True when one of the section's headings is title-page furniture: a
     *  credit line ("by Herman Melville", "Translated by John Ormsby") or the
     *  author's own name ("CHARLES DICKENS" above the title page's remains).
     *  A name match needs a whole-head equality or a surname run of five or
     *  more letters inside the heading, so "Poe" never lights up inside
     *  "hope". Gated on the book's creator, so a book without one keeps
     *  whatever its headings say. */
    private static function furniture(array $heads, string $author): bool
    {
        $who = self::key($author);
        foreach ($heads as $h) {
            if (preg_match('/^(translated\s+)?by\s+\S/iu', trim($h))) { return true; }
            if ($who === '') { continue; }
            $key = self::key($h);
            if ($key !== '' && ($key === $who || (mb_strlen($who) >= 5 && str_contains($key, $who)))) { return true; }
        }
        return false;
    }
}
