<?php // tests/OtwArchiveImportTest.php
namespace App\Tests;

use App\Import\BundleReader;
use App\Import\LegacyRedirects;
use App\Import\OtwArchiveImport;
use App\Repositories\UserRepository;
use App\Tests\Support\OtwSource;
use Kip\App;
use Kip\Database;
use Kip\Http\Request;
use Kip\Testing\TestClient;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\TestCase;

/** Source database -> shipped exporter -> importer -> the pages a reader gets.
 *  The "hand-written bundle" tests feed the importer rows the exporter would
 *  never write, so each privacy rule holds on both sides on its own. */
#[Medium]
final class OtwArchiveImportTest extends TestCase
{
    private string $dir;
    private string $dbPath;
    private Database $db;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/kiption-otwi-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/cache', 0777, true);
        $this->dbPath = $this->dir . '/db.sqlite';
        $this->db = new Database('sqlite:' . $this->dbPath);
        (new \Kip\Migrations\Migrator($this->db, \App\Tests\Support\AppLayout::migrations()))->migrate();
        \App\Seeder::run($this->db);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function config(): array
    {
        return [
            'db' => ['dsn' => 'sqlite:' . $this->dbPath],
            'static_cache' => ['dir' => $this->dir . '/cache', 'enabled' => false],
            'nav_file' => '', 'log_db' => ['dsn' => 'sqlite::memory:'],
            'mail' => ['transport' => 'log', 'log_path' => $this->dir . '/mail.log', 'from' => 'noreply@localhost'],
            'uploads' => ['dir' => $this->dir . '/uploads'],
            'app_dir' => dirname(__DIR__) . '/app', 'views' => dirname(__DIR__) . '/app/views',
            'env' => 'prod', 'site_name' => 'Kiption', 'base_url' => 'https://archive.example',
        ];
    }

    private function import(string $bundle, string $mode = 'commit'): string
    {
        return (new OtwArchiveImport(new Database('sqlite:' . $this->dbPath), new BundleReader($bundle), $mode, $this->config()))->run();
    }

    private function load(OtwSource $src, string $mode = 'commit'): string
    {
        return $this->import($src->export($this->dir . '/out'), $mode);
    }

    /** @param list<array{0: string, 1: array}> $rows */
    private function handBundle(array $rows, array $files = []): string
    {
        $stage = $this->dir . '/hand-' . bin2hex(random_bytes(4));
        mkdir($stage . '/stories', 0777, true);
        file_put_contents($stage . '/manifest.json', json_encode(['source' => 'otwarchive', 'format' => 1, 'counts' => [], 'not_carried' => []]));
        file_put_contents($stage . '/archive.jsonl.gz', gzencode(implode('', array_map(
            static fn(array $r) => json_encode(['_table' => $r[0]] + $r[1]) . "\n", $rows))));
        foreach ($files as $name => $text) {
            @mkdir(dirname("{$stage}/stories/{$name}"), 0777, true);
            file_put_contents("{$stage}/stories/{$name}", $text);
        }
        $tar = new \PharData($stage . '.tar');
        $tar->buildFromDirectory($stage);
        unset($tar);
        file_put_contents($stage . '.tar.gz', gzencode((string) file_get_contents($stage . '.tar')));
        return $stage . '.tar.gz';
    }

    private function client(): TestClient
    {
        return new TestClient(new App($this->config()));
    }

    private function page(string $path, array $query = []): string
    {
        $res = $this->client()->get($path, $query);
        self::assertSame(200, $res->status, $path);
        return $res->body;
    }

    private function row(string $sql, array $args = []): ?array
    {
        return $this->db->one($sql, $args);
    }

    private function n(string $table): int
    {
        return (int) $this->db->one("SELECT COUNT(*) c FROM {$table}")['c'];
    }

    private function story(string $title): array
    {
        $s = $this->row('SELECT * FROM stories WHERE title = ?', [$title]);
        self::assertNotNull($s, "story {$title}");
        return $s;
    }

    private function userId(string $login): int
    {
        return (int) $this->row('SELECT id FROM users WHERE email = ?', ["{$login}@example.test"])['id'];
    }

    private function tag(OtwSource $src, int $work, string $type, string $name, array $row = []): int
    {
        $id = $src->add('tags', $row + ['name' => $name, 'type' => $type]);
        $src->add('taggings', ['tagger_id' => $id, 'taggable_id' => $work]);
        return $id;
    }

