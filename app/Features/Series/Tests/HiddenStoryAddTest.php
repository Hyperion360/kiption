<?php // app/Features/Series/Tests/HiddenStoryAddTest.php
namespace App\Features\Series\Tests;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Medium;
use Kip\App;
use Kip\Database;
use Kip\Migrations\Migrator;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/** A series or challenge must never be a way to read the title of a story
 *  its owner cannot otherwise see: not by adding it, and not through rows
 *  that are already there. Every case runs against both features. */
#[Medium]
final class HiddenStoryAddTest extends TestCase
{
    private const TITLE = 'Sealed Manuscript';
    private const SLUG = 'sealed-manuscript';
    private const FEATURES = [
        'series' => ['table' => 'series', 'items' => 'series_items', 'fk' => 'series_id', 'view' => '/series/view/', 'add' => '/series/add/', 'confirm' => '/series/confirm/'],
        'challenges' => ['table' => 'challenges', 'items' => 'challenge_items', 'fk' => 'challenge_id', 'view' => '/challenges/view/', 'add' => '/challenges/join/', 'confirm' => '/challenges/confirm/'],
    ];
    private const HIDDEN = [
        'draft' => 'validated = 0, is_draft = 1',
        'waiting' => 'validated = 0',
        'deleted' => "deleted_at = '2026-01-01T00:00:00Z'",
    ];

