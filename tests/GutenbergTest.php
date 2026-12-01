<?php // tests/GutenbergTest.php
namespace App\Tests;
use App\Import\Gutenberg;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/** The Project Gutenberg cleanup, on documents shaped like the real ones:
 *  the licence header and title page share the first document, the licence
 *  footer shares the last with the final chapter, and chapters do not line
 *  up with documents. */
#[Small]
final class GutenbergTest extends TestCase
{
    private const HEADER = '<section class="pg-boilerplate pgheader header" id="pg-header"><h2>The Project Gutenberg eBook of The Long Walk</h2>'
        . '<div>This ebook is for the use of anyone anywhere in the United States.</div>'
        . '<div id="pg-start-separator"><span>*** START OF THE PROJECT GUTENBERG EBOOK THE LONG WALK ***</span></div></section>';
    private const FOOTER = '<section class="pg-boilerplate pgheader footer" id="pg-footer"><div><span>*** END OF THE PROJECT GUTENBERG EBOOK THE LONG WALK ***</span></div>'
        . '<h2>THE FULL PROJECT GUTENBERG LICENSE</h2><p>' . 'Licence terms and conditions apply. ' . '</p></section>';

    private function doc(string $body): string
    {
        return '<html xmlns="http://www.w3.org/1999/xhtml"><head><title>The Long Walk</title></head><body class="x-ebookmaker">' . $body . '</body></html>';
    }

    private function prose(int $words, string $word = 'walking'): string
    {
        return '<p>' . trim(str_repeat($word . ' ', $words)) . '</p>';
    }

    private function contents(int $n): string
    {
        $rows = '';
        for ($i = 1; $i <= $n; $i++) { $rows .= '<tr><td><a href="x.html#c' . $i . '" class="pginternal">CHAPTER ' . $i . '</a></td></tr>'; }
        return '<h2>Contents</h2><table>' . $rows . '</table>';
    }

    /** @return list<array{title:string,html:string}> */
    private function book(string ...$bodies): array
    {
        return $this->bookBy('', ...$bodies);
    }

    /** The same, with the book's dc:creator: the title-page furniture rule needs it. */
    private function bookBy(string $author, string ...$bodies): array
    {
        $removed = [];
        return Gutenberg::sections(array_map(fn (string $b): string => $this->doc($b), $bodies), 'The Long Walk', $removed, $author);
    }

    private function text(array $sections): string
    {
        return implode("\n", array_map(static fn (array $s): string => $s['title'] . ' ' . strip_tags($s['html']), $sections));
    }

    public function test_only_a_document_set_with_the_licence_header_is_a_gutenberg_book(): void
    {
        $this->assertTrue(Gutenberg::matches([$this->doc('<p>cover</p>'), $this->doc(self::HEADER)]));
        $this->assertFalse(Gutenberg::matches([$this->doc('<h2>One</h2><p>A story that mentions Project Gutenberg and pg-header in passing.</p>')]));
        $this->assertFalse(Gutenberg::matches([$this->doc('<div id="pg-header"><p>Another site reusing the id alone.</p></div>')]));
    }

    public function test_licence_title_page_and_contents_go_and_the_chapters_stay(): void
    {
        $got = $this->book(
            self::HEADER . '<h1>The Long Walk</h1><h2>by A. Writer</h2><p>Second Edition, London 1890</p><hr/>' . $this->contents(6),
            '<div class="chapter"><h2>CHAPTER 1</h2>' . $this->prose(300) . '</div>',
            '<div class="chapter"><h2>CHAPTER 2</h2>' . $this->prose(300) . '</div>' . self::FOOTER,
        );
        $this->assertSame(['CHAPTER 1', 'CHAPTER 2'], array_column($got, 'title'));
        $all = $this->text($got);
        foreach (['Project Gutenberg', 'START OF', 'END OF', 'Licence terms', 'A. Writer', 'Second Edition', 'Contents', 'The Long Walk'] as $gone) {
            $this->assertStringNotContainsString($gone, $all, "'$gone' is front or back matter");
        }
        $this->assertSame(300, str_word_count(strip_tags($got[1]['html'])), 'the last chapter loses the licence and nothing else');
    }

