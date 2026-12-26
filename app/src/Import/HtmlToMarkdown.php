<?php // app/src/Import/HtmlToMarkdown.php
namespace App\Import;

/** DOMDocument-based converter for the legacy prose tag set. Output feeds the
 *  same App\Markdown render pipeline as new submissions: unknown tags collapse
 *  to text, script/style bodies vanish, javascript: URLs drop, entities decode. */
final class HtmlToMarkdown
{
    /** WordPress prose: strips the wrapper shortcodes post_content carries,
     *  then runs the same converter. Known wrappers lose their brackets and
     *  keep their content (caption keeps image+text, fcnt keeps the note
     *  inline in parentheses); known void shortcodes (gallery, embeds,
     *  Fictioneer's own seventeen) vanish. Unknown shortcodes stay literal
     *  text: mangling an author's [sic] is worse than a leftover bracket. */
    public static function wordpress(string $html): string
    {
        $html = preg_replace('/\[(?:wp_)?caption(?![\w-])[^\]]*\]/i', '', $html) ?? $html;
        $html = preg_replace('/\[\/(?:wp_)?caption(?![\w-])\]/i', '', $html) ?? $html;
        $html = preg_replace('/\[fcnt\](.*?)\[\/fcnt\]/is', ' ($1)', $html) ?? $html;
        $html = preg_replace('/\[(?:gallery|embed|audio|video|playlist|contact-form|fictioneer_[a-z_]+)(?![\w-])[^\]]*\]/i', '', $html) ?? $html;
        return self::convert($html);
    }

