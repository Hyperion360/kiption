<?php // tests/ReadShellTest.php
namespace App\Tests;
use PHPUnit\Framework\Attributes\Medium;
use Kip\App;
use Kip\Database;
use Kip\Migrations\Migrator;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

// C8 (frames M2/T1/D1 + focus D2): the chapter reader shell. Sticky reader
// header with the story-span progressbar, icon-over-caption bottom control
// bar, :target sheets for contents/bookmarks and text settings (the size
// group is the comp's slider row), the end-of-chapter block with the
// next-chapter anatomy, and the focus variant. The h-entry microformats
// block and the read beacon are pinned byte-exact by MicroformatsTest; this
// file pins the shell around them. No scripting in the shell itself: links,
// forms, native inputs, and :target only; the deferred enhancement layer is
// pinned in LayoutShellTest and the keys contract in AppJsContractTest.
#[Medium]
final class ReadShellTest extends TestCase
{
    private string $path = '';
    private Database $db;
    private int $memberId = 0;

    protected function setUp(): void
    {
        $this->path = \App\Tests\Support\SchemaTemplate::seededPath('kiption-rshell-');
        $this->db = new Database('sqlite:' . $this->path);
        (new Migrator($this->db, \App\Tests\Support\AppLayout::migrations()))->migrate();
        $this->memberId = (int) $this->db->one("SELECT id FROM users WHERE penname = 'betafriend'")['id'];
    }

    protected function tearDown(): void
    {
        @unlink($this->path); @unlink($this->path . '-wal'); @unlink($this->path . '-shm');
    }

    private function client(?int $as = null): TestClient
    {
        $client = new TestClient(new App([
            'app_dir' => dirname(__DIR__) . '/app',
            'env' => 'prod',
            'views' => dirname(__DIR__) . '/app/views',
            'db' => ['dsn' => 'sqlite:' . $this->path],
            'log_db' => ['dsn' => 'sqlite::memory:'],
            'uploads' => ['dir' => sys_get_temp_dir() . '/kiption-rshell-upl'],
            'site_name' => 'Kiption', 'base_url' => 'https://archive.example',
        ]));
        return $as === null ? $client : $client->actingAs($as);
    }

    /** Seeded story: 600 words, ch1 100 / ch2 200 / ch3 300, so chapter 2
     *  spans 17%..50% of the whole work (100/600 and 300/600 rounded). */
    public function test_reader_header_carries_back_link_titles_percent_and_progressbar(): void
    {
        $body = $this->client()->get('/story/read/the-rabbit-hole/2')->body;
        $this->assertStringContainsString('<header class="reader-head">', $body);
        $this->assertStringContainsString('<a class="reader-back" href="/story/view/the-rabbit-hole" aria-label="Back to Story">←</a>', $body);
        $this->assertStringContainsString('<a class="rt-story" href="/story/view/the-rabbit-hole">The Rabbit Hole</a>', $body);
        // line 2: "ROMAN · title" when the chapter carries a title
        $this->assertStringContainsString('<span class="rt-chapter">II · Through</span>', $body);
        // the wiring attribute is the position module's marker (AppJsContractTest)
        $this->assertStringContainsString('<span class="reader-pct" data-js="reader-pct">50%</span>', $body);
        // the story-span progressbar: static --p-end fallback + scroll-driven
        // --p-start..--p-end enhancement, valuenow at the chapter's end
        $this->assertStringContainsString('role="progressbar"', $body);
        $this->assertStringContainsString('aria-valuenow="50"', $body);
        $this->assertStringContainsString('aria-valuemin="0"', $body);
        $this->assertStringContainsString('aria-valuemax="100"', $body);
        $this->assertStringContainsString('style="--p-start:17%;--p-end:50%"', $body);
        // the first chapter starts at zero
        $first = $this->client()->get('/story/read/the-rabbit-hole/1')->body;
        $this->assertStringContainsString('style="--p-start:0%;--p-end:17%"', $first);
    }