    public function test_the_removed_passages_are_reported(): void
    {
        $removed = null;
        Gutenberg::sections([
            $this->doc(self::HEADER . '<h1>The Long Walk</h1><h2>by A. Writer</h2>' . $this->contents(6)),
            $this->doc('<h2>CHAPTER 1</h2>' . $this->prose(300) . self::FOOTER),
        ], 'The Long Walk', $removed);
        $this->assertCount(1, $removed);
        $this->assertStringStartsWith('contents list', $removed[0]);
    }

    public function test_prose_that_shares_the_header_document_is_kept(): void
    {
        $got = $this->book(
            self::HEADER . '<h1>The Long Walk</h1><h3>by A. Writer</h3>' . $this->contents(5) . '<h2>PREFACE</h2>' . $this->prose(250, 'preface') . '<h2>CHAPTER 1</h2>' . $this->prose(400),
            '<h2>CHAPTER 2</h2>' . $this->prose(300) . self::FOOTER,
        );
        $this->assertSame(['PREFACE', 'CHAPTER 1', 'CHAPTER 2'], array_column($got, 'title'));
        $this->assertSame(250, substr_count($got[0]['html'], 'preface'));
    }

    public function test_several_chapters_in_one_document_split_at_each_heading(): void
    {
        $got = $this->book(
            self::HEADER . '<h1>The Long Walk</h1>',
            '<h2>CHAPTER 1</h2>' . $this->prose(120, 'one') . '<h2>CHAPTER 2</h2>' . $this->prose(130, 'two') . '<h2>CHAPTER 3</h2>' . $this->prose(140, 'three') . self::FOOTER,
        );
        $this->assertSame(['CHAPTER 1', 'CHAPTER 2', 'CHAPTER 3'], array_column($got, 'title'));
        $this->assertSame([120, 130, 140], [substr_count($got[0]['html'], 'one'), substr_count($got[1]['html'], 'two'), substr_count($got[2]['html'], 'three')]);
    }

    public function test_a_document_cut_mid_chapter_joins_the_chapter_before_it(): void
    {
        $got = $this->book(
            self::HEADER . '<h1>The Long Walk</h1>',
            '<h2>CHAPTER 1</h2>' . $this->prose(300, 'first'),
            $this->prose(200, 'second') . '<h2>CHAPTER 2</h2>' . $this->prose(300),
            // the same chapter wrapper reopened after a cut keeps its id
            '<div class="chapter" id="w9"><h2>CHAPTER 3</h2>' . $this->prose(300, 'third') . '</div>',
            '<div class="chapter" id="w9">' . $this->prose(200, 'fourth') . '</div>' . self::FOOTER,
        );
        $this->assertSame(['CHAPTER 1', 'CHAPTER 2', 'CHAPTER 3'], array_column($got, 'title'));
        $this->assertSame(200, substr_count($got[0]['html'], 'second'));
        $this->assertSame(200, substr_count($got[2]['html'], 'fourth'));
    }