    public function testAWorkArrivesWithItsTextPeopleAndTags(): void
    {
        $src = new OtwSource();
        [, $pseud] = $src->user('writer');
        $src->pdo->exec("UPDATE pseuds SET name = 'Quill Pen' WHERE id = {$pseud}");
        [, $second] = $src->user('cowriter');
        $src->add('languages', ['id' => 2, 'short' => 'ptBR']);
        [$work, $chapter] = $src->work('The Long Way', [$pseud, $second],
            ['summary' => '<p>Two &amp; one.</p>', 'notes' => '<p>Before.</p>', 'endnotes' => '<p>After all.</p>', 'language_id' => 2, 'complete' => 0],
            '<p>One <em>two</em> <a href="http://example.org/x">three</a></p>');
        $src->add('chapters', ['work_id' => $work, 'position' => 2, 'title' => 'Second', 'summary' => '<p>Sum.</p>', 'notes' => '<p>Note.</p>', 'endnotes' => '<p>End.</p>', 'content' => "Line one.\n\nLine two."]);
        $this->tag($src, $work, 'Rating', 'Teen And Up Audiences');
        $this->tag($src, $work, 'ArchiveWarning', 'Choose Not To Use Archive Warnings');
        $this->tag($src, $work, 'Category', 'Gen');
        $this->tag($src, $work, 'Relationship', 'A/B');
        $canonical = $src->add('tags', ['name' => 'Slow Burn', 'type' => 'Freeform']);
        $this->tag($src, $work, 'Freeform', 'slowburn!!', ['merger_id' => $canonical]);
        $fandom = $this->tag($src, $work, 'Fandom', 'Sea Stories');
        $hero = $this->tag($src, $work, 'Character', 'Captain Vane');
        $src->add('common_taggings', ['common_tag_id' => $hero, 'filterable_id' => $fandom, 'filterable_type' => 'Tag']);

        $out = $this->load($src);

        $s = $this->story('The Long Way');
        self::assertSame(['1', '0', 'pt-BR', '0'], array_map('strval', [$s['validated'], $s['completed'], $s['language'], $s['is_restricted']]));
        self::assertSame('Two & one.', $s['summary']);
        self::assertSame('Before.', trim($s['notes']));
        self::assertSame($this->userId('writer'), (int) $s['author_id']);
        self::assertSame($this->userId('cowriter'), (int) $this->row('SELECT user_id FROM coauthors WHERE story_id = ?', [$s['id']])['user_id']);
        self::assertSame('Quill Pen', $this->row('SELECT penname FROM users WHERE id = ?', [$s['author_id']])['penname']);
        self::assertSame('Teen', $this->row('SELECT label FROM ratings WHERE id = ?', [$s['rating_id']])['label']);
        [$one, $two] = $this->db->all('SELECT * FROM chapters WHERE story_id = ? ORDER BY position', [$s['id']]);
        self::assertSame('One *two* [three](https://example.org/x)', trim($one['content']));
        self::assertSame("Line one.\n\nLine two.", trim($two['content']));
        self::assertSame("Sum.\n\nNote.", trim($two['notes_before']));
        self::assertStringContainsString('End.', $two['notes_after']);
        self::assertStringContainsString('After all.', $two['notes_after']);
        self::assertNull($one['publish_at']);
        self::assertSame((int) $one['word_count'] + (int) $two['word_count'], (int) $s['word_count']);
        self::assertGreaterThan(0, (int) $s['word_count']);
        $tags = array_column($this->db->all('SELECT tt.name || \':\' || t.name x FROM story_tags st JOIN tags t ON t.id = st.tag_id
            JOIN tag_types tt ON tt.id = t.tag_type_id WHERE st.story_id = ? ORDER BY 1', [$s['id']]), 'x');
        self::assertSame(['category:Gen', 'freeform:Slow Burn', 'relationship:A/B', 'warning:Choose Not To Use Archive Warnings'], $tags);
        $char = $this->row('SELECT c.name, k.name AS fandom FROM story_characters sc JOIN characters c ON c.id = sc.character_id JOIN categories k ON k.id = c.category_id WHERE sc.story_id = ?', [$s['id']]);
        self::assertSame(['Captain Vane', 'Sea Stories'], [$char['name'], $char['fandom']]);
        self::assertSame(1, (int) $this->row('SELECT COUNT(*) c FROM story_categories WHERE story_id = ?', [$s['id']])['c']);
        self::assertStringContainsString('The Long Way', $this->page('/story/view/' . $s['slug']));
        self::assertStringNotContainsString('writer@example.test', $out);
    }

    public function testPseudsArriveAndEachWorkKeepsItsName(): void
    {
        $src = new OtwSource();
        [$uid, $main] = $src->user('writer');
        $alt = $src->add('pseuds', ['user_id' => $uid, 'name' => 'Night Owl', 'is_default' => 0, 'description' => '<p>Late things.</p>']);
        [$helper, ] = $src->user('helper');
        $mask = $src->add('pseuds', ['user_id' => $helper, 'name' => 'Masked Moth', 'is_default' => 0]);
        $src->work('Signed Main', [$main]);
        $src->work('Signed Alt', [$alt, $mask]);
        $src->work('Signed Anon', [$alt], ['in_anon_collection' => 1]);
        $series = $src->add('series', ['title' => 'Owl Set']);
        $src->add('creatorships', ['creation_id' => $series, 'creation_type' => 'Series', 'pseud_id' => $alt]);
        [$work] = $src->work('In The Set', [$alt]);
        $src->add('serial_works', ['series_id' => $series, 'work_id' => $work, 'position' => 1]);

        // One export, imported twice: a second export is a different file, which is refused.
        $bundle = $src->export($this->dir . '/out');
        $this->import($bundle);

        $names = fn(string $title): ?string => $this->row('SELECT p.name FROM stories s JOIN pseuds p ON p.id = s.pseud_id WHERE s.title = ?', [$title])['name'] ?? null;
        self::assertNull($names('Signed Main'));
        self::assertSame('Night Owl', $names('Signed Alt'));
        self::assertNull($names('Signed Anon'));
        self::assertSame('Masked Moth', $this->row('SELECT p.name FROM coauthors c JOIN pseuds p ON p.id = c.pseud_id')['name']);
        self::assertSame('Night Owl', $this->row("SELECT p.name FROM series s JOIN pseuds p ON p.id = s.pseud_id WHERE s.title = 'Owl Set'")['name']);
        self::assertSame('Late things.', $this->row("SELECT description FROM pseuds WHERE name = 'Night Owl'")['description']);
        self::assertSame(0, (int) $this->row("SELECT COUNT(*) c FROM pseuds WHERE name IN ('writer', 'helper')")['c']);
        self::assertStringContainsString('Night Owl (writer)', $this->page('/story/view/' . $this->story('Signed Alt')['slug']));
        $before = $this->n('pseuds');
        $this->import($bundle);
        self::assertSame($before, $this->n('pseuds'));
    }

    public function testNotRatedLandsAsUnratedAndAdult(): void
    {
        $src = new OtwSource();
        [, $pseud] = $src->user('writer');
        [$work] = $src->work('Who Knows', [$pseud]);
        $this->tag($src, $work, 'Rating', 'Not Rated');

        $this->load($src);

        $r = $this->row('SELECT label, is_adult FROM ratings WHERE id = ?', [$this->story('Who Knows')['rating_id']]);
        self::assertSame(['Unrated', 1], [$r['label'], (int) $r['is_adult']]);
    }

    public function testCommentsKudosBookmarksSeriesAndNewsArrive(): void
    {
        $src = new OtwSource();
        [, $pseud] = $src->user('writer');
        [, $reader] = $src->user('reader');
        [$work, $chapter] = $src->work('A Work', [$pseud]);
        [$later] = $src->work('Sequel', [$pseud]);
        $base = ['parent_id' => $chapter, 'commentable_id' => $chapter];
        $root = $src->add('comments', $base + ['name' => 'Passer By', 'comment_content' => '<p>Root.</p>']);
        $reply = $src->add('comments', ['parent_id' => $chapter, 'commentable_id' => $root, 'commentable_type' => 'Comment', 'thread' => $root, 'pseud_id' => $pseud, 'comment_content' => 'Reply.']);
        $src->add('comments', ['parent_id' => $chapter, 'commentable_id' => $reply, 'commentable_type' => 'Comment', 'thread' => $root, 'pseud_id' => $reader, 'comment_content' => 'Deep.']);
        $uid = (int) $src->pdo->query("SELECT user_id FROM pseuds WHERE id = {$reader}")->fetchColumn();
        $src->add('kudos', ['commentable_id' => $work, 'user_id' => $uid]);
        $src->add('kudos', ['commentable_id' => $work, 'ip_address' => '198.51.100.1']);
        $src->add('kudos', ['commentable_id' => $work, 'ip_address' => '198.51.100.2']);
        $src->add('bookmarks', ['bookmarkable_id' => $work, 'pseud_id' => $reader]);
        $series = $src->add('series', ['title' => 'The Cycle', 'summary' => 'All of it.']);
        $src->add('creatorships', ['creation_id' => $series, 'creation_type' => 'Series', 'pseud_id' => $pseud]);
        $src->add('serial_works', ['series_id' => $series, 'work_id' => $later, 'position' => 2]);
        $src->add('serial_works', ['series_id' => $series, 'work_id' => $work, 'position' => 1]);
        $src->add('bookmarks', ['bookmarkable_type' => 'Series', 'bookmarkable_id' => $series, 'pseud_id' => $reader]);
        $src->add('admin_posts', ['title' => 'Imported Welcome', 'content' => '<p>Hello <b>all</b>.</p>', 'created_at' => '2022-05-05 05:05:05']);

        $this->load($src);

        $s = $this->story('A Work');
        $rows = $this->db->all('SELECT * FROM reviews WHERE story_id = ? ORDER BY id', [$s['id']]);
        self::assertCount(3, $rows);
        [$a, $b, $c] = $rows;
        self::assertSame(['Passer By', null, null], [$a['guest_name'], $a['rating'], $a['parent_id']]);
        self::assertSame((int) $a['id'], (int) $b['parent_id']);
        self::assertSame((int) $a['id'], (int) $c['parent_id']);
        self::assertSame($this->userId('writer'), (int) $b['user_id']);
        self::assertNotNull($a['chapter_id']);
        self::assertSame(3, $this->n('story_kudos'));
        self::assertSame(2, $this->n('favorites'));
        $se = $this->row('SELECT * FROM series WHERE title = ?', ['The Cycle']);
        self::assertSame([$this->userId('writer'), 'closed'], [(int) $se['owner_id'], $se['membership']]);
        self::assertSame(['A Work', 'Sequel'], array_column($this->db->all('SELECT s.title FROM series_items i JOIN stories s ON s.id = i.story_id WHERE i.series_id = ? ORDER BY i.position', [$se['id']]), 'title'));
        self::assertStringContainsString('The Cycle', $this->page('/series/view/' . $se['slug']));
        $news = $this->row('SELECT * FROM news WHERE title = ?', ['Imported Welcome']);
        self::assertSame('Hello **all**.', trim($news['body']));
    }

    public function testAnOldPasswordSignsInAndABannedOneNeverDoes(): void
    {
        $src = new OtwSource();
        $src->user('returning');
        $src->user('banned', ['banned' => 1]);
        $src->user('suspended', ['suspended' => 1]);
        $src->user('unconfirmed', ['confirmed_at' => null]);

        $out = $this->load($src);

        $ok = $this->client()->post('/auth/attempt', ['email' => 'returning@example.test', 'password' => 'secret-returning']);
        self::assertSame(302, $ok->status, $ok->body);
        foreach (['banned', 'suspended', 'unconfirmed'] as $who) {
            $res = $this->client()->post('/auth/attempt', ['email' => "{$who}@example.test", 'password' => "secret-{$who}"]);
            self::assertNotSame(302, $res->status, $who);
        }
        self::assertSame(1, (int) $this->row('SELECT is_locked FROM users WHERE email = ?', ['banned@example.test'])['is_locked']);
        self::assertStringContainsString('passwords carried over: 2', $out);
        self::assertStringContainsString('passwords needing a reset: 2', $out);
    }

    public function testBannedAccountsStayLockedWhateverTheBundleCarries(): void
    {
        $hash = password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]);
        $this->import($this->handBundle([['user', ['id' => 1, 'login' => 'bad', 'email' => 'bad@example.test', 'penname' => 'bad', 'pseuds' => [],
            'about' => '', 'created_at' => '2020-01-01 00:00:00', 'confirmed_at' => '2020-01-01 00:00:00', 'banned' => true, 'bcrypt' => $hash, 'password_state' => 'carried']]]));

        $u = $this->row('SELECT is_locked, legacy_bcrypt FROM users WHERE email = ?', ['bad@example.test']);
        self::assertSame([1, null], [(int) $u['is_locked'], $u['legacy_bcrypt']]);
    }