    /** A chapter title that opens with its own label printed it twice (the
     *  pollyanna report: "CHAPTER IV" over "CHAPTER IV. THE LITTLE ATTIC
     *  ROOM"). The book's label takes the kicker and the bar, the heading
     *  and the contents row keep the words, the page title names it once,
     *  and a bare label ("PART TWO, Chapter 1") becomes the heading itself. */
    public function test_a_title_carrying_its_own_label_prints_it_once(): void
    {
        $sid = (int) $this->db->one("SELECT id FROM stories WHERE slug = 'the-rabbit-hole'")['id'];
        $this->db->query('UPDATE chapters SET title = ? WHERE story_id = ? AND position = 2', ['CHAPTER IV. THE LITTLE ATTIC ROOM', $sid]);
        $this->db->query('UPDATE chapters SET title = ? WHERE story_id = ? AND position = 3', ['PART TWO, Chapter 1', $sid]);
        $body = $this->client()->get('/story/read/the-rabbit-hole/2')->body;
        $this->assertStringContainsString('<div class="ch-kicker">Chapter IV</div>', $body);
        $this->assertStringContainsString('<h1 class="p-name">THE LITTLE ATTIC ROOM</h1>', $body);
        $this->assertStringNotContainsString('CHAPTER IV.', $body);
        $this->assertStringContainsString('<span class="rt-chapter">Chapter IV · THE LITTLE ATTIC ROOM</span>', $body);
        $this->assertStringContainsString('<title>Chapter IV: THE LITTLE ATTIC ROOM - The Rabbit Hole', $body);
        $this->assertStringContainsString('End of Chapter IV · THE LITTLE ATTIC ROOM', $body);
        $this->assertStringContainsString('<span class="ch-title">THE LITTLE ATTIC ROOM</span>', $body);
        // the next chapter's own label leads its teaser; a bare label has no title line
        $this->assertStringContainsString('<span class="ch-kicker">Part Two, Chapter 1 continues below</span>', $body);
        $this->assertStringNotContainsString('Chapter III continues below', $body);
        $bare = $this->client()->get('/story/read/the-rabbit-hole/3')->body;
        $this->assertStringContainsString('<h1 class="p-name">Part Two, Chapter 1</h1>', $bare);
        $this->assertStringNotContainsString('<div class="ch-kicker">', $bare);
        // a title without a label keeps the position kicker
        $first = $this->client()->get('/story/read/the-rabbit-hole/1')->body;
        $this->assertStringContainsString('<div class="ch-kicker">Chapter I</div>', $first);
    }

    public function test_bottom_control_bar_renders_contents_stepper_text_and_bookmark(): void
    {
        $body = $this->client($this->memberId)->get('/story/read/the-rabbit-hole/2')->body;
        $this->assertStringContainsString('<nav class="reader-bar"', $body);
        $this->assertStringContainsString('href="#contents"', $body);
        $this->assertStringContainsString('href="#text"', $body);
        // icon-over-caption items; the ‹ › stepper arrows are gone (prev/next
        // ride the chapter-nav block above the bar)
        $this->assertStringContainsString('<span class="bar-chapter">', $body);
        $this->assertStringContainsString('<span class="bar-count">2 / 3</span>', $body);
        $this->assertStringContainsString('<span class="bar-caption">Chapter</span>', $body);
        $this->assertStringContainsString('<span class="bar-caption">Contents</span>', $body);
        $this->assertStringContainsString('<span class="bar-caption">Text</span>', $body);
        $this->assertStringNotContainsString('‹', $body);
        $this->assertStringNotContainsString('›', $body);
        // the member bookmark form (the flat-router URL spelling)
        $this->assertStringContainsString('action="/reader/bookmarkadd/the-rabbit-hole/2"', $body);
        $this->assertStringContainsString('name="_token"', $body);
        // a member who saved this chapter sees the remove form, filled ribbon,
        // and the Saved caption instead
        $this->client($this->memberId)->postWithToken('/reader/bookmarkadd/the-rabbit-hole/2', ['note' => 'x']);
        $saved = $this->client($this->memberId)->get('/story/read/the-rabbit-hole/2')->body;
        $this->assertStringContainsString('action="/reader/bookmarkremove/the-rabbit-hole/2"', $saved);
        $this->assertStringContainsString('<button type="submit" class="is-saved" aria-label="Saved">', $saved);
        $this->assertStringContainsString('<span class="bar-caption">Saved</span>', $saved);
        // the bar toggle flips to remove; the bookmark's note form still
        // posts to the add upsert, so the pin scopes to the bar's form
        $this->assertStringNotContainsString('action="/reader/bookmarkadd/the-rabbit-hole/2" class="inline bar-bookmark"', $saved);
    }

