<?php // app/Features/Challenges/Tests/ScheduledReviewTest.php
namespace App\Features\Challenges\Tests;
use PHPUnit\Framework\Attributes\Medium;
use Kip\App;
use Kip\Database;
use Kip\Migrations\Migrator;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/** A schedule sets when a chapter goes out, never whether it was reviewed:
 *  what a member without direct-publish rights schedules waits for a
 *  moderator, and keeps its time once approved. */
#[Medium]
final class ScheduledReviewTest extends TestCase
{
    private const LATER = '2099-01-01T00:00';
    private const PAST = '2000-01-01T00:00:00Z';
    private const JSON = ['accept' => 'application/json'];

    private string $path = '';
    private string $cacheDir = '';
    private Database $db;
    private int $member = 0;
    private int $moderator = 0;

    protected function setUp(): void
    {
        $this->path = \App\Tests\Support\SchemaTemplate::seededPath('kiption-rev-');
        $this->cacheDir = sys_get_temp_dir() . '/kiption-rev-cache-' . uniqid('', true);
        $this->db = new Database('sqlite:' . $this->path);
        (new Migrator($this->db, \App\Tests\Support\AppLayout::migrations()))->migrate();
        \App\Features::init($this->db, []);
        $this->member = $this->user('newcomer', 'member');
        $this->moderator = $this->user('warden', 'moderator');
    }

    protected function tearDown(): void
    {
        \App\Features::reset();
        @unlink($this->path); @unlink($this->path . '-wal'); @unlink($this->path . '-shm');
        exec('rm -rf ' . escapeshellarg($this->cacheDir));
    }

    private function user(string $name, string $role): int
    {
        $this->db->query('INSERT INTO users (email, password_hash, penname, role, email_verified_at, approved_at) VALUES (?, ?, ?, ?, ?, ?)',
            ["$name@e.test", \App\Tests\Support\Hashes::of('password123'), $name, $role, date('c'), date('c')]);
        return (int) $this->db->lastInsertId();
    }

    /** A story of the member's: 'live' (approved), 'held' (in the story queue) or 'draft'. */
    private function story(string $slug, string $state, ?int $author = null): int
    {
        $this->db->query('INSERT INTO stories (title, slug, summary, author_id, rating_id, validated, is_draft) VALUES (?, ?, ?, ?, (SELECT id FROM ratings LIMIT 1), ?, ?)',
            [ucfirst($slug), $slug, 's.', $author ?? $this->member, $state === 'live' ? 1 : 0, $state === 'draft' ? 1 : 0]);
        return (int) $this->db->lastInsertId();
    }

    private function client(int $as): TestClient
    {
        $app = new App([
            'app_dir' => dirname(__DIR__, 4) . '/app',
            'env' => 'prod',
            'views' => dirname(__DIR__, 4) . '/app/views',
            'db' => ['dsn' => 'sqlite:' . $this->path],
            'log_db' => ['dsn' => 'sqlite::memory:'],
            'mail' => ['transport' => 'log', 'log_path' => $this->cacheDir . '-mail.log', 'from' => 'noreply@localhost'],
            'uploads' => ['dir' => sys_get_temp_dir() . '/kiption-rev-upl'],
            'site_name' => 'Kiption', 'base_url' => 'https://archive.example', 'validation_required' => true,
            'static_cache' => ['dir' => $this->cacheDir],
        ]);
        return (new TestClient($app))->actingAs($as);
    }