    public function testAnAnonymousWorkShowsNoCreatorAnywhere(): void // P1
    {
        $src = new OtwSource();
        [$creator, $pseud] = $src->user('secretwriter');
        [, $friend] = $src->user('secretfriend');
        [, $reader] = $src->user('reader');
        $src->work('Signed Work', [$pseud]);
        [$work, $chapter] = $src->work('Masked', [$pseud, $friend], ['in_anon_collection' => 1]);
        $this->tag($src, $work, 'Rating', 'General Audiences');
        $series = $src->add('series', ['title' => 'Half Masked']);
        $src->add('creatorships', ['creation_id' => $series, 'creation_type' => 'Series', 'pseud_id' => $pseud]);
        [$open] = $src->work('Other Open', [$reader]);
        $src->add('serial_works', ['series_id' => $series, 'work_id' => $open, 'position' => 1]);
        $src->add('serial_works', ['series_id' => $series, 'work_id' => $work, 'position' => 2]);
        $src->add('comments', ['parent_id' => $chapter, 'commentable_id' => $chapter, 'pseud_id' => $pseud, 'comment_content' => 'thanks all']);
        $src->add('kudos', ['commentable_id' => $work, 'user_id' => $creator]);
        $src->add('bookmarks', ['bookmarkable_id' => $work, 'pseud_id' => $pseud]);

        $out = $this->load($src);

        $s = $this->story('Masked');
        $uid = $this->userId('secretwriter');
        self::assertSame('Anonymous', $this->row('SELECT penname FROM users WHERE id = ?', [$s['author_id']])['penname']);
        foreach (['coauthors', 'reviews', 'story_kudos', 'favorites'] as $t) {
            self::assertNull($this->row("SELECT 1 x FROM {$t} WHERE story_id = ? AND user_id IN (?, ?)", [$s['id'], $uid, $this->userId('secretfriend')]), $t);
        }
        self::assertNull($this->row('SELECT 1 x FROM series_items WHERE story_id = ?', [$s['id']]));
        $se = $this->row('SELECT s.*, u.penname FROM series s JOIN users u ON u.id = s.owner_id WHERE s.title = ?', ['Half Masked']);
        self::assertSame('Anonymous', $se['penname']);
        self::assertSame('Anonymous Creator', $this->row('SELECT guest_name FROM reviews WHERE story_id = ?', [$s['id']])['guest_name']);
        $pages = $this->page('/story/view/' . $s['slug']) . $this->page('/story/read/' . $s['slug'] . '/1')
            . $this->page('/review/chapter/' . $s['slug'] . '/1')
            . $this->page('/series/view/' . $se['slug']) . $this->page('/browse') . $this->page('/feed');
        self::assertStringContainsString('Masked', $pages);
        self::assertStringContainsString('Anonymous Creator', $pages);
        self::assertStringNotContainsStringIgnoringCase('secretfriend', $pages);
        $story = $this->page('/story/view/' . $s['slug']);
        self::assertStringNotContainsStringIgnoringCase('secretwriter', $story);
        $profile = $this->page('/user/view/secretwriter');
        self::assertStringContainsString('Signed Work', $profile);
        self::assertStringNotContainsString('Masked', $profile);
        self::assertStringNotContainsStringIgnoringCase('secretwriter', $out);
        self::assertStringNotContainsStringIgnoringCase('secretfriend', $out);
    }