    /** M5: each bookmark row carries an Add note disclosure whose form
     *  posts the note to the existing upsert, the saved note pre-fills the
     *  field (escaped), and the member's reading position leads the list. */
    /** Every other surface that names a chapter uses the same split: the
     *  bare label's page title and end line, the bookmark rows, the story
     *  page's continue line, and the whole-work page, where chapter I keeps
     *  the book's own label even though its position kicker is dropped. */
    public function test_every_chapter_surface_names_a_labelled_title_once(): void
    {
        $sid = (int) $this->db->one("SELECT id FROM stories WHERE slug = 'the-rabbit-hole'")['id'];
        $this->db->query('UPDATE chapters SET title = ? WHERE story_id = ? AND position = 1', ['CHAPTER I. DOWN', $sid]);
        $this->db->query('UPDATE chapters SET title = ? WHERE story_id = ? AND position = 2', ['CHAPTER IV. THE LITTLE ATTIC ROOM', $sid]);
        $this->db->query('UPDATE chapters SET title = ? WHERE story_id = ? AND position = 3', ['PART TWO, Chapter 1', $sid]);
        $bare = $this->client()->get('/story/read/the-rabbit-hole/3')->body;
        $this->assertStringContainsString('<title>Part Two, Chapter 1 - The Rabbit Hole', $bare);
        $this->assertStringContainsString('aria-label="End of Part Two, Chapter 1"', $bare);
        // bookmark rows: the book's label and words, never "II · CHAPTER IV."
        $this->client($this->memberId)->get('/story/read/the-rabbit-hole/3'); // saves the reading position
        $this->client($this->memberId)->postWithToken('/reader/bookmarkadd/the-rabbit-hole/2', []);
        $marked = $this->client($this->memberId)->get('/story/read/the-rabbit-hole/3')->body;
        $this->assertStringContainsString('/story/read/the-rabbit-hole/2">Chapter IV · THE LITTLE ATTIC ROOM</a>', $marked);
        $this->assertStringContainsString('/story/read/the-rabbit-hole/3">Part Two, Chapter 1</a>', $marked, 'the reading position leads the list');
        $this->assertStringNotContainsString('CHAPTER IV.', $marked);
        // the story page's continue line: the book's label, not "Chapter 3"
        $view = $this->client($this->memberId)->get('/story/view/the-rabbit-hole')->body;
        $this->assertMatchesRegularExpression('#<span class="continue-sub">Part Two, Chapter 1 · \d+%</span>#', $view);
        // the whole work: kicker over words, the book's end line, chapter I labelled
        $whole = $this->client()->get('/story/whole/the-rabbit-hole')->body;
        $this->assertStringContainsString('<p class="ch-kicker">Chapter I</p>', $whole, 'chapter I keeps its own label');
        $this->assertStringContainsString('<h2 class="p-name">DOWN</h2>', $whole);
        $this->assertStringContainsString('<p class="ch-kicker">Chapter IV</p>', $whole);
        $this->assertStringContainsString('<h2 class="p-name">THE LITTLE ATTIC ROOM</h2>', $whole);
        $this->assertStringContainsString('aria-label="End of Chapter IV · THE LITTLE ATTIC ROOM"', $whole);
        $this->assertStringContainsString('<p>End of Part Two, Chapter 1</p>', $whole);
        $this->assertStringNotContainsString('CHAPTER IV.', $whole);
    }