    public function test_a_byline_or_author_headed_front_section_is_still_the_title_page(): void
    {
        // The h1 fix kept these: every one is the title page's furniture — the
        // byline, the edition notice, the transcriber's note — that the old
        // h1 clause used to drop along with the piece it sat next to. Eight
        // corpus books surfaced them as junk first chapters in the re-import.
        $got = $this->bookBy(
            'Herman Melville',
            self::HEADER . '<h1>The Long Walk</h1><h2>by Herman Melville</h2>' . $this->prose(210, 'melville'),
            '<h1>CHAPTER 1</h1>' . $this->prose(300) . self::FOOTER,
        );
        $this->assertSame(['CHAPTER 1'], array_column($got, 'title'), 'the byline section goes');

        $got = $this->bookBy(
            'Charles Dickens',
            self::HEADER . '<h1>The Long Walk</h1><h2>CHARLES DICKENS</h2><h2>WITH ILLUSTRATIONS</h2>' . $this->prose(210, 'dickens'),
            '<h1>CHAPTER 1</h1>' . $this->prose(300) . self::FOOTER,
        );
        $this->assertSame(['CHAPTER 1'], array_column($got, 'title'), 'the author-name section goes');
        $this->assertStringNotContainsString('dickens', $this->text($got));

        // the byline alone is furniture without a creator; the author-NAME
        // judgment needs the creator, or nothing names it
        $got = $this->book(
            self::HEADER . '<h1>The Long Walk</h1><h2>CHARLES DICKENS</h2><h2>WITH ILLUSTRATIONS</h2>' . $this->prose(210, 'dickens'),
            '<h1>CHAPTER 1</h1>' . $this->prose(300) . self::FOOTER,
        );
        $this->assertCount(2, $got, 'no creator, no author-name judgment');
    }

    public function test_a_short_first_chapter_headed_h1_in_the_header_document_stays(): void
    {
        // Poetry and story collections: the first pieces live inside the header
        // document under h1 headings of their own. A title-page rule that read
        // any h1 as furniture dropped them, and — the flag flipping only when a
        // section is kept — dropped every h1-headed piece after them too.
        $got = $this->bookBy(
            'A. Writer',
            self::HEADER . '<h1>The Long Walk</h1><h3>by A. Writer</h3>' . $this->contents(3)
                . '<h1>The Visitor</h1>' . $this->prose(190, 'visitor')
                . '<h1>The Guard</h1>' . $this->prose(180, 'guard'),
            '<h1>The Harbour</h1>' . $this->prose(170, 'harbour') . self::FOOTER,
        );
        $this->assertSame(['The Visitor', 'The Guard', 'The Harbour'], array_column($got, 'title'));
        $this->assertSame(190, substr_count($got[0]['html'], 'visitor'));
        $this->assertSame(180, substr_count($got[1]['html'], 'guard'));
        $this->assertSame(170, substr_count($got[2]['html'], 'harbour'));
        $all = $this->text($got);
        $this->assertStringNotContainsString('A. Writer', $all, 'the byline still goes');
        $this->assertStringNotContainsString('The Long Walk', $all, "the book's own h1 is still the title page");
    }

    public function test_the_section_thresholds_hold_at_their_boundaries(): void
    {
        // TITLE_PAGE (600): an untitled front passage under it is the title
        // page, one over it is the first chapter.
        $under = $this->book(self::HEADER . '<h1>The Long Walk</h1>' . $this->prose(599, 'under'), '<h2>CHAPTER 1</h2>' . $this->prose(300) . self::FOOTER);
        $this->assertSame(['CHAPTER 1'], array_column($under, 'title'));
        $this->assertStringNotContainsString('under', $this->text($under));
        $over = $this->book(self::HEADER . '<h1>The Long Walk</h1>' . $this->prose(601, 'over'), '<h2>CHAPTER 1</h2>' . $this->prose(300) . self::FOOTER);
        $this->assertSame(['The Long Walk', 'CHAPTER 1'], array_column($over, 'title'));
        $this->assertSame(601, substr_count($over[0]['html'], 'over'));
        // STRAY (25): a headed passage under it rides above the next chapter;
        // one over it stands as a section of its own.
        $stray = $this->book(self::HEADER . '<h1>The Long Walk</h1>', '<h2>DEDICATION</h2>' . $this->prose(24, 'stray'), '<h2>CHAPTER 1</h2>' . $this->prose(300) . self::FOOTER);
        $this->assertSame(['CHAPTER 1'], array_column($stray, 'title'));
        $this->assertStringContainsString('<strong>DEDICATION</strong>', $stray[0]['html']);
        $kept = $this->book(self::HEADER . '<h1>The Long Walk</h1>', '<h2>AN ODD LITTLE NOTE WITH SOME ROOM UNDER IT</h2>' . $this->prose(25, 'kept'), '<h2>CHAPTER 1</h2>' . $this->prose(300) . self::FOOTER);
        $this->assertSame(2, count($kept), '25 words and a heading is a section, not a stray');
        // FRONT (200): an untitled passage under it opens the chapter after it.
        $front = $this->book(self::HEADER . '<h1>The Long Walk</h1>', '<p>' . trim(str_repeat('epigraph ', 199)) . '</p>', '<h2>CHAPTER 1</h2>' . $this->prose(300) . self::FOOTER);
        $this->assertSame(['CHAPTER 1'], array_column($front, 'title'));
        $this->assertStringContainsString('epigraph', $front[0]['html']);
    }

