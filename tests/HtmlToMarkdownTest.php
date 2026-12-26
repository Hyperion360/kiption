<?php // tests/HtmlToMarkdownTest.php
namespace App\Tests;
use PHPUnit\Framework\Attributes\Small;
use App\Import\HtmlToMarkdown;
use PHPUnit\Framework\TestCase;

#[Small]
final class HtmlToMarkdownTest extends TestCase
{
    public function test_a_scene_break_never_swallows_the_line_after_it(): void
    {
        $md = HtmlToMarkdown::convert('<p>Before</p><hr><p>After</p><hr>Last');
        $this->assertSame("Before\n\n---\n\nAfter\n\n---\n\nLast\n", $md);
        $this->assertStringContainsString("<hr>\n<p>After</p>", \App\Markdown::render($md));
    }

    public function test_prose_tag_set_maps_to_markdown(): void
    {
        $this->assertSame("Para one.\n\nPara *two* and **three** and _four_.\n\n> Quoted line\n",
            HtmlToMarkdown::convert('<p>Para one.</p><p>Para <i>two</i> and <b>three</b> and <u>four</u>.</p><blockquote>Quoted line</blockquote>'));
        $this->assertSame("Line one  \nLine two\n\n---\n",
            HtmlToMarkdown::convert('Line one<br>Line two<hr>'));
        $this->assertSame("[Words](https://example.test/a) and ![alt](https://example.test/i.png)\n",
            HtmlToMarkdown::convert('<a href="https://example.test/a">Words</a> and <img src="https://example.test/i.png" alt="alt">'));
        $this->assertSame("**Bold** inside\n", HtmlToMarkdown::convert('<strong>Bold</strong> inside'));
        $this->assertSame("Code stays\n", HtmlToMarkdown::convert('<p>Code stays</p>'));
    }

    public function test_unknown_tags_collapse_and_dangerous_bodies_vanish(): void
    {
        $this->assertSame("Kept text\n", HtmlToMarkdown::convert('<span style="x">Kept text</span>'));
        $this->assertSame("More\n", HtmlToMarkdown::convert('<script>alert(1)</script>More'), 'sibling text survives a vanished script body');
        $this->assertSame("More\n", HtmlToMarkdown::convert('<style>p{}</style>More'));
        $this->assertSame("Amp & lt decoded\n", HtmlToMarkdown::convert('<p>Amp &amp; lt decoded</p>'));
    }

    public function test_hostile_urls_dropped_and_nested_markup_flattens(): void
    {
        $this->assertSame("link\n", HtmlToMarkdown::convert('<a href="javascript:alert(1)">link</a>'));
        $this->assertSame("*a* and **xb**\n", HtmlToMarkdown::convert('<i>a</i> and <b><span>x</span>b</b>'), 'span collapses to its text inside the bold');
        $this->assertSame("Word pasta\n", HtmlToMarkdown::convert('<font face="x">Word <font>pasta</font></font>'));
    }

    public function test_lists_map_to_dash_items(): void
    {
        $this->assertSame("- one\n- two\n", HtmlToMarkdown::convert('<ul><li>one</li><li>two</li></ul>'));
        $this->assertSame("- a\n- b\n", HtmlToMarkdown::convert('<ol><li>a</li><li>b</li></ol>'), 'ordered lists lose their numbers (the subset has no ordered form)');
    }

    public function test_word_paste_torture_collapses_cleanly(): void
    {
        $in = '<p class="MsoNormal"><span style="font-size:12.0pt">Chapter begins</span></p>'
            . '<p><b><i>emphasis</i></b></p><p>&nbsp;</p><p>End.</p>';
        $out = HtmlToMarkdown::convert($in);
        $this->assertStringContainsString('Chapter begins', $out);
        $this->assertStringContainsString('***emphasis***', $out);
        $this->assertStringNotContainsString('MsoNormal', $out);
        $this->assertStringNotContainsString('nbsp', $out);
    }

    public function test_heading_becomes_a_bold_paragraph(): void
    {
        $md = HtmlToMarkdown::convert('<h2>The Map</h2><p>Body text.</p>');
        $this->assertSame("**The Map**\n\nBody text.\n", $md);
    }

    public function test_table_collapses_to_cell_lines(): void
    {
        $md = HtmlToMarkdown::convert('<table><tr><th>Name</th><th>Age</th></tr><tr><td>Ada</td><td>36</td></tr></table>');
        $this->assertStringContainsString('Name | Age', $md);
        $this->assertStringContainsString('Ada | 36', $md);
    }

    public function test_block_comments_vanish(): void
    {
        $md = HtmlToMarkdown::convert("<!-- wp:paragraph -->\n<p>Hello.</p>\n<!-- /wp:paragraph -->");
        $this->assertSame("Hello.\n", $md);
    }

    public function test_wordpress_caption_keeps_image_and_text(): void
    {
        $md = HtmlToMarkdown::wordpress('[caption width="300"]<img src="https://x/y.jpg" alt="river"> The river[/caption]');
        $this->assertStringContainsString('![river](https://x/y.jpg)', $md);
        $this->assertStringContainsString('The river', $md);
        $this->assertStringNotContainsString('[caption', $md);
    }

    public function test_wordpress_fcnt_keeps_the_note_inline(): void
    {
        $md = HtmlToMarkdown::wordpress('<p>Word[fcnt]an old word[/fcnt] ends.</p>');
        $this->assertStringContainsString('Word (an old word) ends.', $md);
    }

    public function test_wordpress_gallery_vanishes(): void
    {
        $md = HtmlToMarkdown::wordpress('<p>A</p>[gallery ids="1,2,3"]<p>B</p>');
        $this->assertSame("A\n\nB\n", $md);
    }