    public function testTheImporterDropsAnonymousLinksOnItsOwn(): void // P1
    {
        $user = ['login' => 'secretwriter', 'email' => 'secretwriter@example.test', 'penname' => 'secretwriter', 'pseuds' => [], 'about' => '',
            'created_at' => '2020-01-01 00:00:00', 'confirmed_at' => '2020-01-01 00:00:00', 'banned' => false, 'bcrypt' => null, 'password_state' => 'reset'];
        $work = ['summary' => '', 'notes' => '', 'endnotes' => '', 'language' => 'en', 'created_at' => '2021-01-01 00:00:00', 'revised_at' => null,
            'posted' => 1, 'hidden_by_admin' => 0, 'restricted' => 0, 'complete' => 1, 'unrevealed' => 0];
        $chapter = ['position' => 1, 'title' => null, 'summary' => null, 'notes' => null, 'endnotes' => null, 'posted' => 1, 'hidden_by_admin' => 0, 'created_at' => '2021-01-01 00:00:00'];
        $this->import($this->handBundle([
            ['user', ['id' => 1] + $user],
            ['work', ['id' => 10, 'title' => 'Masked', 'anon' => 1] + $work],
            ['work', ['id' => 11, 'title' => 'Open', 'anon' => 0] + $work],
            ['chapter', ['id' => 100, 'work_id' => 10] + $chapter],
            ['chapter', ['id' => 110, 'work_id' => 11] + $chapter],
            ['creator', ['creation_type' => 'Work', 'creation_id' => 10, 'user_id' => 1]],
            ['creator', ['creation_type' => 'Series', 'creation_id' => 5, 'user_id' => 1]],
            ['series', ['id' => 5, 'title' => 'Set', 'summary' => '', 'notes' => '', 'hidden_by_admin' => 0, 'created_at' => '2021-01-01 00:00:00', 'has_anon' => 0]],
            ['serial_work', ['series_id' => 5, 'work_id' => 10, 'position' => 1]],
            ['serial_work', ['series_id' => 5, 'work_id' => 11, 'position' => 2]],
            ['comment', ['id' => 7, 'reply_to' => null, 'thread' => 7, 'work_id' => 10, 'chapter_id' => 100, 'user_id' => 1, 'name' => null, 'anon_creator' => false, 'content' => 'hi', 'created_at' => '2021-02-01 00:00:00']],
            ['kudo', ['id' => 1, 'work_id' => 10, 'user_id' => 1, 'created_at' => '2021-02-01 00:00:00']],
            ['favorite', ['user_id' => 1, 'type' => 'Work', 'target_id' => 10, 'created_at' => '2021-02-01 00:00:00']],
        ], ['10/100.txt' => 'text', '11/110.txt' => 'text']));

        $uid = $this->userId('secretwriter');
        $s = $this->story('Masked');
        self::assertNotSame($uid, (int) $s['author_id']);
        self::assertSame(0, $this->n('coauthors'));
        self::assertNull($this->row('SELECT user_id FROM reviews')['user_id']);
        self::assertSame(0, $this->n('story_kudos'));
        self::assertSame(0, $this->n('favorites'));
        self::assertNull($this->row('SELECT 1 x FROM series_items WHERE story_id = ?', [$s['id']]));
        self::assertNull($this->row('SELECT 1 x FROM series WHERE owner_id = ?', [$uid]));
    }

    public function testUnrevealedUnpostedAndHiddenWorksAreNotPublic(): void // P2, P3
    {
        $src = new OtwSource();
        [, $pseud] = $src->user('writer');
        $src->work('Unrevealed One', [$pseud], ['in_unrevealed_collection' => 1]);
        $src->work('Unposted One', [$pseud], ['posted' => 0]);
        $src->work('Hidden One', [$pseud], ['hidden_by_admin' => 1]);
        [$open] = $src->work('Open One', [$pseud]);
        $src->add('chapters', ['work_id' => $open, 'position' => 2, 'title' => 'Draft Chapter', 'posted' => 0, 'content' => 'SENTINELDRAFT']);
        $src->add('chapters', ['work_id' => $open, 'position' => 3, 'title' => 'Pulled Chapter', 'hidden_by_admin' => 1, 'content' => 'SENTINELPULLED']);

        $this->load($src);

        foreach (['Unrevealed One', 'Unposted One', 'Hidden One'] as $title) {
            $s = $this->story($title);
            self::assertSame(0, (int) $s['validated'], $title);
            self::assertSame(404, $this->client()->get('/story/view/' . $s['slug'])->status, $title);
            self::assertNull($this->row('SELECT 1 x FROM chapters WHERE story_id = ? AND validated = 1', [$s['id']]), $title);
        }
        self::assertSame(['1', '1', '0'], array_map(static fn($t) => (string) $t, [
            $this->story('Unrevealed One')['is_draft'], $this->story('Unposted One')['is_draft'], $this->story('Hidden One')['is_draft']]));
        $open = $this->story('Open One');
        $pages = $this->page('/story/view/' . $open['slug']) . $this->client()->get('/story/read/' . $open['slug'] . '/2')->body
            . $this->client()->get('/story/read/' . $open['slug'] . '/3')->body . $this->page('/browse') . $this->page('/feed');
        self::assertStringNotContainsString('SENTINEL', $pages);
        self::assertStringNotContainsString('Unrevealed One', $pages);
        self::assertStringNotContainsString('Unposted One', $pages);
        self::assertStringNotContainsString('Hidden One', $pages);
        self::assertSame(1, (int) $this->row('SELECT COUNT(*) c FROM chapters WHERE story_id = ? AND validated = 1', [$open['id']])['c']);
    }

    public function testAMembersOnlyWorkIsNotShownToGuests(): void // P4
    {
        $src = new OtwSource();
        [, $pseud] = $src->user('writer');
        $src->work('Members Only', [$pseud], ['restricted' => 1], '<p>SENTINELLOCKED</p>');

        $this->load($src);

        $s = $this->story('Members Only');
        self::assertSame(1, (int) $s['is_restricted']);
        $res = $this->client()->get('/story/view/' . $s['slug']);
        self::assertStringNotContainsString('SENTINELLOCKED', $res->body);
        self::assertStringNotContainsString('Members Only', $this->page('/feed'));
    }