    public function test_a_part_heading_rides_above_the_chapter_after_it(): void
    {
        $got = $this->book(
            self::HEADER . '<h1>The Long Walk</h1>',
            '<h2>PART ONE</h2>',
            '<h2>CHAPTER 1</h2>' . $this->prose(300),
            '<h2>PART TWO</h2><p>The road home.</p>',
            '<h2>CHAPTER 2</h2>' . $this->prose(300) . self::FOOTER,
        );
        $this->assertSame(['CHAPTER 1', 'CHAPTER 2'], array_column($got, 'title'));
        $this->assertStringStartsWith('<p><strong>PART ONE</strong></p>', $got[0]['html']);
        $this->assertStringContainsString('<strong>PART TWO</strong>', $got[1]['html']);
        $this->assertStringContainsString('The road home.', $got[1]['html']);
    }

    public function test_the_book_chapter_level_is_the_heading_it_uses_most(): void
    {
        $got = $this->book(
            self::HEADER . '<h1>The Long Walk</h1>',
            '<h2>VOLUME I</h2><h3>Chapter 1</h3>' . $this->prose(300) . '<h3>Chapter 2</h3>' . $this->prose(300),
            '<h2>VOLUME II</h2><h3>Chapter 3</h3>' . $this->prose(300) . '<h3>Chapter 4</h3>' . $this->prose(300) . self::FOOTER,
        );
        $this->assertSame(['Chapter 1', 'Chapter 2', 'Chapter 3', 'Chapter 4'], array_column($got, 'title'));
        $this->assertStringContainsString('<strong>VOLUME II</strong>', $got[2]['html']);
    }

    public function test_picture_placeholders_go_and_a_drop_capital_stays(): void
    {
        $got = $this->book(
            self::HEADER . '<h1>The Long Walk</h1>',
            '<h2>CHAPTER 1 <span class="caption">The gate at dusk</span></h2>'
            . '<div class="fig"><span id="img_images_p12.jpg">frontispiece.jpg (182K)</span></div>'
            . '<p><span class="letra"><span id="img_images_m.png">M</span></span>ORNING came. <span class="x-ebookmaker-pageno" title="12">12</span>' . trim(str_repeat('walking ', 300)) . '</p>' . self::FOOTER,
        );
        $this->assertSame('CHAPTER 1', $got[0]['title']);
        $text = strip_tags($got[0]['html']);
        $this->assertStringContainsString('MORNING came.', $text);
        $this->assertStringNotContainsString('182K', $text);
        $this->assertStringNotContainsString('dusk', $got[0]['title'] . $text);
        $this->assertStringNotContainsString('12', $text);
    }

    public function test_a_contents_list_without_links_is_dropped_by_its_heading(): void
    {
        $got = $this->book(
            self::HEADER . '<h1>The Long Walk</h1><h2>CONTENTS.</h2><p>Chapter 1. Setting out</p><p>Chapter 2. The river</p><h2>List of Illustrations</h2><p>The gate at dusk</p>',
            '<h2>CHAPTER 1</h2>' . $this->prose(300) . self::FOOTER,
        );
        $this->assertSame(['CHAPTER 1'], array_column($got, 'title'));
        $this->assertStringNotContainsString('river', $this->text($got));
    }