    /** Time passes: every stored schedule falls due, then cron runs. */
    private function release(): string
    {
        $this->db->query('UPDATE chapters SET publish_at = ? WHERE publish_at IS NOT NULL', [self::PAST]);
        $cmd = sprintf('KIP_DB_DSN=%s KIP_STATIC_CACHE_DIR=%s %s %s release:due --mail-log=%s 2>&1',
            escapeshellarg('sqlite:' . $this->path), escapeshellarg($this->cacheDir), escapeshellarg(PHP_BINARY),
            escapeshellarg(dirname(__DIR__, 4) . '/bin/kip'), escapeshellarg($this->cacheDir . '-mail.log'));
        exec($cmd, $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        return implode("\n", $out);
    }

    private function chapter(string $title): array
    {
        return $this->db->one('SELECT ch.id, ch.validated, ch.publish_at, ch.position, s.validated AS story_validated, s.is_draft AS story_draft
                               FROM chapters ch JOIN stories s ON s.id = ch.story_id WHERE ch.title = ?', [$title]);
    }

    private function assertUnpublished(string $title): void
    {
        $row = $this->chapter($title);
        $this->assertSame(0, (int) $row['validated'], "$title went out without review");
    }

    private function inQueue(string $title): bool
    {
        return $this->db->one('SELECT 1 AS x FROM chapters ch JOIN stories s ON s.id = ch.story_id WHERE ch.title = ? AND '
            . \App\Repositories\AuthoringRepository::WAITING_CHAPTER, [$title]) !== null;
    }

    private function create(int $as, string $slug, string $title, string $at = self::LATER, array $headers = [], array $extra = []): void
    {
        $c = $this->client($as);
        $res = $c->post('/chapter/create/' . $slug, $extra + ['_token' => $c->csrfToken(), 'title' => $title, 'content' => 'Scheduled words.', 'publish_at' => $at], $headers);
        $this->assertContains($res->status, [200, 302], $res->body);
    }

    private function edit(int $as, string $slug, int $position, array $fields): void
    {
        $c = $this->client($as);
        $form = $c->get("/chapter/edit/$slug/$position")->body;
        $row = $this->db->one('SELECT ch.title, ch.content FROM chapters ch JOIN stories s ON s.id = ch.story_id WHERE s.slug = ? AND ch.position = ?', [$slug, $position]);
        $res = $c->post("/chapter/update/$slug/$position", $fields + ['_token' => $c->csrfToken(), 'title' => $row['title'], 'content' => $row['content'],
            'base_revision' => \App\Tests\Support\ChapterForm::revision($form)]);
        $this->assertSame(302, $res->status, $res->body);
    }

    private function approve(string $title): void
    {
        $res = $this->client($this->moderator)->postWithToken('/queue/chapter/' . $this->chapter($title)['id'] . '/approve', []);
        $this->assertSame(302, $res->status, $res->body);
    }

    private function approveStory(string $slug): void
    {
        $id = (int) $this->db->one('SELECT id FROM stories WHERE slug = ?', [$slug])['id'];
        $res = $this->client($this->moderator)->postWithToken("/queue/story/$id/approve", []);
        $this->assertSame(302, $res->status, $res->body);
    }

    /** The story's own questions, which the editor posts while a story is still a draft. */
    private function answers(): array
    {
        return ['summary' => 's.', 'language' => 'en', 'rating_id' => (string) $this->db->one('SELECT id FROM ratings LIMIT 1')['id'],
            'categories' => [(string) $this->db->one('SELECT id FROM categories WHERE locked = 0 LIMIT 1')['id']]];
    }

    private function newStory(int $as, string $title, array $headers = [], array $extra = []): void
    {
        $c = $this->client($as);
        $res = $c->post('/story/create', ['_token' => $c->csrfToken(), 'title' => $title, 'chapter_title' => "$title chapter",
            'content' => 'Scheduled words.', 'summary' => 's.', 'language' => 'en', 'publish_at' => self::LATER,
            'rating_id' => (string) $this->db->one('SELECT id FROM ratings LIMIT 1')['id'],
            'categories' => [(string) $this->db->one('SELECT id FROM categories WHERE locked = 0 LIMIT 1')['id']]] + $extra, $headers);
        $this->assertContains($res->status, [200, 302], $res->body);
    }

    public function test_a_members_scheduled_new_chapter_waits_in_the_queue(): void
    {
        $this->story('mine', 'live');
        $this->create($this->member, 'mine', 'Sent');
        $this->release();
        $this->assertUnpublished('Sent');
        $this->assertTrue($this->inQueue('Sent'));
    }

    public function test_the_editor_save_request_is_held_the_same_way(): void
    {
        $this->story('mine', 'live');
        $this->create($this->member, 'mine', 'Sent', self::LATER, self::JSON, ['save_key' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa']);
        $this->newStory($this->member, 'Fresh', self::JSON, ['save_key' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb']);
        $this->release();
        $this->assertUnpublished('Sent');
        $this->assertUnpublished('Fresh chapter');
    }

    public function test_scheduling_on_edit_does_not_release_a_held_chapter_or_a_draft(): void
    {
        $sid = $this->story('mine', 'live');
        $this->db->query("INSERT INTO chapters (story_id, position, title, content, validated, word_count) VALUES (?, 1, 'Queued', 'w.', 0, 1)", [$sid]);
        $this->db->query("INSERT INTO chapters (story_id, position, title, content, validated, word_count, is_draft) VALUES (?, 2, 'Drafted', 'w.', 0, 1, 1)", [$sid]);
        $this->edit($this->member, 'mine', 1, ['publish_at' => self::LATER]);
        $this->edit($this->member, 'mine', 2, ['publish_at' => self::LATER]);
        $this->release();
        $this->assertUnpublished('Queued');
        $this->assertUnpublished('Drafted');
    }

    public function test_a_scheduled_chapter_never_publishes_a_members_new_or_draft_story(): void
    {
        $this->newStory($this->member, 'Fresh');
        $this->story('sketch', 'draft');
        $this->create($this->member, 'sketch', 'On a draft', self::LATER, [], ['story_title' => 'Sketch'] + $this->answers());
        $sid = $this->story('notes', 'draft');
        $this->db->query("INSERT INTO chapters (story_id, position, title, content, validated, word_count, is_draft) VALUES (?, 1, 'Draft edit', 'w.', 0, 1, 1)", [$sid]);
        $this->edit($this->member, 'notes', 1, ['publish_at' => self::LATER, 'story_title' => 'Notes'] + $this->answers());
        $this->release();
        foreach (['Fresh chapter', 'On a draft', 'Draft edit'] as $title) {
            $this->assertUnpublished($title);
            $row = $this->chapter($title);
            $this->assertSame([0, 0], [(int) $row['story_validated'], (int) $row['story_draft']], "$title: the story waits in the story queue");
        }
    }

    public function test_an_approved_chapter_leaves_the_queue_and_goes_out_at_its_time(): void
    {
        $this->story('mine', 'live');
        $this->create($this->member, 'mine', 'Sent');
        $this->approve('Sent');
        $this->assertUnpublished('Sent');
        $this->assertSame('2099-01-01T00:00:00Z', $this->chapter('Sent')['publish_at']);
        $this->assertFalse($this->inQueue('Sent'));
        $this->assertStringContainsString('Released 1 chapter(s).', $this->release());
        $this->assertSame(1, (int) $this->chapter('Sent')['validated']);
    }

    public function test_a_stale_remove_leaves_an_approved_schedule_alone(): void
    {
        $this->story('mine', 'live');
        $this->create($this->member, 'mine', 'Sent');
        $id = $this->chapter('Sent')['id'];
        $this->approve('Sent');
        // a second moderator's queue page, loaded before the approval
        $this->client($this->moderator)->postWithToken("/queue/chapter/$id/remove", ['confirmed' => '1']);
        $this->assertSame('2099-01-01T00:00:00Z', $this->chapter('Sent')['publish_at']);
    }

    public function test_followers_hear_of_a_scheduled_chapter_when_it_goes_out_not_when_it_is_approved(): void
    {
        $sid = $this->story('mine', 'live');
        $this->db->query("INSERT INTO chapters (story_id, position, title, content, validated, word_count) VALUES (?, 1, 'Out', 'w.', 1, 1)", [$sid]);
        $this->db->query('INSERT INTO follows (follower_id, author_id) VALUES (?, ?)', [$this->user('fan', 'member'), $this->member]);
        $told = fn (): int => (int) $this->db->one("SELECT COUNT(*) AS n FROM notifications WHERE kind = 'update'")['n'];
        $this->create($this->member, 'mine', 'Sent');
        $this->approve('Sent');
        $this->assertSame(0, $told());
        $this->release();
        $this->assertSame(1, $told());
    }

    public function test_approving_a_chapter_past_its_time_publishes_it_at_once(): void
    {
        $this->story('mine', 'live');
        $this->create($this->member, 'mine', 'Sent', '2000-01-01T00:00');
        $this->approve('Sent');
        $this->assertSame(1, (int) $this->chapter('Sent')['validated']);
    }

    public function test_an_approved_story_keeps_its_chapters_schedule(): void
    {
        $this->newStory($this->member, 'Fresh');
        $this->approveStory('fresh');
        $this->assertUnpublished('Fresh chapter');
        $this->assertSame(1, (int) $this->chapter('Fresh chapter')['story_validated']);
        $this->assertFalse($this->inQueue('Fresh chapter'));
        $this->release();
        $this->assertSame(1, (int) $this->chapter('Fresh chapter')['validated']);
    }

    public function test_changing_approved_text_sends_it_back_to_the_queue(): void
    {
        $this->story('mine', 'live');
        $this->create($this->member, 'mine', 'Sent');
        $this->approve('Sent');
        $this->edit($this->member, 'mine', 1, ['publish_at' => '2098-01-01T00:00']);
        $this->assertFalse($this->inQueue('Sent'), 'a new time alone keeps the approval');
        $this->edit($this->member, 'mine', 1, ['publish_at' => self::LATER, 'content' => 'Different words.']);
        $this->assertTrue($this->inQueue('Sent'));
        $this->release();
        $this->assertUnpublished('Sent');
    }

    public function test_trusted_authors_schedule_as_before(): void
    {
        $trusted = $this->user('regular', 'validated_author');
        $this->story('theirs', 'live', $trusted);
        $this->create($trusted, 'theirs', 'Trusted');
        $this->newStory($trusted, 'Debut');
        $this->assertSame(1, (int) $this->chapter('Debut chapter')['story_draft']);
        $this->assertStringContainsString('Released 2 chapter(s).', $this->release());
        $this->assertSame(1, (int) $this->chapter('Trusted')['validated']);
        $debut = $this->chapter('Debut chapter');
        $this->assertSame([1, 1, 0], [(int) $debut['validated'], (int) $debut['story_validated'], (int) $debut['story_draft']]);
    }

    public function test_with_review_switched_off_every_schedule_releases(): void
    {
        $this->story('mine', 'live');
        $this->create($this->member, 'mine', 'Sent');
        $this->db->query("INSERT INTO settings (key, value) VALUES ('validation_required', '0') ON CONFLICT(key) DO UPDATE SET value = excluded.value");
        $this->release();
        $this->assertSame(1, (int) $this->chapter('Sent')['validated']);
    }

    public function test_a_members_rewrite_of_a_trusted_schedule_waits(): void
    {
        $trusted = $this->user('regular', 'validated_author');
        $sid = $this->story('shared', 'live', $trusted);
        $this->db->query('INSERT INTO coauthors (story_id, user_id) VALUES (?, ?)', [$sid, $this->member]);
        $this->create($trusted, 'shared', 'Theirs');
        $this->edit($this->member, 'shared', 1, ['content' => 'Swapped words.']);
        $this->release();
        $this->assertUnpublished('Theirs');
        $this->assertTrue($this->inQueue('Theirs'));
    }

    /** Rows scheduled before the upgrade: only those no unreviewed writer could have made carry over. */
    public function test_the_upgrade_holds_schedules_it_cannot_vouch_for(): void
    {
        $migration = require dirname(__DIR__, 4) . '/app/migrations/081_release_clearance.php';
        $migration->down($this->db);
        $trusted = $this->user('regular', 'validated_author');
        $plant = function (int $storyId, string $title): void {
            $this->db->query('INSERT INTO chapters (story_id, position, title, content, validated, word_count, publish_at)
                              VALUES (?, 1, ?, \'w.\', 0, 1, ?)', [$storyId, $title, self::PAST]);
        };
        $plant($this->story('mine', 'live'), 'By a member');
        $plant($this->story('theirs', 'live', $trusted), 'By a trusted author');
        $plant($this->story('debut', 'draft', $trusted), 'On a draft story');
        $plant($shared = $this->story('shared', 'live', $trusted), 'With a member co-author');
        $this->db->query('INSERT INTO coauthors (story_id, user_id) VALUES (?, ?)', [$shared, $this->member]);
        $plant($open = $this->story('open', 'live', $trusted), 'On a round robin');
        $this->db->query('UPDATE stories SET round_robin = 1 WHERE id = ?', [$open]);
        $migration->up($this->db);

        $this->assertStringContainsString('Released 2 chapter(s).', $this->release());
        foreach (['By a trusted author', 'On a draft story'] as $title) {
            $this->assertSame(1, (int) $this->chapter($title)['validated'], $title);
        }
        foreach (['By a member', 'With a member co-author', 'On a round robin'] as $title) {
            $this->assertUnpublished($title);
            $this->assertTrue($this->inQueue($title), $title);
        }
    }
}
