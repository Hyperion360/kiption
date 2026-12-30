<?php // tests/ComicTest.php
namespace App\Tests;
use App\Comic;
use App\Tests\Support\QueryTap;
use Kip\App;
use Kip\Database;
use Kip\Http\Request;
use App\Tests\Support\TaxonomyCase;

final class ComicTest extends TaxonomyCase
{
    private const A = '/uploads/00000000000000a1.png';
    private const B = '/uploads/00000000000000b2.png';
    private const GONE = '/uploads/00000000000000c3.png';

    private string $uploads = '';

    protected function setUp(): void
    {
        parent::setUp();
        \App\Features::init($this->db, []);
        $this->images(true);
        $this->uploads = sys_get_temp_dir() . '/kiption-tax-upl';
        if (!is_dir($this->uploads)) mkdir($this->uploads, 0775, true);
        foreach ([self::A => [8, 12], self::B => [6, 9]] as $src => [$w, $h]) {
            $im = imagecreatetruecolor($w, $h);
            imagepng($im, $this->uploads . '/' . basename($src));
        }
        @unlink($this->uploads . '/' . basename(self::GONE));
    }

    private function images(bool $on): void
    {
        $this->db->query("INSERT OR REPLACE INTO settings (key, value) VALUES ('chapter_images_on', ?)", [$on ? '1' : '0']);
        \App\Features::init($this->db, []);
    }