    public function testWithheldCommentsAndPrivateBookmarksAreRefused(): void // P6, P7
    {
        $work = ['id' => 10, 'title' => 'W', 'summary' => '', 'notes' => '', 'endnotes' => '', 'language' => 'en', 'created_at' => '2021-01-01 00:00:00',
            'revised_at' => null, 'posted' => 1, 'hidden_by_admin' => 0, 'restricted' => 0, 'complete' => 1, 'anon' => 0, 'unrevealed' => 0];
        $comment = ['reply_to' => null, 'thread' => null, 'work_id' => 10, 'chapter_id' => 100, 'user_id' => null, 'name' => 'g', 'anon_creator' => false, 'content' => 'x', 'created_at' => '2021-02-01 00:00:00'];
        $rows = [['work', $work], ['chapter', ['id' => 100, 'work_id' => 10, 'position' => 1, 'title' => null, 'summary' => null, 'notes' => null, 'endnotes' => null, 'posted' => 1, 'hidden_by_admin' => 0, 'created_at' => '2021-01-01 00:00:00']]];
        $id = 1;
        foreach (['is_deleted' => 1, 'unreviewed' => 1, 'spam' => 1, 'approved' => 0, 'hidden_by_admin' => 1] as $flag => $v) {
            $rows[] = ['comment', ['id' => $id++, $flag => $v] + $comment];
        }
        $rows[] = ['favorite', ['user_id' => 1, 'type' => 'Work', 'target_id' => 10, 'private' => 1, 'created_at' => '2021-02-01 00:00:00']];
        array_unshift($rows, ['user', ['id' => 1, 'login' => 'u', 'email' => 'u@example.test', 'penname' => 'u', 'pseuds' => [], 'about' => '',
            'created_at' => '2020-01-01 00:00:00', 'confirmed_at' => '2020-01-01 00:00:00', 'banned' => false, 'bcrypt' => null, 'password_state' => 'reset']]);

        $this->import($this->handBundle($rows, ['10/100.txt' => 'text']));

        self::assertSame(0, $this->n('reviews'));
        self::assertSame(0, $this->n('favorites'));
    }

    public function testOldAddressesRedirectOnlyToPublicThings(): void
    {
        $src = new OtwSource();
        [, $pseud] = $src->user('writer');
        $src->add('pseuds', ['user_id' => (int) $src->pdo->query("SELECT user_id FROM pseuds WHERE id = {$pseud}")->fetchColumn(), 'name' => 'Other Name', 'is_default' => 0]);
        $src->user('banned', ['banned' => 1]);
        [$open, $openChapter] = $src->work('Open One', [$pseud]);
        [$locked] = $src->work('Locked One', [$pseud], ['restricted' => 1]);
        [$draft] = $src->work('Draft One', [$pseud], ['posted' => 0]);
        $series = $src->add('series', ['title' => 'Set']);
        $src->add('serial_works', ['series_id' => $series, 'work_id' => $open, 'position' => 1]);

        $this->load($src);

        $to = function (string $path, array $query = []): ?string {
            return (new LegacyRedirects())->lookupPath(new Request('GET', $path, $query, [], []), $this->db);
        };
        $slug = $this->story('Open One')['slug'];
        self::assertSame("/story/view/{$slug}", $to("/works/{$open}"));
        self::assertSame("/story/view/{$slug}", $to("/works/{$open}", ['view_adult' => 'true', 'view_full_work' => 'true']));
        self::assertSame("/story/view/{$slug}", $to("/works/{$open}/chapters/{$openChapter}"));
        self::assertNull($to("/works/{$locked}"));
        self::assertNull($to("/works/{$draft}"));
        self::assertSame('/user/view/writer', $to('/users/writer'));
        self::assertSame('/user/view/writer', $to('/users/writer/pseuds/Other%20Name'));
        self::assertNull($to('/users/banned'));
        self::assertSame('/series/view/set', $to("/series/{$series}"));
        foreach (["/works/{$open}", "/works/{$open}/chapters/{$openChapter}", '/users/writer', '/users/writer/pseuds/Other%20Name', "/series/{$series}"] as $path) {
            self::assertSame(404, $this->client()->get($path)->status, "{$path} must not shadow a route");
        }
        $this->db->query('UPDATE chapters SET validated = 0 WHERE story_id = ?', [$this->story('Open One')['id']]);
        self::assertNull($to("/works/{$open}/chapters/{$openChapter}"));
        // hidden after the import: the old address stops answering
        $this->db->query('UPDATE stories SET validated = 0 WHERE slug = ?', [$slug]);
        self::assertNull($to("/works/{$open}"));
        self::assertNull($to("/series/{$series}"));
    }

    public function testAnAccountWhoseEmailIsAlreadyHereJoinsTheExistingOneUnchanged(): void
    {
        $this->db->query("INSERT INTO users (email, password_hash, penname, role, created_at) VALUES ('Writer@Example.test', 'kept-hash', 'Already Here', 'member', '2020-01-01')");
        $here = (int) $this->db->lastInsertId();
        $src = new OtwSource();
        [, $pseud] = $src->user('writer');
        $src->work('Carried Over', [$pseud]);

        $report = $this->load($src);

        self::assertSame(1, (int) $this->row("SELECT COUNT(*) c FROM users WHERE email = 'writer@example.test' COLLATE NOCASE")['c']);
        self::assertNull($this->row("SELECT 1 x FROM users WHERE penname = 'writer'"));
        self::assertSame($here, (int) $this->story('Carried Over')['author_id']);
        self::assertSame(['kept-hash', 'Already Here', null], array_values($this->row('SELECT password_hash, penname, legacy_bcrypt FROM users WHERE id = ?', [$here])));
        self::assertStringContainsString('duplicate email', $report);
    }

    public function testTakenPennamesAndTitlesGetTheirOwnNameAndAddress(): void
    {
        $this->db->query("INSERT INTO users (email, password_hash, penname, role, created_at) VALUES ('other@example.test', 'x', 'Writer', 'member', '2020-01-01')");
        $src = new OtwSource();
        [, $pseud] = $src->user('writer');
        $src->work('Same Title', [$pseud], ['id' => 501]);
        $src->work('Same Title', [$pseud], ['id' => 502]);

        $this->load($src);

        self::assertSame('writer (2)', $this->row('SELECT penname FROM users WHERE id = ?', [$this->userId('writer')])['penname']);
        foreach (['same-title', 'same-title-502'] as $slug) {
            self::assertSame(200, $this->client()->get('/story/view/' . $slug)->status, $slug);
        }
    }

    public function testAPublicWorkWithNoVisibleChapterArrivesAsADraft(): void
    {
        $src = new OtwSource();
        [, $pseud] = $src->user('writer');
        $work = $src->add('works', ['title' => 'Emptied One']);
        $src->add('creatorships', ['creation_id' => $work, 'pseud_id' => $pseud]);
        $src->add('chapters', ['work_id' => $work, 'hidden_by_admin' => 1, 'content' => 'SENTINELPULLED']);

        $report = $this->load($src);

        $s = $this->story('Emptied One');
        self::assertSame([0, 1], [(int) $s['validated'], (int) $s['is_draft']]);
        self::assertSame(404, $this->client()->get('/story/view/' . $s['slug'])->status);
        self::assertStringNotContainsString('Emptied One', $this->page('/browse'));
        self::assertStringContainsString('no visible chapter', $report);
    }