    public function test_a_short_dedication_opens_the_first_chapter(): void
    {
        $got = $this->book(
            self::HEADER . '<h1>The Long Walk</h1><h2>by A. Writer</h2>',
            '<p>To my mother, who walked further.</p>',
            '<h2>CHAPTER 1</h2>' . $this->prose(300) . self::FOOTER,
        );
        $this->assertSame(['CHAPTER 1'], array_column($got, 'title'));
        $this->assertStringStartsWith('<p>To my mother', $got[0]['html']);
    }

    public function test_chapter_lines_set_as_plain_paragraphs_are_headings_in_a_book_without_any(): void
    {
        $got = $this->book(
            self::HEADER . '<h1>The Long Walk</h1><p>Chapter I. Setting out.</p>' . $this->prose(700),
            '<p>Chapter II. The river.</p>' . $this->prose(300) . '<p>Chapter III. Home.</p>' . $this->prose(300) . self::FOOTER,
        );
        $this->assertSame(['Chapter I. Setting out.', 'Chapter II. The river.', 'Chapter III. Home.'], array_column($got, 'title'));
    }

    public function test_a_passage_headed_by_the_book_name_keeps_it_as_its_title(): void
    {
        $got = $this->book(
            self::HEADER . '<h1>The Long Walk</h1>',
            '<h2>INTRODUCTION</h2>' . $this->prose(300),
            '<h2>‘THE LONG WALK’</h2>' . $this->prose(900),
            '<h2>CHAPTER 1</h2>' . $this->prose(300) . self::FOOTER,
        );
        $this->assertSame(['INTRODUCTION', '‘THE LONG WALK’', 'CHAPTER 1'], array_column($got, 'title'));
    }

    public function test_a_scene_title_names_its_act(): void
    {
        $got = $this->book(
            self::HEADER . '<h1>The Long Walk</h1>',
            '<h2>ACT I</h2><h3>SCENE I. A road.</h3>' . $this->prose(200) . '<h3>SCENE II. An inn.</h3>' . $this->prose(200),
            '<h2>ACT II</h2><h3>SCENE I. The river.</h3>' . $this->prose(200) . '<h3>SCENE II. Home.</h3>' . $this->prose(200) . self::FOOTER,
        );
        $this->assertSame(['ACT I, SCENE I. A road.', 'ACT I, SCENE II. An inn.', 'ACT II, SCENE I. The river.', 'ACT II, SCENE II. Home.'], array_column($got, 'title'));
        $this->assertStringNotContainsString('ACT', $got[2]['html']);
    }

    public function test_a_chapter_name_used_in_two_parts_names_its_part(): void
    {
        $got = $this->book(
            self::HEADER . '<h1>The Long Walk</h1>',
            '<h2>PART ONE</h2>',
            '<h3>CHAPTER I</h3>' . $this->prose(300) . '<h3>CHAPTER II</h3>' . $this->prose(300),
            '<h2>PART TWO.</h2><h3>CHAPTER I</h3>' . $this->prose(300) . '<h3>EPILOGUE</h3>' . $this->prose(300) . self::FOOTER,
        );
        $this->assertSame(['PART ONE, CHAPTER I', 'PART ONE, CHAPTER II', 'PART TWO, CHAPTER I', 'EPILOGUE'], array_column($got, 'title'), 'a number used once still names its part, a named chapter does not');
    }

    public function test_the_closing_transcribers_box_above_the_licence_goes_and_a_note_in_the_prose_stays(): void
    {
        $box = '<div style="border: 1px solid;"><div><b>Transcriber’s Notes</b></div><ul><li>New original cover art included with this eBook is granted to the public domain.</li></ul></div><div/>';
        $got = $this->book(
            self::HEADER . '<h1>The Long Walk</h1>',
            '<h2>CHAPTER 1</h2>' . $this->prose(300) . '<p>A card engraved AOHNH [Transcriber\'s Note: the O is a theta.] lay there.</p>' . $box . self::FOOTER,
        );
        $this->assertStringNotContainsString('cover art', $this->text($got));
        $this->assertStringContainsString('the O is a theta', $this->text($got));
    }