    public function test_wordpress_fictioneer_shortcodes_vanish(): void
    {
        $md = HtmlToMarkdown::wordpress('<p>A</p>[fictioneer_chapter_list]<p>B</p>');
        $this->assertSame("A\n\nB\n", $md);
    }

    public function test_unknown_shortcode_stays_literal(): void
    {
        $md = HtmlToMarkdown::wordpress('<p>He said [sic].</p>');
        $this->assertStringContainsString('[sic]', $md);
    }

    public function test_caption_prefix_shortcodes_stay_literal(): void
    {
        $md = HtmlToMarkdown::wordpress('[captionary] stays');
        $this->assertStringContainsString('[captionary] stays', $md);
    }

    public function test_void_prefix_shortcodes_stay_literal(): void
    {
        $md = HtmlToMarkdown::wordpress('[embeddable] stays [videogame] too');
        $this->assertStringContainsString('[embeddable] stays', $md);
        $this->assertStringContainsString('[videogame] too', $md);
    }

    public function test_del_and_pre_collapse_to_text(): void
    {
        $md = HtmlToMarkdown::convert('<p><del>gone</del></p><pre>kept  as-is</pre>');
        $this->assertStringContainsString('gone', $md);
        $this->assertStringContainsString('kept  as-is', $md);
    }

    public function test_a_break_followed_by_the_files_own_line_end_is_one_line_break(): void
    {
        $this->assertSame("Roses are red,  \nviolets are blue,  \n    sugar is sweet.\n",
            HtmlToMarkdown::convert("<p>Roses are red,<br/>\nviolets are blue,<br/>\n\u{a0}\u{a0}\u{a0}\u{a0}sugar is sweet.\n</p>"));
    }

    public function test_stacked_breaks_are_one_stanza_break_not_a_run_of_empty_lines(): void
    {
        $this->assertSame("first stanza\n\nsecond stanza\n",
            HtmlToMarkdown::convert("<p>first stanza<br/>\n<br/>\n<br/>\n<br/>\nsecond stanza</p>"));
        $this->assertSame("before\n\nafter\n", HtmlToMarkdown::convert('<p>before</p><p><br/></p><p><br/></p><div><br/><br/></div><p>after</p>'));
    }

    public function test_emphasis_wrapped_over_a_source_line_stays_one_marked_run(): void
    {
        $md = HtmlToMarkdown::convert("<p>She had <i>la\ngrippe</i>, a <b>new\n word</b>.</p>");
        $this->assertSame("She had *la grippe*, a **new word**.\n", $md);
        $this->assertStringContainsString('<em>la grippe</em>', \App\Markdown::render($md));
    }

    public function test_emphasis_over_a_line_break_marks_each_line(): void
    {
        $md = HtmlToMarkdown::convert("<p><i>Then join our leaping lines,<br/>\nThat rocket by</i></p>");
        $this->assertSame("*Then join our leaping lines,*  \n*That rocket by*\n", $md);
        $html = \App\Markdown::render($md);
        $this->assertStringContainsString('<em>Then join our leaping lines,</em><br>', $html);
        $this->assertStringContainsString('<em>That rocket by</em>', $html);
    }

    public function test_a_star_or_underscore_in_the_prose_is_kept_as_a_character(): void
    {
        $md = HtmlToMarkdown::convert('<p>WHALE. * * * Sw. and <i>hval</i>, a _blank_ and a\\b.</p>');
        $this->assertSame("WHALE. \\* \\* \\* Sw. and *hval*, a \\_blank\\_ and a\\\\b.\n", $md);
        $html = \App\Markdown::render($md);
        $this->assertStringContainsString('WHALE. * * * Sw. and <em>hval</em>, a _blank_ and a\\b.', $html);
    }

    public function test_lines_set_one_div_each_stay_separate_lines_of_one_paragraph(): void
    {
        $html = "<p>Before.</p>\n<div class=\"l\">The folk of the Geatmen got him then ready</div>\n<div class=\"l\">A pile on the earth strong for the burning,</div>\n\n<div class=\"l\">Behung with helmets.</div>\n<p>After.</p>";
        $this->assertSame("Before.\n\nThe folk of the Geatmen got him then ready  \nA pile on the earth strong for the burning,  \nBehung with helmets.\n\nAfter.\n", HtmlToMarkdown::convert($html));
    }

    public function test_a_div_after_text_on_the_same_line_starts_a_new_line(): void
    {
        $this->assertSame("A note.  \nFirst line  \nSecond line\n", HtmlToMarkdown::convert('<span>A note.</span><div>First line</div><div>Second line</div>'));
    }

    public function test_a_div_that_stands_alone_or_wraps_paragraphs_stays_text_in_the_flow(): void
    {
        $this->assertSame("One.\n\nTwo.\n\nThree.\n", HtmlToMarkdown::convert("<div>\n<p>One.</p>\n<p>Two.</p>\n</div>\n<div><p>Three.</p></div>"));
        $this->assertSame("I\nwill begin the story.\n", HtmlToMarkdown::convert("<div class=\"figleft\">I</div>\n<p> will begin the story.</p>"));
    }

    public function test_spaces_before_a_line_end_in_the_file_are_not_a_line_break(): void
    {
        $this->assertSame("\\*\n\\*\n\\* \\*\n", HtmlToMarkdown::convert("<p>*         \n*   \n* *</p>"));
        $this->assertSame("one\ntwo  \nthree\n", HtmlToMarkdown::convert("<p>one   \ntwo<br/>\nthree</p>"));
    }
}