    /** A chapter title is author text. Split into label and words, it
     *  still reaches every surface escaped: the kicker, heading, bar line,
     *  end line, next link, bookmark row, continue line and whole page. */
    public function test_a_labelled_title_is_escaped_on_every_surface(): void
    {
        $sid = (int) $this->db->one("SELECT id FROM stories WHERE slug = 'the-rabbit-hole'")['id'];
        $this->db->query('UPDATE chapters SET title = ? WHERE story_id = ? AND position IN (2, 3)', ['CHAPTER IV. <img src=x onerror=alert(1)>', $sid]);
        $member = $this->client($this->memberId);
        $member->get('/story/read/the-rabbit-hole/3');
        $member->postWithToken('/reader/bookmarkadd/the-rabbit-hole/2', []);
        foreach (['/story/read/the-rabbit-hole/2', '/story/read/the-rabbit-hole/3', '/story/view/the-rabbit-hole', '/story/whole/the-rabbit-hole'] as $url) {
            $body = $member->get($url)->body;
            $this->assertStringNotContainsString('<img src=x', $body, $url);
            $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $body, $url);
        }
    }

    public function test_bookmarks_pane_wires_notes_and_where_you_left_off(): void
    {
        $this->client($this->memberId)->postWithToken('/reader/bookmarkadd/the-rabbit-hole/1', []);
        $body = $this->client($this->memberId)->get('/story/read/the-rabbit-hole/2')->body;
        $this->assertStringContainsString('<summary>Add Note</summary>', $body, 'an empty note offers Add Note');
        $this->assertMatchesRegularExpression('#<time class="bm-date" datetime="\d{4}-\d{2}-\d{2}T[^"]+">[A-Z][a-z]{2} \d{1,2}</time>#', $body,
            'each bookmark carries its saved date (M5)');
        $this->assertStringContainsString('<form method="post" action="/reader/bookmarkadd/the-rabbit-hole/1">', $body,
            'the note form targets the bookmark upsert');
        $this->assertStringContainsString('<textarea name="note" rows="2" maxlength="500"></textarea>', $body);
        // a saved note switches the label and pre-fills the field, escaped
        $this->client($this->memberId)->postWithToken('/reader/bookmarkadd/the-rabbit-hole/1', ['note' => 'look <b>here</b>']);
        $noted = $this->client($this->memberId)->get('/story/read/the-rabbit-hole/2')->body;
        $this->assertStringContainsString('<summary>Edit Note</summary>', $noted);
        $this->assertStringContainsString('maxlength="500">look &lt;b&gt;here&lt;/b&gt;</textarea>', $noted);
        $this->assertStringNotContainsString('<b>here</b>', $noted);
        // opening chapter 2 recorded the reading position: it leads the list
        $this->assertStringContainsString('<p class="bm-kind">Where You Left Off</p>', $noted);
        // guests carry none of it
        $guest = $this->client()->get('/story/read/the-rabbit-hole/2')->body;
        $this->assertStringNotContainsString('bm-note-edit', $guest);
        $this->assertStringNotContainsString('Where you left off', $guest);
    }

    /** Focus mode works with scripting off: the Text panel carries a plain
     *  link in (the F key is only a shortcut), and focus mode drops it for
     *  its own exit links (qa-full review). */
    public function test_focus_mode_has_a_plain_link_in(): void
    {
        $body = $this->client()->get('/story/read/the-rabbit-hole/2')->body;
        $this->assertStringContainsString('<a class="focus-entry" href="/story/read/the-rabbit-hole/2?focus=1">Focus Mode</a>', $body);
        $focus = $this->client()->get('/story/read/the-rabbit-hole/2', ['focus' => '1'])->body;
        $this->assertStringNotContainsString('class="focus-entry"', $focus);
    }

    /** The keys module's J/K targets are sibling chapter URLs. They were
     *  built on the current chapter's URL, so chapter 2 pointed at
     *  /story/read/<slug>/2/3, a 404 (qa-full review). */
    public function test_keyboard_navigation_targets_are_real_chapter_urls(): void
    {
        $body = $this->client()->get('/story/read/the-rabbit-hole/2')->body;
        $this->assertStringContainsString('data-prev="/story/read/the-rabbit-hole/1"', $body);
        $this->assertStringContainsString('data-next="/story/read/the-rabbit-hole/3"', $body);
        $this->assertSame(200, $this->client()->get('/story/read/the-rabbit-hole/3')->status, 'the J target resolves');
        $first = $this->client()->get('/story/read/the-rabbit-hole/1')->body;
        $this->assertStringContainsString('data-prev=""', $first, 'no previous chapter, no target');
    }

    public function test_guest_bar_bookmark_is_a_login_link_not_a_form(): void
    {
        $body = $this->client()->get('/story/read/the-rabbit-hole/2')->body;
        $this->assertStringContainsString('<a class="bar-item" href="/auth/login" aria-label="Bookmark">', $body);
        $this->assertStringContainsString('<span class="bar-caption">Bookmark</span>', $body);
        $this->assertStringNotContainsString('bookmarkadd', $body);
        $this->assertStringNotContainsString('bookmarkremove', $body);
    }

    public function test_contents_sheet_is_radio_tabbed_for_members_and_plain_for_guests(): void
    {
        $guest = $this->client()->get('/story/read/the-rabbit-hole/2')->body;
        $this->assertStringContainsString('<div id="contents" class="sheet" role="dialog"', $guest);
        $this->assertStringContainsString('aria-label="Contents"', $guest);
        $this->assertStringNotContainsString('name="ctab"', $guest, 'no tabs without a bookmarks pane behind them');
        // the titled chapter rows, current one marked
        $this->assertStringContainsString('<span class="ch-title">Through</span>', $guest);
        $this->assertStringContainsString('aria-current="page"', $guest);

        $member = $this->client($this->memberId)->get('/story/read/the-rabbit-hole/2')->body;
        $this->assertStringContainsString('aria-label="Contents and Bookmarks"', $member);
        $this->assertStringContainsString('<input type="radio" name="ctab" id="ctab-contents" class="ctab-radio" checked>', $member);
        $this->assertStringContainsString('<input type="radio" name="ctab" id="ctab-bookmarks" class="ctab-radio">', $member);
        // a planted bookmark renders its escaped note plus the remove form
        $this->client($this->memberId)->postWithToken('/reader/bookmarkadd/the-rabbit-hole/2', ['note' => 'stop <here>']);
        $saved = $this->client($this->memberId)->get('/story/read/the-rabbit-hole/2')->body;
        $this->assertStringContainsString('stop &lt;here&gt;', $saved);
        $this->assertStringContainsString('action="/reader/bookmarkremove/the-rabbit-hole/2"', $saved);
    }

    public function test_text_sheet_posts_settings_with_current_values_checked(): void
    {
        $body = $this->client($this->memberId)->get('/story/read/the-rabbit-hole/2')->body;
        $this->assertStringContainsString('<div id="text" class="sheet" role="dialog"', $body);
        $this->assertStringContainsString('<form method="post" action="/reader/settings" class="text-settings" data-js="settings-form" data-js-module="prefs">', $body);
        $this->assertStringContainsString('<input type="hidden" name="return_to" value="/story/read/the-rabbit-hole/2">', $body);
        $this->assertStringContainsString('name="_token"', $body, 'members carry the CSRF token');
        // seven fieldsets: size, typeface, spacing, paragraphs, theme, width, mode
        foreach (['name="size"', 'name="typeface"', 'name="spacing"', 'name="paragraphs"',
                  'name="theme"', 'name="width"', 'name="mode"'] as $radio) {
            $this->assertStringContainsString($radio, $body, "the {$radio} group renders");
        }
        $this->assertSame(7, substr_count($body, '<fieldset>'));
        // the size group is the comp's slider row now: native range 16..24 with
        // the current px readout on the legend line
        $this->assertStringContainsString('<input type="range" name="size" min="16" max="24" step="1" value="19"', $body,
            'cookieless default is 19px');
        $this->assertStringContainsString('aria-label="Text Size"', $body);
        $this->assertStringContainsString('<span class="size-readout">19 px</span>', $body);
        $this->assertStringContainsString('<input type="radio" name="theme" value="auto" checked data-js-pref="theme">', $body);
    }

    public function test_end_of_chapter_block_with_kudos_review_and_next(): void
    {
        $body = $this->client()->get('/story/read/the-rabbit-hole/2')->body;
        // the caption names the chapter when it carries a title, sentence case
        $this->assertStringContainsString('<div class="chapter-end" role="group" aria-label="End of Chapter II · Through">', $body);
        $this->assertStringContainsString('<p>End of Chapter II · Through</p>', $body);
        $this->assertStringContainsString('<span class="dots" aria-hidden="true"></span>', $body);
        $this->assertStringContainsString('action="/kudos/add/the-rabbit-hole"', $body);
        $this->assertStringContainsString('href="/story/view/the-rabbit-hole#reviews">Review · 0</a>', $body,
            'the review action lands on the story reviews, counted from the same query');
        // the comp's next-chapter block: "continues below" kicker over the
        // next chapter's own title, the block itself the link
        $this->assertStringContainsString('<div class="next-chapter">', $body);
        // the spoken pause sits inside the kicker: a hidden ". " after the
        // kicker's line break was read as "continues below . Up"
        $this->assertStringContainsString('<span class="ch-kicker">Chapter III continues below<span class="visually-hidden">.</span></span>', $body,
            'a spoken pause, so the link is not read as one run-on phrase');
        $this->assertStringContainsString('<span class="next-title">Up</span>', $body);
        $this->assertStringNotContainsString('<span class="visually-hidden">. </span>', $body);
        $this->assertStringContainsString('<a href="/story/read/the-rabbit-hole/3">', $body);
        // the last chapter closes without a next block
        $last = $this->client()->get('/story/read/the-rabbit-hole/3')->body;
        $this->assertStringNotContainsString('class="next-chapter"', $last);
        $this->assertStringContainsString('aria-label="End of Chapter III · Up"', $last);
    }

    public function test_focus_variant_renders_dock_and_hides_chrome(): void
    {
        $plain = $this->client()->get('/story/read/the-rabbit-hole/2')->body;
        $this->assertStringNotContainsString('<body class="focus">', $plain);
        $this->assertStringNotContainsString('reader-dock', $plain);
        $focus = $this->client()->get('/story/read/the-rabbit-hole/2', ['focus' => '1'])->body;
        $this->assertStringContainsString('<body class="focus">', $focus, 'the layout hides the site header under body.focus');
        $this->assertStringContainsString('class="reader reader-focus"', $focus);
        $this->assertStringContainsString('<nav class="reader-dock"', $focus);
        $this->assertStringContainsString('href="#contents"', $focus);
        $this->assertStringContainsString('href="#text"', $focus);
        // the exit link is the clean chapter URL
        $this->assertStringContainsString('href="/story/read/the-rabbit-hole/2"', $focus);
        // the focus variant never earns its own canonical URL
        $this->assertStringContainsString('<link rel="canonical" href="https://archive.example/story/read/the-rabbit-hole/2">', $focus);
        $this->assertStringNotContainsString('href="[^"]*focus=1', $focus); // links stay clean; the keys module's data-focus-url attr legitimately carries the query
    }

    public function test_no_javascript_anywhere_on_the_read_page(): void
    {
        $body = $this->client($this->memberId)->get('/story/read/the-rabbit-hole/2')->body;
        // The progressive-enhancement policy (Task 1): exactly one script tag
        // beyond the inert JSON-LD payload, the deferred loader; nothing
        // inline, no event-handler attributes anywhere.
        $this->assertSame(1, preg_match_all('#<script src="/assets/app\.js(\?v=[a-f0-9]{10})?" data-v="[a-f0-9]{0,10}" defer></script>#', $body),
            'only the deferred loader ships');
        $this->assertSame(2, substr_count($body, '<script'),
            'the loader plus the data-only JSON-LD, nothing else');
        $this->assertSame(0, preg_match_all('/\son[a-z]+\s*=/i', $body),
            'no inline event handler attributes ship');
    }

    /** The infinite module's shell wiring (comp M3): the marker rides
     *  .reader-main (the unit container; .reader itself carries the keys
     *  module), .reader carries the initial fetch URL, and the first chapter
     *  is one .chapter-unit exactly like every appended one. The noscript
     *  paths stay: the next-chapter block and the chapter-nav links. */
    public function test_reader_shell_wires_the_infinite_module(): void
    {
        $body = $this->client()->get('/story/read/the-rabbit-hole/2')->body;
        $this->assertStringContainsString('<div class="reader-main" data-js-module="infinite">', $body);
        $this->assertStringContainsString(
            '<div class="chapter-unit" data-read-url="/story/read/the-rabbit-hole/2" data-next-url="/story/fragment/the-rabbit-hole/3">',
            $body);
        $this->assertStringContainsString('data-next-url="/story/fragment/the-rabbit-hole/3"', $body,
            '.reader carries the module\'s initial fetch target');
        $this->assertStringContainsString('<div class="next-chapter">', $body, 'the noscript next-chapter block stays');
        $this->assertStringContainsString('<nav class="chapter-nav"', $body, 'the noscript prev/next links stay');
        // the last chapter stops the module: the empty attribute is the signal
        $last = $this->client()->get('/story/read/the-rabbit-hole/3')->body;
        $this->assertStringContainsString('data-next-url=""', $last);
        $this->assertStringNotContainsString('data-next-url="/story/fragment', $last);
        $this->assertStringContainsString('<div class="chapter-unit" data-read-url="/story/read/the-rabbit-hole/3">', $last);
    }
}