    public function test_a_name_repeated_inside_one_part_is_left_alone_and_the_short_book_name_is_no_part(): void
    {
        $got = Gutenberg::sections(array_map(fn (string $b): string => $this->doc($b), [
            self::HEADER . '<h1>The Long Walk; a New Telling</h1>',
            '<h1>THE LONG WALK</h1><h2>The Two Frogs</h2>' . $this->prose(100) . '<h2>The Fox</h2>' . $this->prose(100) . '<h2>The Two Frogs</h2>' . $this->prose(100) . self::FOOTER,
        ]), 'The Long Walk; a New Telling');
        $this->assertSame(['The Two Frogs', 'The Fox', 'The Two Frogs'], array_column($got, 'title'));
        $this->assertStringNotContainsString('THE LONG WALK', $this->text($got));
    }

    public function test_verse_set_one_div_a_line_keeps_its_lines_loses_its_line_numbers_and_parts_its_marginal_notes(): void
    {
        $verse = '<span class="sidenote">The pyre.</span>' . "\n\n"
            . '<div class="l">The folk of the Geatmen got him then ready</div>' . "\n"
            . '<div class="l">A pile on the earth strong for the burning,</div>' . "\n\n"
            . '<span class="linenum">5</span>' . "\n"
            . '<div class="l">Then wailing war-heroes their world-famous chieftain.</div>';
        $got = $this->book(self::HEADER . '<h1>The Long Walk</h1>', '<h2>CHAPTER 1</h2>' . $this->prose(300) . $verse . self::FOOTER);
        $md = \App\Import\HtmlToMarkdown::convert($got[0]['html']);
        $this->assertStringContainsString("*The pyre.*\n\nThe folk of the Geatmen got him then ready  \nA pile on the earth strong for the burning,  \nThen wailing war-heroes their world-famous chieftain.", $md);
    }

    public function test_the_link_to_a_pictures_full_size_scan_goes_with_the_picture(): void
    {
        $picture = '<div class="fig" style="width:60%;"><span style="width:100%;" id="img_images_0403m.jpg">0403m </span><br/></div>'
            . "\n" . '<div class="h5"><a style="width:100%;" id="id-5609"><i>Original</i></a></div>';
        $got = $this->book(self::HEADER . '<h1>The Long Walk</h1>', '<h2>CHAPTER 1</h2>' . $picture . $this->prose(300) . '<div class="h5">Original</div><p>Original sin, he said.</p>' . self::FOOTER);
        $text = $this->text($got);
        $this->assertStringNotContainsString('0403m', $text);
        $this->assertSame(2, substr_count($text, 'Original'), 'only the link under the picture goes');
    }

    public function test_the_book_name_printed_again_at_the_foot_of_a_chapter_file_goes(): void
    {
        $got = $this->book(
            self::HEADER . '<h1>The Long Walk</h1>',
            '<h2>BOOK I.</h2>' . $this->prose(300) . '<h5>THE END OF THE FIRST BOOK.</h5><h4>  THE LONG WALK</h4>',
            '<h2>BOOK II.</h2><h4>The Long Walk</h4>' . $this->prose(300) . '<p>The long walk was over.</p>' . self::FOOTER
        );
        $this->assertCount(2, $got);
        $this->assertStringContainsString('THE END OF THE FIRST BOOK.', $this->text([$got[0]]));
        $this->assertStringNotContainsString('THE LONG WALK', $this->text([$got[0]]));
        $this->assertStringContainsString('The Long Walk', $this->text([$got[1]]), 'a heading inside the chapter stays');
    }
}
