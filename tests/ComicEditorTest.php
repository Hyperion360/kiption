<?php // tests/ComicEditorTest.php
namespace App\Tests;

use App\Tests\Support\TaxonomyCase;

/** A comic's chapter editor talks about episodes and pages, and a phone can add pages to it. */
final class ComicEditorTest extends TaxonomyCase
{
    private const PAGES = "![](/uploads/00000000000000a1.png)\n\nLow water.\n\n![b](/uploads/00000000000000a2.png)";

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->query("INSERT OR REPLACE INTO settings (key, value) VALUES ('chapter_images_on', '1'), ('uploads_on', '1')");
        \App\Features::init($this->db, []);
    }

    private function story(string $slug, ?string $view): void
    {
        $now = date('c');
        $this->db->query('INSERT INTO stories (author_id, title, slug, summary, comic_view, rating_id, validated, created_at, updated_at) VALUES (?, ?, ?, ?, ?, (SELECT MIN(id) FROM ratings), 1, ?, ?)',
            [$this->authorId, ucfirst($slug), $slug, 's', $view, $now, $now]);
        $this->db->query('INSERT INTO chapters (story_id, position, title, content, word_count, validated, created_at, updated_at) VALUES (?, 1, ?, ?, 2, 1, ?, ?)',
            [(int) $this->db->lastInsertId(), 'Tide', self::PAGES, $now, $now]);
    }

    /** @return array{0: \DOMXPath, 1: string} the page, and the text a reader of it sees outside scripts */
    private function editor(string $path): array
    {
        $response = $this->client($this->authorId)->get($path);
        $this->assertSame(200, $response->status, $path);
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8">' . $response->body);
        $x = new \DOMXPath($doc);
        return [$x, preg_replace('/\s+/', ' ', (string) $x->evaluate('string(//form[@id="chapter-editor-form"])'))];
    }

    public function test_a_comic_chapter_is_an_episode_counted_in_pages(): void
    {
        $this->story('saltglass', 'rtl');
        [$x, $text] = $this->editor('/chapter/edit/saltglass/1');
        foreach (['Episode 1 · Published', 'Pages: 2', 'Episodes', 'New Episode', 'Delete Episode 1?'] as $want) {
            $this->assertStringContainsString($want, $text);
        }
        $this->assertSame(0, preg_match('/\bChapter\b|\bwords\b/', $text, $found), $text . ' | ' . ($found[0] ?? ''));
        $form = '//form[@id="chapter-editor-form"]';
        $this->assertSame('pages', $x->evaluate("string($form/@data-writer-unit)"));
        $this->assertSame('Edit Episode 1', $x->evaluate("string($form/h1)"));
        $this->assertSame('Pages: {n}', json_decode($x->evaluate("string($form/@data-writer-labels)"), true)['words']);
        $this->assertSame(0, $x->query('//*[@data-writer-count-selection]')->length);
        $box = $x->query('//textarea[@name="content"]')->item(0);
        $this->assertTrue($box->hasAttribute('data-epigraph-comic'));
        $this->assertSame('Add Pages', $box->getAttribute('data-epigraph-add-pages'));
    }

    public function test_the_new_episode_page_says_so(): void
    {
        $this->story('saltglass', 'scroll');
        [$x, $text] = $this->editor('/chapter/new/saltglass');
        $this->assertStringContainsString('Episode 2 · Draft', $text);
        $this->assertStringContainsString('Publish Episode', $text);
        $this->assertStringContainsString('Pages: 0', $text);
        $this->assertSame('New Episode', $x->evaluate('string(//form[@id="chapter-editor-form"]/h1)'));
    }

    public function test_prose_and_a_comic_with_images_switched_off_keep_the_chapter_wording(): void
    {
        $this->story('plain', null);
        $this->story('saltglass', 'scroll');
        [$x, $text] = $this->editor('/chapter/edit/plain/1');
        $this->assertStringContainsString('Chapter I · Published', $text);
        $this->assertSame('', $x->evaluate('string(//form[@id="chapter-editor-form"]/@data-writer-unit)'));
        $this->assertFalse($x->query('//textarea[@name="content"]')->item(0)->hasAttribute('data-epigraph-comic'));
        $this->db->query("UPDATE settings SET value = '0' WHERE key = 'chapter_images_on'");
        \App\Features::reset();
        \App\Features::init($this->db, []);
        [, $text] = $this->editor('/chapter/edit/saltglass/1');
        $this->assertStringContainsString('Chapter I · Published', $text);
    }
}