    /** A published comic by the demo author: episode 1 has two pages, a note, and a gap; episode 2 has one page. */
    private function comic(string $view = 'scroll'): string
    {
        $rating = (int) $this->row("SELECT id FROM ratings WHERE label='Teen'")['id'];
        $now = '2025-03-04T10:00:00Z';
        $this->db->query("INSERT INTO stories (slug, title, summary, author_id, rating_id, validated, word_count, comic_view, created_at, updated_at)
            VALUES ('salt', 'Saltglass', 'A comic.', ?, ?, 1, 0, ?, ?, ?)", [$this->authorId, $rating, $view, $now, $now]);
        $story = (int) $this->db->lastInsertId();
        $one = '![](' . self::A . ")\n![The lamp goes out](" . self::B . ")\n\nA quiet *night*.\n\n![](" . self::GONE . ')';
        foreach ([[1, 'Low Water', $one, '2025-03-04T10:00:00Z'], [2, 'A Borrowed Oar', '![](' . self::A . ')', '2025-03-11T10:00:00Z']] as [$pos, $title, $content, $at]) {
            $this->db->query('INSERT INTO chapters (story_id, position, title, content, validated, word_count, created_at, updated_at) VALUES (?, ?, ?, ?, 1, 0, ?, ?)',
                [$story, $pos, $title, $content, $at, $at]);
        }
        return 'salt';
    }

    private function xp(string $html): \DOMXPath
    {
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        return new \DOMXPath($doc);
    }

    public function test_image_only_lines_are_pages_and_the_rest_is_text(): void
    {
        $md = "Intro.\n![a](" . self::A . ")\n![](" . self::B . ") ![](https://example.test/p.jpg)\n\nOutro with ![i](" . self::A . ') inline.';
        $this->assertSame([
            ['text' => 'Intro.'],
            ['src' => self::A, 'alt' => 'a'],
            ['src' => self::B, 'alt' => ''],
            ['src' => 'https://example.test/p.jpg', 'alt' => ''],
            ['text' => 'Outro with ![i](' . self::A . ') inline.'],
        ], Comic::blocks($md));
    }

    public function test_a_very_long_line_of_pages_or_address_still_reads_as_pages(): void
    {
        $blocks = Comic::blocks(str_repeat('![a](/uploads/00000000000000a1.png) ', 3000));
        $this->assertCount(3000, $blocks);
        $long = 'https://example.test/' . str_repeat('a', 20000) . '_(1).png';
        $this->assertSame([['src' => $long, 'alt' => 'a']], Comic::blocks('![a](' . $long . ')'));
        $this->assertStringContainsString($long, \App\Markdown::render('[page](' . $long . ')'));
    }

    public function test_the_view_is_the_asked_one_then_the_kept_one_then_the_creators(): void
    {
        $this->assertSame('ltr', Comic::view('ltr', 'rtl', 'scroll'));
        $this->assertSame('rtl', Comic::view(null, 'rtl', 'scroll'));
        $this->assertSame('rtl', Comic::view('sideways', 'nope', 'rtl'));
        $this->assertSame('scroll', Comic::view(['x'], null, 'junk'));
    }

    public function test_local_image_addresses_are_never_counted_as_words(): void
    {
        $this->assertSame(2, \App\Markdown::wordCount('![two words](' . self::A . ')'));
        $this->assertSame(0, \App\Markdown::wordCount('![](' . self::A . ")\n![](" . self::B . ')'));
    }

    public function test_the_scroll_view_stacks_sized_lazy_pages_with_anchors(): void
    {
        $r = $this->client()->get('/story/read/' . $this->comic() . '/1');
        $this->assertSame(200, $r->status);
        $x = $this->xp($r->body);
        $this->assertSame(1, $x->query('//div[contains(concat(" ",@class," ")," reader ") and contains(@class,"comic") and not(contains(@class,"comic-paged"))]')->length);
        $pages = $x->query('//article//div[@class="comic-page"]');
        $this->assertSame(3, $pages->length);
        $this->assertSame(['e1p1', 'e1p2', 'e1p3'], array_map(static fn($n) => $n->getAttribute('id'), iterator_to_array($pages)));
        $img = $x->query('//div[@id="e1p1"]/img')->item(0);
        $this->assertSame(['8', '12', 'Episode 1, page 1 of 3', ''], [$img->getAttribute('width'), $img->getAttribute('height'), $img->getAttribute('alt'), $img->getAttribute('loading')]);
        $this->assertSame('The lamp goes out', $x->evaluate('string(//div[@id="e1p2"]/img/@alt)'));
        $this->assertSame('Missing Image', $x->evaluate('normalize-space(//div[@id="e1p3"]/*[contains(@class,"comic-missing")])'));
        $this->assertSame('/story/read/salt/1?view=ltr#e1p2', $x->evaluate('string(//div[@id="e1p2"]/a[contains(@class,"comic-num")]/@href)'));
        $this->assertSame('Page 2 of 3', $x->evaluate('normalize-space(//div[@id="e1p2"]/a)'));
        $this->assertStringContainsString('A quiet <em>night</em>.', $r->body);
        // no text settings, no words or roman numerals
        $this->assertSame(0, $x->query('//*[@id="text"]')->length);
        $this->assertSame('1 / 2', $x->evaluate('normalize-space(//nav[contains(@class,"reader-bar")]//span[@class="bar-count"])'));
        $this->assertSame('Episode', $x->evaluate('normalize-space(//nav[contains(@class,"reader-bar")]//span[@class="bar-chapter"]/span[@class="bar-caption"])'));
        $this->assertSame(['1', '2'], array_map(static fn($n) => trim($n->textContent), iterator_to_array($x->query('//*[@id="contents"]//span[@class="ch-num"]'))));
        $this->assertStringContainsString('Mar 4, 2025', $x->evaluate('string(//div[contains(@class,"chapter-end")])'));
        $this->assertSame('Episode 2', $x->evaluate('normalize-space(//div[@class="next-chapter"]//span[@class="ch-kicker"]/text())'));
        $this->assertSame('/story/fragment/salt/2', $x->evaluate('string(//div[contains(@class,"reader ")]/@data-next-url)'));
    }

    public function test_an_untitled_next_episode_is_linked_by_its_number(): void
    {
        $slug = $this->comic();
        $this->db->query("UPDATE chapters SET title = '' WHERE position = 2");
        $x = $this->xp($this->client()->get('/story/read/' . $slug . '/1')->body);
        $this->assertSame('Episode 2', $x->evaluate('normalize-space(//div[@class="next-chapter"]//span[@class="next-title"])'));
        $this->assertSame(0, $x->query('//div[@class="next-chapter"]//span[@class="ch-kicker"]')->length);
    }

    public function test_the_fragment_carries_the_next_episode_in_scroll_form(): void
    {
        $r = $this->client()->get('/story/fragment/' . $this->comic('rtl') . '/2');
        $this->assertSame(200, $r->status);
        $x = $this->xp($r->body);
        $this->assertSame(1, $x->query('//div[@class="chapter-unit"]//article[contains(@class,"h-entry")]//div[@id="e2p1"]')->length);
        $this->assertSame('/story/read/salt/2?view=rtl#e2p1', $x->evaluate('string(//div[@id="e2p1"]/a/@href)'));
    }

    public function test_the_paged_views_give_one_slide_per_page_in_their_direction(): void
    {
        $slug = $this->comic();
        foreach (['ltr' => ['Pages, left to right', ''], 'rtl' => ['Pages, right to left', 'rtl']] as $view => [$label, $dir]) {
            $r = $this->client()->get('/story/read/' . $slug . '/1', ['view' => $view]);
            $x = $this->xp($r->body);
            $strip = $x->query('//div[@class="comic-strip"]')->item(0);
            $this->assertNotNull($strip, $view);
            $this->assertSame([$label, $dir, '0', 'region'], [$strip->getAttribute('aria-label'), $strip->getAttribute('dir'), $strip->getAttribute('tabindex'), $strip->getAttribute('role')]);
            // three pages, one unnumbered text slide, and the closing slide
            $this->assertSame(5, $x->query('//div[@class="comic-strip"]/section')->length);
            // the page controls mirror with the strip, so Next sits on the side the reader is heading;
            // the page number itself always reads left to right
            $this->assertSame(0, $x->query('//nav[@class="comic-turn" and @dir]')->length);
            $this->assertSame('ltr', $x->evaluate('string(//section[@id="e1p2"]//a[@class="comic-num"]/@dir)'));
            $this->assertSame(1, $x->query('//section[@id="e1end"]//div[@class="chapter-end"]')->length);
            $this->assertSame(0, $x->query('//section[@id="e1p1"]//a[normalize-space()="Previous"]')->length);
            $this->assertSame('#e1p1', $x->evaluate('string(//section[@id="e1p2"]//a[normalize-space()="Previous"]/@href)'));
            $this->assertSame('#e1end', $x->evaluate('string(//section[@id="e1p3"]//a[normalize-space()="Next"]/@href)'));
            $this->assertSame('/story/read/salt/1?view=scroll#e1p2', $x->evaluate('string(//section[@id="e1p2"]//a[contains(@class,"comic-num")]/@href)'));
            $this->assertStringNotContainsString('/story/fragment/', $r->body);
            $this->assertSame('/story/read/salt/2#e2', $x->evaluate('string(//section[@id="e1end"]/nav/a[normalize-space()="Next"]/@href)'));
            $this->assertSame('e1', $x->evaluate('string(//article[contains(@class,"h-entry")]/@id)'), 'the anchor an episode link lands on');
            $this->assertSame('/story/read/salt/2#e2', $x->evaluate('string(//section[@id="e1end"]//div[@class="next-chapter"]/a/@href)'));
        }
    }

    public function test_the_readers_choice_is_offered_without_script_and_kept_in_its_own_cookie(): void
    {
        $slug = $this->comic('rtl');
        $guest = $this->client();
        $first = $guest->get('/story/read/' . $slug . '/1');
        $x = $this->xp($first->body);
        $this->assertSame(1, $x->query('//div[contains(@class,"comic-rtl")]')->length, "the creator's direction is the default");
        $this->assertSame(
            ['/story/read/salt/1?view=scroll#e1p1', '/story/read/salt/1?view=ltr#e1p1', '/story/read/salt/1?view=rtl#e1p1'],
            array_map(static fn($n) => $n->getAttribute('href'), iterator_to_array($x->query('//*[@id="view"]//ul//a'))));
        $this->assertSame(1, $x->query('//*[@id="view"]//a[@aria-current="true"]')->length);
        $this->assertStringContainsString("Demo Author's choice.", $x->evaluate('string(//*[@id="view"]//a[@aria-current="true"])'));
        $switched = $guest->get('/story/read/' . $slug . '/1', ['view' => 'scroll']);
        $this->assertStringContainsString('comic=scroll', implode(' ', (array) ($switched->headers['Set-Cookie'] ?? '')));
        $this->assertStringContainsString('<link rel="canonical" href="https://archive.example/story/read/salt/1"', $switched->body);
        $kept = $guest->get('/story/read/' . $slug . '/2');
        $this->assertSame(1, $this->xp($kept->body)->query('//div[@class="comic-page"]')->length);
    }

    public function test_images_switched_off_reads_as_an_ordinary_chapter(): void
    {
        $slug = $this->comic();
        $this->images(false);
        $r = $this->client()->get('/story/read/' . $slug . '/1');
        $this->assertStringNotContainsString('comic-page', $r->body);
    }

    public function test_the_story_page_and_listings_speak_of_episodes(): void
    {
        $slug = $this->comic();
        $view = $this->client()->get('/story/view/' . $slug);
        $x = $this->xp($view->body);
        $this->assertSame(1, $x->query('//article[contains(@class,"is-comic")]')->length);
        $this->assertSame('/story/read/salt/1', $x->evaluate('string(//a[contains(@class,"continue-cta")]/@href)'));
        $this->assertSame('Read Episode 1', $x->evaluate('normalize-space(//a[contains(@class,"continue-cta")])'));
        $meta = $x->evaluate('normalize-space(//p[contains(@class,"meta-line")])');
        $this->assertStringContainsString('2 episodes', $meta);
        $page = $this->xp($view->body);
        $this->assertSame('Episodes', $page->evaluate('string(//h2[@id="chapters-h"])'));
        $this->assertSame('2', $page->evaluate('string(//dl[@class="story-stats"]/div[dt="Episodes"]/dd)'));
        $this->assertStringNotContainsString('words', $meta);
        $this->assertStringNotContainsString('min', $meta);
        $this->assertSame(['1', '2'], array_map(static fn($n) => trim($n->textContent), iterator_to_array($x->query('//ol[@class="chapter-list"]//span[@class="ch-num"]'))));
        $this->assertStringContainsString('Downloads leave out the comic pages.', $view->body);
        $list = $this->client()->get('/browse/recent')->body;
        $card = $this->xp($list)->evaluate('string(//li[@class="story-card"][.//a[@href="/story/view/salt"]])');
        $this->assertStringNotContainsString('words', $card);
    }

    public function test_the_feed_and_downloads_never_leak_an_image_address(): void
    {
        $slug = $this->comic();
        $this->assertStringNotContainsString('/uploads/', $this->client()->get('/feed')->body);
        $this->assertStringNotContainsString('/uploads/', $this->client()->get('/story/download/' . $slug . '/html')->body);
    }

    public function test_a_member_resumes_by_episode_and_progress_counts_images(): void
    {
        $slug = $this->comic();
        $member = $this->client($this->memberId);
        $member->get('/story/read/' . $slug . '/1');
        $x = $this->xp($member->get('/story/view/' . $slug)->body);
        $this->assertSame('Continue Reading Episode 1 · 75%', $x->evaluate('normalize-space(//a[contains(@class,"continue-cta")])'));
    }

    public function test_listings_and_the_reader_count_the_same_pages(): void
    {
        $slug = $this->comic();
        $this->db->query("UPDATE chapters SET content = content || char(10) || '![](https://example.test/p.jpg)' WHERE position = 2");
        $weights = $this->db->all('SELECT ' . Comic::weightSql('c', 's') . ' AS w FROM chapters c JOIN stories s ON s.id = c.story_id WHERE s.slug = ? ORDER BY c.position', [$slug]);
        $this->assertSame([3, 2], array_map(static fn(array $r): int => (int) $r['w'], $weights));
    }

    public function test_series_challenge_and_whole_views_give_a_comic_no_word_count(): void
    {
        $slug = $this->comic();
        $story = (int) $this->row("SELECT id FROM stories WHERE slug = 'salt'")['id'];
        $this->db->query("INSERT INTO series (title, slug, summary, owner_id, membership) VALUES ('Tides', 'tides', '', ?, 'open')", [$this->authorId]);
        $this->db->query("INSERT INTO series_items (series_id, story_id, position, confirmed) VALUES (?, ?, 1, 1)", [(int) $this->db->lastInsertId(), $story]);
        $this->db->query("INSERT INTO challenges (title, slug, summary, owner_id, membership) VALUES ('Ink', 'ink', '', ?, 'open')", [$this->authorId]);
        $this->db->query("INSERT INTO challenge_items (challenge_id, story_id, position, confirmed) VALUES (?, ?, 1, 1)", [(int) $this->db->lastInsertId(), $story]);
        foreach (['/series/view/tides', '/challenges/view/ink', '/story/whole/' . $slug] as $url) {
            $r = $this->client()->get($url);
            $this->assertStringContainsString('Saltglass', $r->body, $url);
            $this->assertDoesNotMatchRegularExpression('/\b0 words\b/', $r->body, $url);
        }
    }

    public function test_a_password_locked_comic_shows_no_page_in_any_view(): void
    {
        $slug = $this->comic();
        $this->db->query("UPDATE stories SET access_hash = ? WHERE slug = 'salt'", [password_hash('open-sesame', PASSWORD_DEFAULT)]);
        foreach (['read/' . $slug . '/1', 'read/' . $slug . '/1?view=ltr', 'view/' . $slug, 'whole/' . $slug] as $path) {
            $r = $this->client()->get('/story/' . $path);
            $this->assertStringNotContainsString(self::A, $r->body, $path);
            $this->assertStringNotContainsString(self::B, $r->body, $path);
        }
    }

    public function test_the_edit_page_of_a_comic_speaks_of_episodes(): void
    {
        $slug = $this->comic();
        $body = $this->client($this->authorId)->get('/story/edit/' . $slug)->body;
        $this->assertStringContainsString('<h2>Episodes</h2>', $body);
        $this->assertMatchesRegularExpression('~/chapter/edit/salt/1">Episode 1\b~', $body);
        $this->assertStringContainsString('>New Episode</a>', $body);
        $this->assertStringContainsString('Comic Reading View', $body);
    }

    public function test_phone_and_desktop_rules_for_the_new_screens(): void
    {
        $css = file_get_contents(dirname(__DIR__) . '/public/assets/reader.css');
        // desktop comics name the episode; long titles in the phone editor get an ellipsis
        $this->assertStringContainsString('.reader.comic .reader-head:not(.reader-breadcrumb) .rt-chapter { display: block; }', $css);
        $this->assertStringContainsString('.ed-story { display: block; min-height: 44px; line-height: 44px; }', $css);
        // touch screens have no keyboard to hint at
        $this->assertMatchesRegularExpression('/@media \(hover: none\) and \(pointer: coarse\) \{ \.queue-keys, \.has-keys \.queue-cap \{ display: none; \} \}/', $css);
    }

    public function test_the_whole_work_view_names_episodes(): void
    {
        $slug = $this->comic();
        $this->db->query("UPDATE chapters SET title = '' WHERE position = 2");
        $body = $this->client()->get('/story/whole/' . $slug)->body;
        $this->assertStringContainsString('<h2 class="p-name">Episode 2</h2>', $body);
        $this->assertStringContainsString('End of Episode 2', $body);
        $this->assertStringNotContainsString('Chapter 2', $body);
        $this->assertStringNotContainsString('Chapter I', $body);
    }

    public function test_the_comic_choice_and_the_story_write_land_together(): void
    {
        $slug = $this->comic();
        try {
            Comic::savingView($this->db, $slug, 'rtl', static fn() => throw new \RuntimeException('refused'));
            $this->fail('the write was refused');
        } catch (\RuntimeException) {
        }
        $this->assertSame('scroll', $this->row("SELECT comic_view FROM stories WHERE slug = 'salt'")['comic_view']);
        $this->assertSame('done', Comic::savingView($this->db, $slug, 'ltr', static fn() => 'done'));
        $this->assertSame('ltr', $this->row("SELECT comic_view FROM stories WHERE slug = 'salt'")['comic_view']);
    }

    public function test_a_beacon_recreated_by_infinite_scroll_stays_one_pixel(): void
    {
        // infinite.js rebuilds the parked beacon without a class, so the rule
        // that keeps it out of the comic's full-width images must match by src
        $css = file_get_contents(dirname(__DIR__) . '/public/assets/reader.css');
        $this->assertMatchesRegularExpression('/\.comic img\[src\^="\/beacon\/"\]\s*\{[^}]*width:\s*1px;\s*height:\s*1px/', $css);
    }

    public function test_comic_pages_stay_inside_the_one_query_budget(): void
    {
        $slug = $this->comic();
        foreach ([['/story/read/%s/1', []], ['/story/read/%s/1', ['view' => 'rtl']], ['/story/fragment/%s/2', []],
            ['/story/view/%s', []], ['/story/read/%s/whole', []]] as [$path, $get]) {
            $app = new App(['app_dir' => dirname(__DIR__) . '/app', 'env' => 'prod', 'views' => dirname(__DIR__) . '/app/views',
                'db' => ['dsn' => 'sqlite:' . $this->path], 'log_db' => ['dsn' => 'sqlite::memory:'],
                'uploads' => ['dir' => $this->uploads]]);
            $db = $app->container->make(Database::class);
            $queries = 0;
            QueryTap::on($db, static function () use (&$queries): void { $queries++; });
            $path = sprintf($path, $slug);
            $res = $app->handle(new Request('GET', $path, $get, [], []));
            QueryTap::off($db);
            $this->assertSame(200, $res->status, $path);
            $this->assertStringContainsString('Saltglass', $res->body, $path);
            $this->assertSame(1, $queries, "{$path} ran {$queries} content queries, budget is 1");
        }
    }
}