    public function testABundleFromOtherSoftwareIsRefused(): void
    {
        $dir = $this->dir . '/foreign';
        mkdir($dir . '/stories', 0777, true);
        file_put_contents($dir . '/manifest.json', json_encode(['source' => 'efiction', 'format' => 1, 'counts' => [], 'not_carried' => []]));
        file_put_contents($dir . '/archive.jsonl.gz', gzencode(''));
        (new \PharData($dir . '.tar'))->buildFromDirectory($dir);
        file_put_contents($dir . '.tar.gz', gzencode((string) file_get_contents($dir . '.tar')));

        $this->expectExceptionMessage('not an otwarchive export');
        $this->import($dir . '.tar.gz');
    }

    public function testDryRunWritesNothingAndASecondRunAddsNothing(): void
    {
        $src = new OtwSource();
        [, $pseud] = $src->user('writer');
        [$work, $chapter] = $src->work('A Work', [$pseud]);
        $src->add('comments', ['parent_id' => $chapter, 'commentable_id' => $chapter, 'name' => 'g', 'comment_content' => 'x']);
        $src->add('kudos', ['commentable_id' => $work, 'ip_address' => '198.51.100.1']);
        $src->add('admin_posts', ['title' => 'News', 'content' => 'x']);
        $series = $src->add('series', ['title' => 'Set']);
        $src->add('serial_works', ['series_id' => $series, 'work_id' => $work, 'position' => 1]);
        $bundle = $src->export($this->dir . '/out');
        $tables = ['users', 'stories', 'chapters', 'reviews', 'story_kudos', 'news', 'series', 'series_items', 'legacy_urls', 'import_map', 'ratings', 'tag_types'];
        $count = fn() => array_combine($tables, array_map(fn($t) => $this->n($t), $tables));
        $before = $count();

        $dry = $this->import($bundle, 'dry-run');
        self::assertSame($before, $count());
        self::assertStringContainsString('dry-run: nothing written', $dry);

        $first = $this->import($bundle);
        $after = $count();
        $second = $this->import($bundle);
        self::assertSame($after, $count());
        self::assertStringNotContainsString('MISMATCH', $first . $second);
        self::assertMatchesRegularExpression('/works\s+source 1, exported 1, imported 1/', $first);
        self::assertMatchesRegularExpression('/works\s+source 1, exported 1, imported 1/', $second);
    }

    /** The source software stores titles as HTML text. */
    public function testTitlesArriveAsPlainText(): void
    {
        $src = new OtwSource();
        [, $pseud] = $src->user('writer');
        [$work, $chapter] = $src->work('Salt &amp; Smoke', [$pseud]);
        $src->pdo->exec("UPDATE chapters SET title = 'The &lt;First&gt; Tide' WHERE id = {$chapter}");
        $series = $src->add('series', ['title' => 'Bread &amp; Water']);
        $src->add('creatorships', ['creation_id' => $series, 'creation_type' => 'Series', 'pseud_id' => $pseud]);
        $src->add('serial_works', ['series_id' => $series, 'work_id' => $work, 'position' => 1]);
        $src->add('admin_posts', ['title' => 'Welcome &amp; Hello', 'content' => '<p>Hi.</p>']);

        $this->load($src);

        $s = $this->story('Salt & Smoke');
        self::assertSame('salt-smoke', $s['slug']);
        self::assertSame('The <First> Tide', $this->row('SELECT title FROM chapters WHERE story_id = ?', [$s['id']])['title']);
        self::assertSame('bread-water', $this->row('SELECT slug FROM series WHERE title = ?', ['Bread & Water'])['slug'] ?? null);
        self::assertNotNull($this->row('SELECT 1 x FROM news WHERE title = ?', ['Welcome & Hello']));
        self::assertStringContainsString('Salt &amp; Smoke', $this->page('/story/view/' . $s['slug']));
        self::assertStringNotContainsString('&amp;amp;', $this->page('/story/view/' . $s['slug']));
    }

    public function testATitleOfZeroIsKeptAndABlankOneGetsAName(): void
    {
        $src = new OtwSource();
        [, $pseud] = $src->user('writer');
        [, $zero] = $src->work('0', [$pseud]);
        $src->pdo->exec("UPDATE chapters SET title = '0' WHERE id = {$zero}");
        [, $blank] = $src->work('<b> </b>', [$pseud]);
        $src->pdo->exec("UPDATE chapters SET title = ' ' WHERE id = {$blank}");

        $this->load($src);

        self::assertSame('0', $this->row('SELECT title FROM chapters WHERE story_id = ?', [$this->story('0')['id']])['title']);
        self::assertSame('Chapter 1', $this->row('SELECT title FROM chapters WHERE story_id = ?', [$this->story('Untitled')['id']])['title']);
    }

    public function testASecondBookmarkOfOneThingIsReportedOnceAndNotOnARerun(): void
    {
        $src = new OtwSource();
        [, $pseud] = $src->user('writer');
        [$reader, $first] = $src->user('reader');
        $second = $src->add('pseuds', ['user_id' => $reader, 'name' => 'other name']);
        [$work] = $src->work('Loved Twice', [$pseud]);
        foreach ([$first, $second] as $p) $src->add('bookmarks', ['bookmarkable_id' => $work, 'pseud_id' => $p]);
        $bundle = $src->export($this->dir . '/out');

        $out = $this->import($bundle);
        self::assertSame(1, $this->n('favorites'));
        self::assertMatchesRegularExpression('/second bookmark of one thing by one member\D+1\b/', $out);
        self::assertStringNotContainsString('second bookmark', $this->import($bundle));
        self::assertSame(1, $this->n('favorites'));
    }

    public function testAnAnonymousWorkDoesNotLinkToAProfileNobodyCanOpen(): void
    {
        $src = new OtwSource();
        [, $pseud] = $src->user('secretwriter');
        [$work] = $src->work('Masked', [$pseud], ['in_anon_collection' => 1]);
        $src->add('kudos', ['commentable_id' => $work, 'ip_address' => '198.51.100.1']);
        $this->load($src);
        foreach (['/story/view/' . $this->story('Masked')['slug'], '/top'] as $path) {
            $page = $this->page($path);
            self::assertStringContainsString('Anonymous', $page, $path);
            self::assertStringNotContainsString('href="/user/view/', $page, $path);
        }
    }

