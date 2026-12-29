<?php // tests/ComicSaveTest.php
namespace App\Tests;

use App\Extension\Gate;
use App\Tests\Support\FakeGate;
use App\Tests\Support\TaxonomyCase;
use Kip\Testing\TestClient;

/** Making a story a comic and writing its episodes. */
final class ComicSaveTest extends TaxonomyCase
{
    private const SRC = '/uploads/00000000000000a1.png';

    private int $rating = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->query("INSERT OR REPLACE INTO settings (key, value) VALUES ('chapter_images_on', '1'), ('min_words', '50')");
        \App\Features::init($this->db, []);
        $this->rating = (int) $this->row("SELECT id FROM ratings WHERE label='Teen'")['id'];
        $uploads = sys_get_temp_dir() . '/kiption-tax-upl';
        if (!is_dir($uploads)) mkdir($uploads, 0775, true);
        imagepng(imagecreatetruecolor(8, 12), $uploads . '/' . basename(self::SRC));
        $this->db->query('INSERT INTO author_images (owner_id, path, content_sha256, upload_key, created_at) VALUES (?, ?, ?, NULL, ?)',
            [$this->authorId, self::SRC, 'x', date('c')]);
    }

    protected function tearDown(): void
    {
        Gate::reset();
        FakeGate::reset();
        parent::tearDown();
    }

    private function author(): TestClient
    {
        return $this->client($this->authorId);
    }

    private function view(string $slug): ?string
    {
        return $this->row('SELECT comic_view FROM stories WHERE slug = ?', [$slug])['comic_view'] ?? null;
    }

    private function story(array $extra = []): array
    {
        return $extra + ['title' => 'Saltglass', 'summary' => 'A comic.', 'rating_id' => (string) $this->rating];
    }

    private function draftComic(): void
    {
        $r = $this->author()->postWithToken('/story/create', $this->story(['comic_view' => 'rtl', 'content' => '![](' . self::SRC . ')', 'draft' => '1']));
        $this->assertSame(302, $r->status, $r->body);
    }

    private function choice(string $path): string
    {
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8">' . $this->author()->get($path)->body);
        $x = new \DOMXPath($doc);
        $this->assertSame(1, $x->query('//select[@name="comic_view"]')->length, $path);
        return $x->evaluate('string(//select[@name="comic_view"]/option[@selected]/@value)');
    }

    public function test_the_first_episode_of_a_new_comic_needs_no_words_and_no_description(): void
    {
        $r = $this->author()->postWithToken('/story/create', $this->story(['comic_view' => 'scroll', 'content' => '![](' . self::SRC . ')']));
        $this->assertSame(302, $r->status, $r->body);
        $this->assertSame('scroll', $this->view('saltglass'));
    }

    public function test_an_ordinary_story_still_needs_words_and_descriptions(): void
    {
        $r = $this->author()->postWithToken('/story/create', $this->story(['comic_view' => '', 'content' => '![](' . self::SRC . ')']));
        $this->assertSame(422, $r->status);
        $this->assertNull($this->row("SELECT id FROM stories WHERE slug = 'saltglass'"));
    }

    public function test_the_story_form_sets_keeps_and_clears_the_view(): void
    {
        $r = $this->author()->postWithToken('/story/create', $this->story(['comic_view' => 'ltr']));
        $this->assertSame(302, $r->status, $r->body);
        $this->assertSame('ltr', $this->view('saltglass'));
        $this->assertSame('ltr', $this->choice('/story/edit/saltglass'));
        // a form without the field (images switched off) leaves the choice alone
        $this->author()->postWithToken('/story/update/saltglass', $this->story());
        $this->assertSame('ltr', $this->view('saltglass'));
        $this->author()->postWithToken('/story/update/saltglass', $this->story(['comic_view' => '']));
        $this->assertNull($this->view('saltglass'));
        $this->assertSame('', $this->choice('/story/edit/saltglass'));
    }

    public function test_a_refused_save_keeps_the_picked_view(): void
    {
        $r = $this->author()->postWithToken('/story/create', ['title' => '', 'comic_view' => 'rtl', 'rating_id' => (string) $this->rating]);
        $this->assertSame(422, $r->status);
        $this->assertMatchesRegularExpression('/<option value="rtl" selected>/', $r->body);
    }

    public function test_later_episodes_of_a_comic_are_pictures_only(): void
    {
        $this->author()->postWithToken('/story/create', $this->story(['comic_view' => 'scroll', 'content' => '![](' . self::SRC . ')']));
        $r = $this->author()->postWithToken('/chapter/create/saltglass', ['title' => 'Two', 'content' => '![](' . self::SRC . ")\n![](" . self::SRC . ')']);
        $this->assertSame(302, $r->status, $r->body);
        $this->assertSame(2, $this->n("SELECT COUNT(*) AS c FROM chapters c JOIN stories s ON s.id = c.story_id WHERE s.slug = 'saltglass'"));
        $revision = \App\ChapterRevision::of((array) $this->row("SELECT ch.* FROM chapters ch JOIN stories s ON s.id = ch.story_id WHERE s.slug = 'saltglass' AND ch.position = 2"));
        $edit = $this->author()->get('/chapter/edit/saltglass/2')->body;
        preg_match('/name="base_revision" value="([a-f0-9]{64})"/', $edit, $m);
        $r = $this->author()->postWithToken('/chapter/update/saltglass/2', ['title' => 'Two', 'content' => '![](' . self::SRC . ')', 'base_revision' => $m[1] ?? $revision]);
        $this->assertSame(302, $r->status, $r->body);
        $this->assertSame('![](' . self::SRC . ')', $this->row("SELECT ch.content FROM chapters ch JOIN stories s ON s.id = ch.story_id WHERE s.slug = 'saltglass' AND ch.position = 2")['content']);
    }

    public function test_the_draft_editor_shows_and_saves_the_view(): void
    {
        $this->draftComic();
        $this->assertSame('rtl', $this->view('saltglass'));
        $this->assertSame('rtl', $this->choice('/chapter/edit/saltglass/1'));
        preg_match('/name="base_revision" value="([a-f0-9]{64})"/', $this->author()->get('/chapter/edit/saltglass/1')->body, $m);
        $r = $this->author()->postWithToken('/chapter/update/saltglass/1', ['story_title' => 'Saltglass', 'rating_id' => (string) $this->rating,
            'comic_view' => 'scroll', 'content' => '![](' . self::SRC . ')', 'base_revision' => $m[1], 'draft' => '1']);
        $this->assertSame(302, $r->status, $r->body);
        $this->assertSame('scroll', $this->view('saltglass'));
    }

    public function test_the_select_is_offered_only_while_chapter_images_are_on(): void
    {
        $this->assertSame('', $this->choice('/story/new'));
        $this->db->query("UPDATE settings SET value = '0' WHERE key = 'chapter_images_on'");
        \App\Features::init($this->db, []);
        $this->assertStringNotContainsString('name="comic_view"', $this->author()->get('/story/new')->body);
    }

    public function test_a_gate_can_add_to_the_end_of_an_episode(): void
    {
        $this->author()->postWithToken('/story/create', $this->story(['comic_view' => 'scroll', 'content' => '![](' . self::SRC . ')']));
        $this->db->query("UPDATE stories SET validated = 1 WHERE slug = 'saltglass'");
        $this->db->query('UPDATE chapters SET validated = 1');
        Gate::init(['chapter_gate' => FakeGate::class]);
        $r = $this->client()->get('/story/read/saltglass/1');
        $this->assertStringContainsString('data-gate="follow"', $r->body);
        $this->assertSame(['saltglass', 1, true], [FakeGate::$seen['follow']['slug'], FakeGate::$seen['follow']['position'], FakeGate::$seen['follow']['latest']]);
    }
}