    public static function convert(string $html): string
    {
        $html = '<?xml encoding="utf-8"?><body>' . $html . '</body>';
        $doc = new \DOMDocument();
        libxml_use_internal_errors(true);
        if (!$doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        libxml_clear_errors();
        $body = $doc->getElementsByTagName('body')->item(0);
        $out = self::nodes($body);
        // stacked breaks are spacing: one blank line, never a run of empty lines
        $out = preg_replace('/\n[ \t]+(?=\n)/', "\n", $out) ?? $out;
        $out = preg_replace('/  \n(?=\n)/', "\n", $out) ?? $out;
        $out = preg_replace("/\n{3,}/", "\n\n", $out) ?? $out;
        return trim($out) . "\n";
    }

    private static function nodes(?\DOMNode $node): string
    {
        $s = '';
        for ($child = $node?->firstChild; $child !== null; $child = $child->nextSibling) {
            // A break followed by the file's own line end is one line break,
            // not a break and a blank line. A lone line end that closes the
            // parent stays: it is what parts this block from the next.
            $afterBreak = $child instanceof \DOMText && $child->previousSibling instanceof \DOMElement && strtolower($child->previousSibling->tagName) === 'br';
            if ($afterBreak && ($child->nextSibling !== null || trim($child->wholeText) !== '')) {
                $s .= (string) preg_replace('/^[ \t]*\r?\n/', '', self::node($child));
                continue;
            }
            // Lines set one div each (verse): the space between two of them
            // is layout, and the first starts on a line of its own.
            if ($child instanceof \DOMText && trim($child->wholeText) === '' && self::isLine($child->previousSibling) && self::isLine($child->nextSibling)) continue;
            if (self::isLine($child) && self::isLine(self::beside($child, true)) && !self::isLine(self::beside($child, false)) && trim($s) !== '' && !str_ends_with($s, "\n")) $s = rtrim($s, " \t") . "  \n";
            $s .= self::node($child);
        }
        return $s;
    }

    /** A div that holds one run of text and nothing block-shaped. */
    private static function isLine(?\DOMNode $n): bool
    {
        if (!$n instanceof \DOMElement || strtolower($n->tagName) !== 'div' || trim($n->textContent) === '') return false;
        foreach ($n->getElementsByTagName('*') as $el) {
            if (in_array(strtolower($el->tagName), ['div', 'p', 'br', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'ul', 'ol', 'li', 'table', 'hr', 'pre'], true)) return false;
        }
        return true;
    }

    /** The next (or previous) sibling, past the white space between tags. */
    private static function beside(\DOMNode $n, bool $next): ?\DOMNode
    {
        do { $n = $next ? $n->nextSibling : $n->previousSibling; } while ($n instanceof \DOMText && trim($n->wholeText) === '');
        return $n;
    }

    /** Verse set one div a line stays lines of one paragraph. A div that
     *  stands alone is left as it was: text in the flow. */
    private static function div(\DOMElement $n, string $inner): string
    {
        if (!self::isLine($n)) return $inner;
        $before = self::isLine(self::beside($n, false));
        $after = self::isLine(self::beside($n, true));
        if (!$before && !$after) return $inner;
        return trim($inner) . ($after ? "  \n" : "\n\n");
    }

    private static function node(\DOMNode $n): string
    {
        // a star, underscore or backslash in the prose is a character, not a marker
        // Spaces before a line end in the file are layout, never a line break.
        if ($n instanceof \DOMText) return (string) preg_replace(['/[ \t]+(?=\r?\n)/', '/[\\\\*_]/'], ['', '\\\\$0'], str_replace(["\xc2\xa0"], [' '], $n->wholeText));
        if (!$n instanceof \DOMElement) return '';
        $tag = strtolower($n->tagName);
        $inner = self::nodes($n);
        return match ($tag) {
            'p' => trim($inner) . "\n\n",
            'br' => "  \n",
            'i', 'em' => self::mark($inner, '*'),
            'b', 'strong' => self::mark($inner, '**'),
            'u' => self::mark($inner, '_'),
            'hr' => "\n\n---\n\n",
            'blockquote' => $inner === '' ? '' : '> ' . str_replace("\n", "\n> ", trim($inner)) . "\n\n",
            'a' => self::safeUrl($n->getAttribute('href')) === ''
                ? $inner
                : '[' . trim($inner) . '](' . self::safeUrl($n->getAttribute('href')) . ')',
            'img' => self::safeUrl($n->getAttribute('src')) === ''
                ? ''
                : '![' . trim($n->getAttribute('alt')) . '](' . self::safeUrl($n->getAttribute('src')) . ')',
            'script', 'style' => '',
            'li' => '- ' . trim($inner) . "\n",
            'ul', 'ol' => $inner,
            'h1', 'h2', 'h3', 'h4', 'h5', 'h6' => $inner === '' ? '' : self::mark($inner, '**') . "\n\n",
            'del', 's', 'strike' => $inner,
            'sup', 'sub' => $inner,
            'pre' => trim($inner) . "\n\n",
            'table' => self::tableText($n),
            'div' => self::div($n, $inner),
            default => $inner,
        };
    }

    /** Wrap emphasised text in its marker. The renderer pairs markers on one
     *  line only, so a wrapped source line is joined with a space, and each
     *  line of a span that holds a line break or a blank line is marked on
     *  its own. */
    private static function mark(string $inner, string $m): string
    {
        if (trim($inner) === '') return $inner === '' ? '' : ' ';
        $out = '';
        foreach (preg_split('/(  \n|\n{2,})/', trim($inner), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $k => $part) {
            if ($k % 2 === 1) { $out .= $part; continue; }
            $line = trim((string) preg_replace('/\s*\n\s*/', ' ', $part));
            $out .= $line === '' ? '' : $m . $line . $m;
        }
        return $out;
    }

    private static function safeUrl(string $url): string
    {
        return preg_match('#^https?://#i', trim($url)) ? trim($url) : '';
    }

    /** Markdown has no table syntax this flavor renders, so a table becomes
     *  pipe-joined cell lines in one paragraph: readable, honest, lossy. */
    private static function tableText(\DOMElement $table): string
    {
        $rows = [];
        foreach ($table->getElementsByTagName('tr') as $tr) {
            $cells = [];
            foreach ($tr->childNodes as $cell) {
                if ($cell instanceof \DOMElement && in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                    $cells[] = trim(preg_replace('/\s+/', ' ', self::nodes($cell)) ?? '');
                }
            }
            if ($cells !== []) $rows[] = implode(' | ', $cells);
        }
        return $rows === [] ? '' : implode("  \n", $rows) . "\n\n";
    }
}