    private string $path = '';
    private string $cacheDir = '';
    private Database $db;
    private int $author = 0;
    private int $coauthor = 0;
    private int $owner = 0;
    private int $member = 0;
    private int $admin = 0;
    private int $story = 0;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'kiption-hidden-') . '.sqlite';
        $this->cacheDir = sys_get_temp_dir() . '/kiption-hidden-cache-' . uniqid('', true);
        $this->db = new Database('sqlite:' . $this->path);
        (new Migrator($this->db, \App\Tests\Support\AppLayout::migrations()))->migrate();
        \App\Seeder::run($this->db);
        \App\Features::init($this->db, []);
        $this->author = $this->user('writer');
        $this->coauthor = $this->user('cowriter');
        $this->owner = $this->user('curator');
        $this->member = $this->user('passerby');
        $this->admin = $this->user('keeper', 'admin');
        $this->db->query('INSERT INTO stories (title, slug, summary, author_id, rating_id, validated) SELECT ?, ?, ?, ?, rating_id, 1 FROM stories LIMIT 1',
            [self::TITLE, self::SLUG, '', $this->author]);
        $this->story = (int) $this->db->lastInsertId();
        $this->db->query('INSERT INTO coauthors (story_id, user_id) VALUES (?, ?)', [$this->story, $this->coauthor]);
    }

    protected function tearDown(): void
    {
        \App\Features::reset();
        @unlink($this->path); @unlink($this->path . '-wal'); @unlink($this->path . '-shm');
        exec('rm -rf ' . escapeshellarg($this->cacheDir));
    }

    public static function hiddenStates(): iterable
    {
        foreach (array_keys(self::FEATURES) as $feature) {
            foreach (array_keys(self::HIDDEN) as $state) yield "$feature, $state" => [$feature, $state];
        }
    }

    public static function features(): iterable
    {
        foreach (array_keys(self::FEATURES) as $feature) yield $feature => [$feature];
    }

    #[DataProvider('hiddenStates')]
    public function test_nobody_outside_the_story_can_add_it_while_hidden(string $feature, string $state): void
    {
        $this->hide($state);
        $this->container($feature, 'mine', 'open');
        // the owner, and a third member whose "not your story" refusal would
        // confirm the slug exists: both read exactly like an unknown slug
        foreach ([$this->owner, $this->member] as $actor) {
            $unknown = $this->add($feature, 'mine', 'no-such-story', $actor);
            $res = $this->add($feature, 'mine', self::SLUG, $actor);
            $this->assertSame(404, $res->status);
            $this->assertSame($unknown->body, $res->body);
        }
        $this->assertSame(0, $this->itemCount($feature));
        $this->assertStringNotContainsString(self::TITLE, $this->page($feature, 'mine', $this->owner));
    }

    #[DataProvider('hiddenStates')]
    public function test_rows_already_there_stay_hidden(string $feature, string $state): void
    {
        $this->container($feature, 'mine', 'moderated');
        $this->container($feature, 'theirs', 'open');
        $this->row($feature, 'mine', 1);
        $this->row($feature, 'theirs', 0);
        $this->hide($state);
        foreach (['mine', 'theirs'] as $slug) {
            foreach ([null, $this->owner, $this->member] as $viewer) {
                $body = $this->page($feature, $slug, $viewer);
                $this->assertStringNotContainsString(self::TITLE, $body);
                $this->assertStringNotContainsString('/story/view/' . self::SLUG, $body);
                $this->assertStringContainsString('0 works', $body);
            }
        }
        foreach ([$this->author, $this->coauthor, $this->admin] as $viewer) {
            $body = $this->page($feature, 'mine', $viewer);
            if ($state === 'deleted') {
                $this->assertStringNotContainsString(self::TITLE, $body);
            } else {
                $this->assertStringContainsString(self::TITLE, $body);
                $this->assertStringContainsString('1 works', $body);
            }
        }
        if ($feature === 'challenges') {
            $index = $this->client($this->owner)->get('/challenges')->body;
            $this->assertStringNotContainsString('1 works', $index);
        } else {
            $account = $this->client($this->owner)->get('/account')->body;
            $this->assertStringContainsString('0 works · moderated', $account);
            $this->assertStringContainsString('0 works · open', $account);
            $this->assertStringNotContainsString('1 pending', $account);
        }
    }

    #[DataProvider('features')]
    public function test_confirming_a_hidden_row_does_nothing(string $feature): void
    {
        $this->container($feature, 'mine', 'moderated');
        $item = $this->row($feature, 'mine', 0);
        $this->hide('draft');
        $this->client($this->owner)->postWithToken(self::FEATURES[$feature]['confirm'] . 'mine/' . $item, []);
        $this->assertSame(0, (int) $this->db->one('SELECT confirmed FROM ' . self::FEATURES[$feature]['items'] . ' WHERE id = ?', [$item])['confirmed']);
        $this->assertSame([], $this->db->all('SELECT kind FROM notifications'));
    }

    #[DataProvider('features')]
    public function test_the_authors_can_add_their_own_draft(string $feature): void
    {
        $this->hide('draft');
        foreach (['writer-set' => $this->author, 'cowriter-set' => $this->coauthor] as $slug => $actor) {
            $this->container($feature, $slug, 'open', $actor);
            $this->assertSame(302, $this->add($feature, $slug, self::SLUG, $actor)->status);
            $this->assertStringContainsString(self::TITLE, $this->page($feature, $slug, $actor));
        }
    }

    #[DataProvider('features')]
    public function test_submitting_a_draft_does_not_tell_the_owner_its_title(string $feature): void
    {
        $this->container($feature, 'mine', 'moderated');
        $this->hide('draft');
        $this->assertSame(302, $this->add($feature, 'mine', self::SLUG, $this->author)->status);
        $this->assertSame(1, $this->itemCount($feature));
        $this->assertSame([], $this->db->all('SELECT kind FROM notifications WHERE user_id = ?', [$this->owner]));
    }

    #[DataProvider('features')]
    public function test_members_only_stories_stay_behind_sign_in(string $feature): void
    {
        $this->db->query('UPDATE stories SET is_restricted = 1 WHERE id = ?', [$this->story]);
        $this->container($feature, 'mine', 'open');
        $this->assertSame(302, $this->add($feature, 'mine', self::SLUG, $this->owner)->status);
        $this->assertStringContainsString(self::TITLE, $this->page($feature, 'mine', $this->member));
        $guest = $this->page($feature, 'mine', null);
        $this->assertStringNotContainsString(self::TITLE, $guest);
        $this->assertStringContainsString('0 works', $guest);
    }

    public function test_stored_notices_stop_naming_a_hidden_story(): void
    {
        // Rows an older release wrote when it told the owner a draft's title.
        foreach (['series_submit', 'challenge_submit', 'update'] as $kind) {
            $this->db->query('INSERT INTO notifications (user_id, kind, story_id, actor_id, story_title) VALUES (?, ?, ?, ?, ?)',
                [$this->owner, $kind, $this->story, $this->member, self::TITLE]);
        }
        $this->hide('draft');
        $inbox = $this->client($this->owner)->get('/notifications')->body;
        $this->assertStringNotContainsString(self::TITLE, $inbox);
        $this->assertStringNotContainsString('/story/view/' . self::SLUG, $inbox);
        $this->assertSame(3, substr_count($inbox, 'an unpublished story'));
        $this->db->query('UPDATE stories SET validated = 1, is_draft = 0 WHERE id = ?', [$this->story]);
        $this->assertStringContainsString(self::TITLE, $this->client($this->owner)->get('/notifications')->body);
    }

    public function test_moving_a_series_item_steps_over_hidden_rows(): void
    {
        $this->container('series', 'mine', 'open');
        $public = static fn (Database $db, string $slug): int => (int) $db->one('SELECT id FROM stories WHERE slug = ?', [$slug])['id'];
        $first = $this->row('series', 'mine', 1, $public($this->db, 'the-rabbit-hole'));
        $this->row('series', 'mine', 1);
        $last = $this->row('series', 'mine', 1, $public($this->db, 'after-hours'));
        $this->hide('draft');
        $this->client($this->owner)->postWithToken("/series/move/mine/$last/up", []);
        $order = array_column($this->db->all('SELECT id FROM series_items WHERE id IN (?, ?) ORDER BY position', [$first, $last]), 'id');
        $this->assertSame([$last, $first], array_map('intval', $order));
    }

    private function user(string $penname, string $role = 'member'): int
    {
        $this->db->query('INSERT INTO users (email, password_hash, penname, role, email_verified_at, approved_at, profile_slug) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$penname . '@e.test', 'x', $penname, $role, date('c'), date('c'), $penname]);
        return (int) $this->db->lastInsertId();
    }

    private function hide(string $state): void
    {
        $this->db->query('UPDATE stories SET ' . self::HIDDEN[$state] . ' WHERE id = ?', [$this->story]);
    }

    private function container(string $feature, string $slug, string $membership, ?int $owner = null): void
    {
        $this->db->query('INSERT INTO ' . self::FEATURES[$feature]['table'] . ' (title, slug, summary, owner_id, membership) VALUES (?, ?, ?, ?, ?)',
            ['Set ' . $slug, $slug, '', $owner ?? $this->owner, $membership]);
    }

    /** A row written straight into the table: what an older release left behind. */
    private function row(string $feature, string $slug, int $confirmed, ?int $story = null): int
    {
        $f = self::FEATURES[$feature];
        $this->db->query("INSERT INTO {$f['items']} ({$f['fk']}, story_id, position, confirmed)
            SELECT c.id, ?, (SELECT COALESCE(MAX(position), 0) + 1 FROM {$f['items']} x WHERE x.{$f['fk']} = c.id), ?
            FROM {$f['table']} c WHERE c.slug = ?", [$story ?? $this->story, $confirmed, $slug]);
        return (int) $this->db->lastInsertId();
    }

    private function itemCount(string $feature): int
    {
        return (int) $this->db->one('SELECT COUNT(*) c FROM ' . self::FEATURES[$feature]['items'] . ' WHERE story_id = ?', [$this->story])['c'];
    }

    private function add(string $feature, string $slug, string $storySlug, int $actor): \Kip\Http\Response
    {
        return $this->client($actor)->postWithToken(self::FEATURES[$feature]['add'] . $slug, ['story_slug' => $storySlug]);
    }

    private function page(string $feature, string $slug, ?int $viewer): string
    {
        $res = $this->client($viewer)->get(self::FEATURES[$feature]['view'] . $slug);
        $this->assertSame(200, $res->status);
        return $res->body;
    }

    private function client(?int $as = null): TestClient
    {
        $client = new TestClient(new App([
            'app_dir' => dirname(__DIR__, 4) . '/app',
            'env' => 'prod',
            'views' => dirname(__DIR__, 4) . '/app/views',
            'db' => ['dsn' => 'sqlite:' . $this->path],
            'log_db' => ['dsn' => 'sqlite::memory:'],
            'mail' => ['transport' => 'log', 'log_path' => tempnam(sys_get_temp_dir(), 'kiption-hidden-mail-') . '.log', 'from' => 'noreply@localhost'],
            'uploads' => ['dir' => sys_get_temp_dir() . '/kiption-hidden-upl'],
            'site_name' => 'Kiption', 'base_url' => 'https://archive.example',
            'static_cache' => ['enabled' => true, 'dir' => $this->cacheDir],
        ]));
        return $as === null ? $client : $client->actingAs($as);
    }
}
