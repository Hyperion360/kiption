<?php // app/Features/Reader/ChapterLabel.php
namespace App\Features\Reader;

/** A chapter title that carries its own label ("CHAPTER IV. THE LITTLE
 *  ATTIC ROOM", "ACT II, SCENE IV. A Street.", "PART ONE, Chapter 1")
 *  printed that label twice in the reader: the kicker built from the
 *  chapter's position sat above a heading that repeated it. The split gives
 *  the book's own label to the kicker and the rest to the heading. The
 *  book's numbering wins over the position: a preface, or a book whose
 *  chapters restart in every part, would otherwise read "Chapter II" over
 *  "Chapter I". The stored title is never changed; exports keep it whole. */
final class ChapterLabel
{
    private const WORDS = 'chapter|book|part|volume|act|scene|stave|canto|letter|section';
    private const SPELLED = 'one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|thirteen|fourteen|fifteen|sixteen|seventeen|eighteen|nineteen|twenty|thirty|forty|fifty|sixty|seventy|eighty|ninety';
    /** a valid Roman numeral in one case: "Mix" is a word, not 1009 */
    private const ROMAN_UP = '(?=[IVXLCDM])M{0,3}(?:CM|CD|D?C{0,3})(?:XC|XL|L?X{0,3})(?:IX|IV|V?I{0,3})';
    private const ROMAN_LOW = '(?=[ivxlcdm])m{0,3}(?:cm|cd|d?c{0,3})(?:xc|xl|l?x{0,3})(?:ix|iv|v?i{0,3})';

    /** @return array{label: string, text: string} label '' when the title carries none */
    public static function split(string $title): array
    {
        $num = '(?:(?-i:' . self::ROMAN_UP . '|' . self::ROMAN_LOW . ')|\d+|(?:' . self::SPELLED . ')(?:-(?:' . self::SPELLED . '))?)';
        $years = '(?::\s*\d{3,4}(?:\s*[-–]\s*\d{2,4})?)?'; // War and Peace: "BOOK FIVE: 1806 - 07"
        // War and Peace's epilogues lead with an ordinal: "FIRST EPILOGUE: 1813 - 20, CHAPTER I"
        $unit = '(?:(?:' . self::WORDS . ')\s+' . $num . '|(?:first|second|third)\s+epilogue)' . $years;
        // The Idiot numbers its chapters bare after the part: "PART I, II."
        $re = '/^(' . $unit . '(?:\s*,\s*(?:' . $unit . '|' . $num . '))*)(?![\p{L}\p{N}’\'])(\s*(?:[.:,—–]+(?!\d)|-(?:\s|$))?\s*)(.*)$/iu';
        // preg_match fails (false) on a pathological title: it keeps its words
        if (preg_match($re, trim($title), $m) !== 1) {
            return ['label' => '', 'text' => $title];
        }
        // With no punctuation after the number, a space must follow it, and
        // the label must be a Chapter ("Chapter VIII The Baker Street
        // Irregulars") or set in capitals the way a printed heading sets it.
        // "Part I Am Not Afraid", "Section 8 Housing" and "Chapter 1.5" open
        // with a label word but are titles.
        if (trim($m[3]) !== '' && trim($m[2]) === ''
            && ($m[2] === '' || (stripos($m[1], 'chapter') !== 0 && mb_strtoupper($m[1], 'UTF-8') !== $m[1]))) {
            return ['label' => '', 'text' => $title];
        }
        $label = (string) preg_replace_callback('/\p{L}+/u', static function (array $w): string {
            return preg_match('/^(?:' . self::ROMAN_UP . '|' . self::ROMAN_LOW . ')$/', $w[0])
                ? strtoupper($w[0]) : ucfirst(strtolower($w[0]));
        }, $m[1]);
        $text = trim($m[3]);
        // "Scene 3 - " leaves only punctuation: the label is the whole title
        if (!preg_match('/[\p{L}\p{N}]/u', $text)) { $text = ''; }
        // a heading takes no closing period, but an abbreviation keeps its own
        if (preg_match('/(?<!\.)\.$/u', $text) && !preg_match('/(?:^|[\s.])(?:mrs?|ms|dr|st|jr|sr|co|mt|ft|no|vs|etc|\p{L})\.$/iu', $text)) {
            $text = substr($text, 0, -1);
        }
        return ['label' => $label, 'text' => $text];
    }

    /** Whether the title opens with its own label ("CHAPTER IV. …"). */
    public static function hasLabel(string $title): bool
    {
        return self::split($title)['label'] !== '';
    }

    /** The small line above the heading: the book's own label when the title
     *  also has words of its own, nothing when the title is only a label (it
     *  becomes the heading), else the position. */
    public static function kicker(string $title, int $position): string
    {
        $s = self::split($title);
        if ($s['label'] !== '') { return $s['text'] !== '' ? $s['label'] : ''; }
        return \App\Lang::t('story.chapter_n', ['n' => Roman::numeral($position)]);
    }

    /** The chapter's name for a heading or a list row: its words without the
     *  label, the label alone when it has no words, the position when the
     *  chapter is untitled. */
    public static function name(string $title, int $position): string
    {
        $s = self::split($title);
        if ($s['text'] !== '') { return $s['text']; }
        if ($s['label'] !== '') { return $s['label']; }
        return \App\Lang::t('story.chapter_n', ['n' => $position]);
    }

    /** The close of a chapter: "End of Chapter IV · THE LITTLE ATTIC ROOM"
     *  in the book's own words, else the position numeral and the title. */
    public static function endLabel(string $title, int $position): string
    {
        $s = self::split($title);
        if ($s['label'] !== '') {
            return $s['text'] !== ''
                ? \App\Lang::t('reader.end_of_label_titled', ['label' => $s['label'], 'title' => $s['text']])
                : \App\Lang::t('reader.end_of_label', ['label' => $s['label']]);
        }
        $n = Roman::numeral($position);
        return $title !== ''
            ? \App\Lang::t('reader.end_of_chapter_titled', ['n' => $n, 'title' => $title])
            : \App\Lang::t('reader.end_of_chapter', ['n' => $n]);
    }

    /** The link to the next chapter: a kicker ("Chapter V continues below")
     *  and the words under it ('' when the title is only its label).
     *  @return array{kicker: string, title: string} */
    public static function next(string $title, int $position): array
    {
        $s = self::split($title);
        if ($s['label'] !== '') {
            return ['kicker' => \App\Lang::t('reader.label_continues', ['label' => $s['label']]), 'title' => $s['text']];
        }
        return ['kicker' => \App\Lang::t('reader.continues', ['roman' => Roman::numeral($position)]), 'title' => self::name($title, $position)];
    }

    /** One line naming the chapter (the top bar, the status region): the
     *  book's label and words, or the position numeral and the title. */
    public static function line(string $title, int $position): string
    {
        $s = self::split($title);
        if ($s['label'] !== '') { return $s['label'] . ($s['text'] !== '' ? ' · ' . $s['text'] : ''); }
        if ($title !== '') { return Roman::numeral($position) . ' · ' . $title; }
        return \App\Lang::t('story.chapter_n', ['n' => Roman::numeral($position)]);
    }
}
