<?php // tests/LegacyRedirectsTest.php
namespace App\Tests;
use PHPUnit\Framework\Attributes\Medium;
use App\Import\LegacyRedirects;
use Kip\Database;
use Kip\Http\Request;
use PHPUnit\Framework\TestCase;

#[Medium]
final class LegacyRedirectsTest extends TestCase
{
    private string $path = '';
    private Database $db;

    protected function setUp(): void
    {
        $this->path = \App\Tests\Support\SchemaTemplate::seededPath('kiption-301-');
        $this->db = new Database('sqlite:' . $this->path);
        (new \Kip\Migrations\Migrator($this->db, \App\Tests\Support\AppLayout::migrations()))->migrate();
        // a committed import's map state, minimal: story 7 -> our seeded story
        $this->db->query("INSERT INTO import_map (legacy_table, legacy_id, new_table, new_id, run_id) VALUES ('fanfiction_stories', '7', 'stories', (SELECT id FROM stories WHERE slug = 'the-rabbit-hole'), 1)");
        $this->db->query("INSERT INTO import_map (legacy_table, legacy_id, new_table, new_id, run_id) VALUES ('fanfiction_authors', '1', 'users', (SELECT id FROM users WHERE penname = 'Demo Author'), 1)");
        (new LegacyRedirects())->writeForImport($this->db);
    }

    protected function tearDown(): void
    {
        @unlink($this->path); @unlink($this->path . '-wal'); @unlink($this->path . '-shm');
        @unlink(substr($this->path, 0, -7)); // the bare tempnam stub behind the .sqlite suffix
    }

    public function test_every_legacy_shape_redirects_to_current_slugs(): void
    {
        $l = new LegacyRedirects();
        $this->assertSame('/story/view/the-rabbit-hole', $l->lookup(new Request('GET', '/viewstory.php', ['sid' => '7'], [], []), $this->db));
        $this->assertSame('/user/view/demo-author', $l->lookup(new Request('GET', '/viewuser.php', ['uid' => '1'], [], []), $this->db));
        $this->assertNull($l->lookup(new Request('GET', '/viewstory.php', ['sid' => '999'], [], []), $this->db));
        $this->assertNull($l->lookup(new Request('GET', '/browse.php', ['catid' => '1'], [], []), $this->db), 'category shapes need the category map');
        $this->assertNull($l->lookup(new Request('GET', '/story/view/x', [], [], []), $this->db), 'non-legacy paths never consult');
    }

    public function test_reviews_shape_uses_item_and_type_order_insensitively(): void
    {
        $l = new LegacyRedirects();
        $this->assertSame('/story/view/the-rabbit-hole',
            $l->lookup(new Request('GET', '/reviews.php', ['type' => 'ST', 'item' => '7'], [], []), $this->db));
        $this->assertSame('/story/view/the-rabbit-hole',
            $l->lookup(new Request('GET', '/reviews.php', ['item' => '7', 'type' => 'ST'], [], []), $this->db));
        $this->assertNull($l->lookup(new Request('GET', '/reviews.php', ['sid' => '7'], [], []), $this->db), 'the old single-param shape never matched real eFiction links');
    }

    public function test_series_and_category_shapes_and_deleted_entities(): void
    {
        $this->db->query("INSERT INTO import_map (legacy_table, legacy_id, new_table, new_id, run_id) VALUES ('fanfiction_series', '2', 'series', (SELECT id FROM series WHERE slug = 'down-the-rabbit-hole'), 1)");
        $this->db->query("INSERT INTO import_map (legacy_table, legacy_id, new_table, new_id, run_id) VALUES ('fanfiction_categories', '1', 'categories', (SELECT id FROM categories WHERE slug = 'general'), 1)");
        (new LegacyRedirects())->writeForImport($this->db);
        $l = new LegacyRedirects();
        $this->assertSame('/series/view/down-the-rabbit-hole', $l->lookup(new Request('GET', '/viewseries.php', ['seriesid' => '2'], [], []), $this->db));
        $this->assertSame('/browse/category/general', $l->lookup(new Request('GET', '/browse.php', ['catid' => '1'], [], []), $this->db));
        // entity gone after the import: the map row survives, the slug does not -> honest fallthrough
        $this->db->query('DELETE FROM series WHERE slug = ?', ['down-the-rabbit-hole']);
        $this->assertNull($l->lookup(new Request('GET', '/viewseries.php', ['seriesid' => '2'], [], []), $this->db));
        // an unmapped target_type can never build a URL
        $this->db->query("INSERT INTO legacy_urls (legacy_path, params, target_type, target_id) VALUES ('viewstory.php', 'sid=42', 'page', 1)");
        $this->assertNull($l->lookup(new Request('GET', '/viewstory.php', ['sid' => '42'], [], []), $this->db));
    }

    /** The new address carries the title or pen name, so it must not be handed
     *  out for a page that nobody can open. Members can open a restricted
     *  story, so its old links keep working. */
    public function test_an_old_link_never_names_a_page_nobody_can_open(): void
    {
        $l = new LegacyRedirects();
        $this->db->query("INSERT INTO legacy_urls (legacy_path, params, target_type, target_id) SELECT '/story/old', '', 'story', id FROM stories WHERE slug = 'the-rabbit-hole'");
        $story = fn(): array => [
            $l->lookup(new Request('GET', '/viewstory.php', ['sid' => '7'], [], []), $this->db),
            $l->lookupPath(new Request('GET', '/story/old', [], [], []), $this->db),
        ];
        $open = '/story/view/the-rabbit-hole';
        foreach (['is_restricted = 1' => $open, 'validated = 0' => null, "validated = 1, deleted_at = '2026-01-01T00:00:00Z'" => null] as $set => $want) {
            $this->db->query("UPDATE stories SET {$set} WHERE slug = 'the-rabbit-hole'");
            $this->assertSame([$want, $want], $story(), $set);
        }
        $author = fn(): ?string => $l->lookup(new Request('GET', '/viewuser.php', ['uid' => '1'], [], []), $this->db);
        $this->assertSame('/user/view/demo-author', $author());
        $this->db->query("UPDATE users SET is_locked = 1 WHERE penname = 'Demo Author'");
        $this->assertNull($author());
    }

