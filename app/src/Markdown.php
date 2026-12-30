<?php // app/src/Markdown.php
namespace App;

final class Markdown
{
    /** An http(s) address that may hold one level of balanced parentheses, as in https://x.com/a_(b). */
    public const WEB_URL = 'https?:\/\/(?:[^\s()]++|\([^\s()]*+\))++'; // possessive: a long address must not exhaust the JIT stack
    /** The only local image destination: a personal-library upload. */
    public const LOCAL_IMAGE = '\/uploads\/[0-9a-f]{16}\.(?:png|jpe?g|webp|gif)';

    /** The editor's scene break spelling. Epigraph rewrites "* * *", "***", "_ _ _" and "- - -" to "---" when it opens a
     *  chapter, so a chapter stored with the other spellings used to open in Source. The editor page shows this spelling
     *  as its baseline instead, so the text matches what Epigraph writes and the page is not dirty. Only a break that
     *  stands alone after a blank line (or at the top) is touched, outside fenced code; "---" straight under a text line
     *  would turn that line into a heading, so such a break stays as written. Line endings are kept. Rendering is the same
     *  either way: every spelling is an hr. */
    public static function normalizeSceneBreaks(string $md): string
    {
        if (!preg_match('/^ {0,3}(?:[*_-][ \t]*){3,}\r?$/m', $md)) return $md;
        $parts = preg_split('/(\r\n|\n|\r)/', $md, -1, PREG_SPLIT_DELIM_CAPTURE);
        $fence = null;
        $blankBefore = true;
        for ($i = 0, $n = count($parts); $i < $n; $i += 2) {
            $line = $parts[$i];
            if (preg_match('/^ {0,3}(`{3,}|~{3,})/', $line, $m)) {
                if ($fence === null) $fence = $m[1][0];
                elseif ($fence === $m[1][0]) $fence = null;
                $blankBefore = false;
                continue;
            }
            if ($fence === null && $blankBefore && preg_match('/^ {0,3}(?:(?:\*[ \t]*){3,}|(?:_[ \t]*){3,}|(?:-[ \t]*){3,})$/', $line) === 1 && $line !== '---') {
                $parts[$i] = '---';
            }
            $blankBefore = trim($line) === '';
        }
        return implode('', $parts);
    }

    /** Prose subset. Raw HTML does not exist in this flavor: every non-marker
     *  character is escaped, so stored content cannot carry markup. */
    public static function render(string $md, bool $blocks = false, ?bool $localImages = null): string
    {
        $md = str_replace(["\r\n", "\r"], "\n", $md);
        $md = trim($md);
        if ($md === '') return '';
        $out = '';
        foreach (preg_split('/\n{2,}/', $md) ?: [] as $block) {
            $block = trim($block);
            if ($block === '') continue;
            if (preg_match('/^(?:-{3,}|\*{3,}|_{3,})$/', $block)) {
                $out .= "<hr>\n";
                continue;
            }
            $lines = explode("\n", $block);
            // Owner messages only ($blocks): headings and lists. Never on story
            // text, where a line starting "- " is dialogue, not a list.
            if ($blocks && ($html = self::structured($lines)) !== null) {
                $out .= $html;
                continue;
            }
            if ($lines[0] !== '' && $lines[0][0] === '>') {
                $quoted = implode("\n", array_map(static fn(string $l): string => preg_replace('/^>\s?/', '', $l) ?? '', $lines));
                $out .= '<blockquote>' . rtrim(self::inline($quoted, $localImages)) . "</blockquote>\n";
                continue;
            }
            $out .= self::inline($block, $localImages);
        }
        return $out;
    }

    /** One block as a heading or a bullet or numbered list, else null.
     *  @param list<string> $lines */
    private static function structured(array $lines): ?string
    {
        if (count($lines) === 1 && preg_match('/^(#{1,3})\s+(.+)$/', $lines[0], $m) === 1) {
            $tag = 'h' . (strlen($m[1]) + 1);
            return '<' . $tag . '>' . self::inlineText($m[2]) . '</' . $tag . ">\n";
        }
        foreach (['ul' => '/^[-*]\s+(.*)$/', 'ol' => '/^\d+[.)]\s+(.*)$/'] as $tag => $re) {
            $items = [];
            foreach ($lines as $l) {
                if (preg_match($re, $l, $m) !== 1) {
                    $items = [];
                    break;
                }
                $items[] = '<li>' . self::inlineText($m[1]) . '</li>';
            }
            if ($items !== []) return '<' . $tag . ">\n" . implode("\n", $items) . '</' . $tag . ">\n";
        }
        return null;
    }