    public function testANewerExportSaysWhatToDo(): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('America/New_York'); // copies are named in local time, runs are stored in UTC
        try {
            $src = new OtwSource();
            [, $pseud] = $src->user('writer');
            $src->work('First', [$pseud]);
            $before = date('Ymd-His');
            $this->load($src);
            $after = date('Ymd-His');
            // a later run of the same file; its copy already holds the import
            $this->db->query("INSERT INTO import_runs (options_hash, importer, status, started_at) SELECT options_hash, importer, 'committed', '2099-01-01T00:00:00.000Z' FROM import_runs WHERE importer = 'otwarchive'");
            // a failed attempt long before, and another importer's run: neither is the copy to use
            $this->db->query("INSERT INTO import_runs (options_hash, importer, status, started_at) VALUES ('x', 'otwarchive', 'running', '2020-01-01T00:00:00.000Z'), ('x', 'fictioneer', 'committed', '2020-01-01T00:00:00.000Z')");
            $src->work('Second', [$pseud]);
            $newer = $src->export($this->dir . '/newer');
            foreach (['dry-run', 'commit'] as $mode) {
                try {
                    $this->import($newer, $mode);
                    self::fail("{$mode} accepted a newer export");
                } catch (\RuntimeException $e) {
                    self::assertStringContainsString('a different export file', $e->getMessage());
                    self::assertSame(1, preg_match('/dated (\d{8}-\d{6}) or just before/', $e->getMessage(), $m), $e->getMessage());
                    self::assertGreaterThanOrEqual($before, $m[1]);
                    self::assertLessThanOrEqual($after, $m[1]);
                }
            }
            self::assertNull($this->row('SELECT 1 x FROM stories WHERE title = ?', ['Second']), 'nothing from the refused file');
        } finally {
            date_default_timezone_set($zone);
        }
    }

    public function testDifferentArchivesCannotShareSourceIds(): void
    {
        $src = new OtwSource();
        $src->user('writer');
        $this->load($src);
        $other = new OtwSource();
        $other->user('different');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('refusing to mix');
        $this->import($other->export($this->dir . '/other'));
    }

    public function testCliRequiresOneModeAndImportsTheBundle(): void
    {
        $src = new OtwSource();
        [, $pseud] = $src->user('writer');
        $src->work('Via CLI', [$pseud]);
        $bundle = $src->export($this->dir . '/out');
        $run = function (string $args) use ($bundle): array {
            $command = 'KIP_DB_DSN=' . escapeshellarg('sqlite:' . $this->dbPath)
                . ' KIP_CACHE_DB_DSN=' . escapeshellarg('sqlite:' . $this->dir . '/cache.sqlite')
                . ' KIP_STATIC_CACHE_DIR=' . escapeshellarg($this->dir . '/cache')
                . ' KIP_NAV_FILE=' . escapeshellarg($this->dir . '/nav.json')
                . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/kip')
                . ' import:otwarchive ' . escapeshellarg($bundle) . ' ' . $args;
            exec($command . ' 2>&1', $lines, $code);
            return [$code, implode("\n", $lines)];
        };
        foreach (['', '--commit --dry-run', '--unknown'] as $args) {
            [$code, $message] = $run($args);
            self::assertSame(1, $code);
            self::assertStringContainsString('Usage: kip import:otwarchive', $message);
        }
        [$code, $message] = $run('--dry-run');
        self::assertSame(0, $code, $message);
        self::assertNull($this->row("SELECT id FROM stories WHERE title = 'Via CLI'"));
        [$code, $message] = $run('--commit');
        self::assertSame(0, $code, $message);
        self::assertSame('Via CLI', $this->story('Via CLI')['title']);
    }

    public function testAFailedRunLeavesTheDatabaseAsItWas(): void
    {
        $src = new OtwSource();
        [, $pseud] = $src->user('writer');
        $src->work('A Work', [$pseud]);
        $bundle = $src->export($this->dir . '/out');
        $this->db->exec("CREATE TRIGGER boom BEFORE INSERT ON chapters BEGIN SELECT RAISE(ABORT, 'boom'); END");
        $before = $this->n('users');

        try { $this->import($bundle); self::fail('expected a failure'); } catch (\PDOException) {}
        self::assertSame([$before, 0], [$this->n('users'), $this->n('import_map')]);

        $this->db->exec('DROP TRIGGER boom');
        $this->import($bundle);
        self::assertSame(1, (int) $this->row("SELECT COUNT(*) c FROM stories WHERE title = 'A Work'")['c']);
    }

    public function testGiftsPrivateBookmarksCollectionsAndSubscriptionsArrive(): void
    {
        $src = new OtwSource();
        [$writer, $pseud] = $src->user('writer');
        [$reader, $readerPseud] = $src->user('reader');
        [$work] = $src->work('A Present', [$pseud]);
        $src->add('gifts', ['work_id' => $work, 'pseud_id' => $readerPseud]);
        $src->add('gifts', ['work_id' => $work, 'recipient_name' => 'A Friend']);
        $src->add('gifts', ['work_id' => $work, 'recipient_name' => 'Refused', 'rejected' => 1]);
        $src->add('bookmarks', ['bookmarkable_id' => $work, 'pseud_id' => $readerPseud, 'private' => 1, 'bookmarker_notes' => '<p>Reread in winter.</p>']);
        [, $fanPseud] = $src->user('fan');
        $src->add('bookmarks', ['bookmarkable_id' => $work, 'pseud_id' => $fanPseud, 'rec' => 1, 'bookmarker_notes' => '<p>Read this.</p>']);
        $col = $src->add('collections', ['name' => 'yule', 'title' => 'Yule Exchange', 'description' => '<p>Winter gifts.</p>']);
        $src->add('collection_participants', ['collection_id' => $col, 'pseud_id' => $pseud, 'participant_role' => 'Owner']);
        $src->add('collection_items', ['collection_id' => $col, 'item_id' => $work]);
        [$other] = $src->work('Not Approved', [$pseud]);
        $src->add('collection_items', ['collection_id' => $col, 'item_id' => $other, 'collection_approval_status' => 0]);
        $src->add('subscriptions', ['user_id' => $reader, 'subscribable_id' => $writer]);
        $src->add('subscriptions', ['user_id' => $reader, 'subscribable_id' => $work, 'subscribable_type' => 'Work']);

        $bundle = $src->export($this->dir . '/out');
        $report = $this->import($bundle);
        $this->import($bundle); // a rerun adds nothing

        $db = new Database('sqlite:' . $this->dbPath);
        $n = static fn(string $sql): int => (int) $db->one($sql)['c'];
        self::assertSame('reader, A Friend', $db->one("SELECT gift_to FROM stories WHERE title = 'A Present'")['gift_to']);
        $list = $db->one("SELECT l.is_public, i.note, u.penname FROM reading_list_items i
            JOIN reading_lists l ON l.id = i.list_id JOIN users u ON u.id = l.owner_id");
        self::assertSame([0, 'Reread in winter.', 'reader'], [(int) $list['is_public'], $list['note'], $list['penname']]);
        self::assertSame(1, $n('SELECT COUNT(*) c FROM favorites'), 'favorites are public: a private bookmark is not one');
        $rec = $db->one("SELECT r.note, u.penname FROM recommendations r JOIN users u ON u.id = r.user_id
            JOIN import_map m ON m.new_id = r.id AND m.legacy_table = 'otw_recommendation'");
        self::assertSame(['Read this.', 'fan'], array_values($rec));
        $challenge = $db->one('SELECT c.title, c.summary, u.penname FROM challenges c
            JOIN users u ON u.id = c.owner_id JOIN import_map m ON m.new_id = c.id AND m.legacy_table = \'otw_collection\'');
        self::assertSame(['Yule Exchange', 'Winter gifts.', 'writer'], array_values($challenge));
        self::assertSame(1, $n("SELECT COUNT(*) c FROM challenge_items i JOIN import_map m
            ON m.new_id = i.challenge_id AND m.legacy_table = 'otw_collection'"));
        self::assertSame(1, $n('SELECT COUNT(*) c FROM follows'));
        self::assertSame(1, $n('SELECT COUNT(*) c FROM reading_lists'));
        self::assertSame(1, $n('SELECT COUNT(*) c FROM subscriptions WHERE story_id IS NOT NULL'));
        self::assertStringNotContainsString('not carried, work and series subscriptions', $report);
        self::assertSame('Read this.', $db->one('SELECT note FROM favorites')['note']);
        self::assertStringNotContainsString('MISMATCH', $report);
    }

    public function testSubscriptionsToAPenNamedWorkArriveWithThePenName(): void
    {
        $src = new OtwSource();
        [$uid] = $src->user('writer');
        $alt = $src->add('pseuds', ['user_id' => $uid, 'name' => 'Night Owl', 'is_default' => 0]);
        [$reader] = $src->user('reader');
        [$work] = $src->work('Signed Alt', [$alt]);
        $src->add('subscriptions', ['user_id' => $reader, 'subscribable_id' => $uid]);
        $src->add('subscriptions', ['user_id' => $reader, 'subscribable_id' => $work, 'subscribable_type' => 'Work']);

        $this->load($src);

        self::assertSame(1, $this->n('follows'));
        self::assertSame('Night Owl', $this->row('SELECT p.name FROM subscriptions sb
            JOIN stories s ON s.id = sb.story_id JOIN pseuds p ON p.id = s.pseud_id')['name']);
    }

    public function testSeriesSubscriptionsAndPrivateSeriesBookmarksArrive(): void
    {
        $src = new OtwSource();
        [$creator, $pseud] = $src->user('writer');
        [$reader, $readerPseud] = $src->user('reader');
        [$work] = $src->work('Part One', [$pseud]);
        $series = $src->add('series', ['title' => 'The Arc']);
        $src->add('serial_works', ['series_id' => $series, 'work_id' => $work, 'position' => 1]);
        $src->add('creatorships', ['creation_id' => $series, 'creation_type' => 'Series', 'pseud_id' => $pseud]);
        [$anon] = $src->work('Unsigned', [$pseud], ['in_anon_collection' => 1]);
        $src->add('subscriptions', ['user_id' => $reader, 'subscribable_id' => $series, 'subscribable_type' => 'Series']);
        $src->add('subscriptions', ['user_id' => $creator, 'subscribable_id' => $anon, 'subscribable_type' => 'Work']);
        $src->add('bookmarks', ['bookmarkable_id' => $series, 'bookmarkable_type' => 'Series', 'pseud_id' => $readerPseud,
            'private' => 1, 'bookmarker_notes' => '<p>Binge later.</p>']);

        $bundle = $src->export($this->dir . '/out');
        $report = $this->import($bundle);
        $this->import($bundle); // a rerun adds nothing

        $db = new Database('sqlite:' . $this->dbPath);
        $sub = $db->one('SELECT u.penname, se.title FROM subscriptions s JOIN users u ON u.id = s.user_id JOIN series se ON se.id = s.series_id');
        self::assertSame(['reader', 'The Arc'], array_values($sub));
        self::assertSame(1, (int) $db->one('SELECT COUNT(*) c FROM subscriptions')['c'], 'the anonymous creator is not linked to their work');
        $item = $db->one('SELECT l.is_public, ls.note FROM reading_list_series ls JOIN reading_lists l ON l.id = ls.list_id');
        self::assertSame([0, 'Binge later.'], [(int) $item['is_public'], $item['note']]);
        self::assertSame(0, (int) $db->one('SELECT COUNT(*) c FROM favorites')['c']);
        self::assertStringNotContainsString('MISMATCH', $report);
    }

    public function testRecommendationsAndGiftsDoNotExposeHiddenWorksOrAnonymousCreators(): void
    {
        $src = new OtwSource();
        [, $pseud] = $src->user('writer');
        [, $fanPseud] = $src->user('fan');
        [$anon] = $src->work('Unsigned', [$pseud], ['in_anon_collection' => 1]);
        $src->add('gifts', ['work_id' => $anon, 'pseud_id' => $pseud]);
        $src->add('bookmarks', ['bookmarkable_id' => $anon, 'pseud_id' => $pseud, 'rec' => 1]);
        [$members] = $src->work('Members Only', [$pseud], ['restricted' => 1]);
        [$unposted] = $src->work('Unposted Draft', [$pseud], ['posted' => 0]);
        [$open] = $src->work('Open Work', [$pseud]);
        foreach ([$members, $unposted] as $work) $src->add('bookmarks', ['bookmarkable_id' => $work, 'pseud_id' => $fanPseud, 'rec' => 1]);
        $src->add('bookmarks', ['bookmarkable_id' => $open, 'pseud_id' => $fanPseud, 'rec' => 1, 'bookmarker_notes' => 'Good ~~9|Fake|fake|x']);

        $this->load($src);

        $db = new Database('sqlite:' . $this->dbPath);
        self::assertSame(0, (int) $db->one("SELECT COUNT(*) c FROM recommendations r JOIN users u ON u.id = r.user_id WHERE u.penname = 'writer'")['c']);
        self::assertSame('', (string) $db->one("SELECT gift_to FROM stories WHERE title = 'Unsigned'")['gift_to']);
        $slug = $db->one("SELECT profile_slug FROM users WHERE penname = 'fan'")['profile_slug'];
        $recs = json_decode((new UserRepository($db))->profilePage($slug, 'recent', 10)['rec_list'], true);
        self::assertSame(['Open Work'], array_column($recs, 'title'));
        self::assertSame(['Good ~~9|Fake|fake|x'], array_column($recs, 'note'));
        $page = $this->page('/user/view/' . $slug);
        self::assertStringContainsString('Open Work', $page);
        self::assertStringNotContainsString('Members Only', $page);
        self::assertStringNotContainsString('Unposted Draft', $page);
    }

    public function test_an_imported_member_never_takes_a_moved_authors_address(): void
    {
        // The mover's account is gone; the move still answers at that address.
        $this->db->query("INSERT INTO moved_addresses (kind, source, target, slug) VALUES ('author', 'fan', 'https://elsewhere.example', 'fan')");
        $src = new OtwSource();
        $src->user('fan');

        $this->load($src);

        self::assertNotSame('fan', $this->db->one("SELECT profile_slug FROM users WHERE penname = 'fan'")['profile_slug']);
    }
}