    /** Link checkers ask with HEAD, and must hear what a GET hears. */
    public function test_head_gets_the_same_answer_as_get(): void
    {
        $l = new LegacyRedirects();
        $this->assertSame('/story/view/the-rabbit-hole', $l->lookup(new Request('HEAD', '/viewstory.php', ['sid' => '7'], [], []), $this->db));
        $this->db->query("INSERT INTO legacy_urls (legacy_path, params, target_type, target_id) SELECT '/works/7', '', 'story', id FROM stories WHERE slug = 'the-rabbit-hole'");
        $this->assertSame('/story/view/the-rabbit-hole', $l->lookupPath(new Request('HEAD', '/works/7', [], [], []), $this->db));
        $this->assertNull($l->lookupPath(new Request('POST', '/works/7', [], [], []), $this->db));
    }

    /** The two new shapes: browse.php's id=/type=categories category variant
     *  (canonicalized, order-free) and viewpage.php?page={message_name} via
     *  the imported legacy_page_urls table. GET only, scalar params only,
     *  mapped local targets only. */
    public function test_new_shapes_are_mapped_only_for_get_and_known_entities(): void
    {
        $this->db->query("INSERT INTO import_map (legacy_table, legacy_id, new_table, new_id, run_id) VALUES ('fanfiction_categories', '1', 'categories', (SELECT id FROM categories WHERE slug = 'general'), 1)");
        (new LegacyRedirects())->writeForImport($this->db);
        $l = new LegacyRedirects();
        $get = fn (string $path, array $get): \Kip\Http\Request => new \Kip\Http\Request('GET', $path, $get, [], []);
        // the category variant resolves like its catid twin, in either order
        $this->assertSame('/browse/category/general', $l->lookup($get('/browse.php', ['id' => '1', 'type' => 'categories']), $this->db));
        $this->assertSame('/browse/category/general', $l->lookup($get('/browse.php', ['type' => 'categories', 'id' => '1']), $this->db), 'parameter order never matters');
        $this->assertSame('/browse/category/general', $l->lookup($get('/browse.php', ['catid' => '1']), $this->db), 'the catid shape keeps working');
        // negatives: wrong type, unknown id, arrays, junk
        $this->assertNull($l->lookup($get('/browse.php', ['id' => '1', 'type' => 'stories']), $this->db), 'only type=categories maps');
        $this->assertNull($l->lookup($get('/browse.php', ['id' => '999', 'type' => 'categories']), $this->db));
        $this->assertNull($l->lookup($get('/browse.php', ['id' => ['1'], 'type' => 'categories']), $this->db));
        $this->assertNull($l->lookup($get('/browse.php', ['id' => '1', 'type' => ['categories']]), $this->db));
        // the viewpage shape resolves through the imported page mapping only
        // (the seeder already owns the 'about' slug, so the mapping proves the
        // join rather than echoing the name)
        $this->db->query("INSERT INTO pages (slug, title, body) VALUES ('imported-about', 'About', 'Hello.')");
        $this->db->query("INSERT INTO legacy_page_urls (legacy_name, page_slug) VALUES ('about', 'imported-about')");
        $this->assertSame('/page/view/imported-about', $l->lookup($get('/viewpage.php', ['page' => 'about']), $this->db));
        // POST never redirects
        $this->assertNull($l->lookup(new \Kip\Http\Request('POST', '/viewpage.php', ['page' => 'about'], [], []), $this->db), 'only GET consults the map');
        // unknown, deleted, hostile, wrong-shape names all fall through
        $this->assertNull($l->lookup($get('/viewpage.php', ['page' => 'no_such_page']), $this->db));
        $this->db->query("DELETE FROM pages WHERE slug = 'imported-about'");
        $this->assertNull($l->lookup($get('/viewpage.php', ['page' => 'about']), $this->db), 'a deleted page is an honest 404');
        foreach (['About', 'ab', str_repeat('a', 31), 'about;DROP', 'ab-out'] as $bad) {
            $this->assertNull($l->lookup($get('/viewpage.php', ['page' => $bad]), $this->db), "hostile name {$bad} never redirects");
        }
        $this->assertNull($l->lookup($get('/viewpage.php', ['page' => ['about']]), $this->db), 'array params hold no honest match');
    }

    public function test_array_params_miss_quietly_without_php_warnings(): void
    {
        $l = new LegacyRedirects();
        $seen = [];
        set_error_handler(static function (int $no, string $msg) use (&$seen): bool { $seen[] = $msg; return true; });
        try {
            // eFiction's browse.php accepted array catids; the map has nothing
            // for them, so they must fall through to the 404 without warnings
            $this->assertNull($l->lookup(new Request('GET', '/browse.php', ['catid' => ['1', '2']], [], []), $this->db));
            $this->assertNull($l->lookup(new Request('GET', '/viewstory.php', ['sid' => ['7']], [], []), $this->db));
            $this->assertNull($l->lookup(new Request('GET', '/reviews.php', ['item' => ['7'], 'type' => 'ST'], [], []), $this->db));
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $seen, 'no Array-to-string conversion warnings');
    }
}