    /** Escape + apply inline markers to one paragraph's text; wraps in <p>. */
    private static function inline(string $text, ?bool $localImages = null): string
    {
        return '<p>' . self::inlineText($text, $localImages) . "</p>\n";
    }

    private static function inlineText(string $text, ?bool $localImages = null): string
    {
        // Protect the link/image constructs (their addresses must never see
        // emphasis), then format and escape everything else, then
        // re-materialize them: this ordering is what makes raw HTML impossible.
        $tokens = [];
        $text = preg_replace_callback(
            $localImages === null
                ? '/(!?)\[([^\]]*)\]\((' . self::WEB_URL . ')\)/'
                : '/(!?)\[([^\]]*)\]\((' . self::WEB_URL . '|' . self::LOCAL_IMAGE . ')\)/',
            static function (array $m) use (&$tokens): string {
                $tokens[] = $m;
                return "\x00" . (count($tokens) - 1) . "\x00";
            },
            $text
        ) ?? $text;
        $safe = self::format($text);
        foreach ($tokens as $i => $m) {
            $label = self::format($m[2]);
            $url = htmlspecialchars($m[3], ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
            $local = $m[3][0] === '/';
            $replacement = $local
                ? ($m[1] === '!'
                    ? ($localImages === true ? '<img src="' . $url . '" alt="' . strip_tags($label) . '">' : strip_tags($label))
                    : '[' . $label . '](' . $url . ')')
                : ($m[1] === '!'
                ? '<img src="' . $url . '" alt="' . strip_tags($label) . '">'
                : (str_starts_with($m[3], 'https://')
                    ? '<a href="' . $url . '" rel="noopener nofollow ugc">' . $label . '</a>'
                    : '[' . $label . '](' . $url . ')'));
            $safe = str_replace("\x00{$i}\x00", $replacement, $safe);
        }
        return $safe;
    }

    /** Escape one run of text and apply the emphasis markers. A backslash
     *  before *, _ or another backslash makes that character literal. An
     *  underscore only marks emphasis at a word edge, so snake_case_word
     *  stays as written. */
    private static function format(string $text): string
    {
        $literal = [];
        $text = preg_replace_callback('/\\\\([*_\\\\])/', static function (array $m) use (&$literal): string {
            $literal[] = $m[1];
            return "\x01" . (count($literal) - 1) . "\x01";
        }, $text) ?? $text;
        $safe = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $safe = preg_replace('/\*\*([^*\n]+)\*\*/', '<strong>$1</strong>', $safe) ?? $safe;
        $safe = preg_replace('/(?<!\*)\*([^*\n]+)\*(?!\*)/', '<em>$1</em>', $safe) ?? $safe;
        $safe = preg_replace('/(?<![\p{L}\p{N}_])_(?!\s)([^_\n]*[^_\s])_(?![\p{L}\p{N}_])/u', '<em>$1</em>', $safe) ?? $safe;
        $safe = preg_replace('/ {2,}\n/', "<br>\n", $safe) ?? $safe; // two trailing spaces: a kept line break (verse, addresses, imported <br>)
        foreach ($literal as $i => $ch) {
            $safe = str_replace("\x01{$i}\x01", $ch, $safe);
        }
        return $safe;
    }

    /** Words in the markdown source, markup syntax and scene breaks excluded.
     *  A word is a run of letters, digits and marks, joined across an
     *  apostrophe (straight or curly) or hyphen, so "don’t" is one word and
     *  Cyrillic or accented text counts like English. public/assets/wordcount.js
     *  is the same rule; tests/fixtures/wordcount.json keeps the two equal. */
    public static function wordCount(string $md): int
    {
        $t = str_replace(["\r\n", "\r"], "\n", $md);
        $t = preg_replace('/^\s*(?:-{3,}|\*{3,}|_{3,})\s*$/m', ' ', $t) ?? $t;
        $t = preg_replace('/(!?)\[([^\]]*)\]\((?:https?:\/\/[^\s)]+|' . self::LOCAL_IMAGE . ')\)/', '$2', $t) ?? $t;
        $n = preg_match_all('/[\p{L}\p{N}\p{M}]+(?:[\'\x{2019}\-][\p{L}\p{N}\p{M}]+)*/u', $t);
        return $n === false ? str_word_count(trim(str_replace(['*', '_', '`'], ' ', $t))) : $n;
    }
}
