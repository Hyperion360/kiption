<?php // tests/ChapterGateTest.php
namespace App\Tests;

use App\Extension\Gate;
use App\Repositories\AuthoringRepository;
use App\Tests\Support\FakeGate;
use Kip\App;
use Kip\Database;
use Kip\Http\Request;
use Kip\Testing\TestClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;

/** The chapter_gate extension point: off by default, fail-closed when named. */
#[Large]
final class ChapterGateTest extends TestCase
{
    private const SECOND = 'quillsecondbody';
    private string $path = '';
    private Database $db;
    private int $storyId = 0;

    protected function setUp(): void
    {
        $this->path = \App\Tests\Support\SchemaTemplate::seededPath('kiption-gate-');
        $this->db = new Database('sqlite:' . $this->path);
        (new \Kip\Migrations\Migrator($this->db, \App\Tests\Support\AppLayout::migrations()))->migrate();
        $this->db->query('INSERT INTO stories (title, slug, summary, author_id, rating_id, validated, word_count) VALUES (?, ?, ?, 1, (SELECT id FROM ratings LIMIT 1), 1, 9)', ['Gated Fixture', 'gx', 's.']);
        $this->storyId = (int) $this->db->lastInsertId();
        foreach ([[1, 'One'], [2, 'Early Two'], [3, 'Early Three']] as [$pos, $title]) {
            $this->db->query('INSERT INTO chapters (story_id, position, title, content, validated, word_count) VALUES (?, ?, ?, ?, 1, 3)',
                [$this->storyId, $pos, $title, $pos === 2 ? self::SECOND . ' teaser here.' : 'Some words here.']);
        }
        \App\Settings::apply($this->config());
        \App\Features::init($this->db, []);
        FakeGate::reset();
        Gate::reset();
    }

    protected function tearDown(): void
    {
        Gate::reset();
        FakeGate::reset();
        \App\Features::reset();
        unset($this->db);
        @unlink($this->path); @unlink($this->path . '-wal'); @unlink($this->path . '-shm');
    }

    private function config(): array
    {
        return [
            'app_dir' => dirname(__DIR__) . '/app',
            'env' => 'prod',
            'views' => dirname(__DIR__) . '/app/views',
            'db' => ['dsn' => 'sqlite:' . $this->path],
            'log_db' => ['dsn' => 'sqlite::memory:'],
            'mail' => ['transport' => 'log', 'log_path' => sys_get_temp_dir() . '/kiption-gate-test.log', 'from' => 'noreply@kiption.test'],
            'uploads' => ['dir' => sys_get_temp_dir() . '/kiption-gate-upl'],
        ];
    }

    private function on(): void
    {
        Gate::init(['chapter_gate' => FakeGate::class]);
    }

    private function client(int $uid = 0): TestClient
    {
        $c = new TestClient(new App($this->config()));
        if ($uid !== 0) $c->actingAs($uid);
        return $c;
    }

    private function post(string $path, array $data = []): object
    {
        $c = $this->client(1);
        return $c->post($path, $data + ['_token' => $c->csrfToken()]);
    }

    private function chapterId(int $pos): int
    {
        return (int) $this->db->one('SELECT id FROM chapters WHERE story_id = ? AND position = ?', [$this->storyId, $pos])['id'];
    }

    // ── Loading ────────────────────────────────────────────────────────

    public function test_no_gate_is_the_default(): void
    {
        $config = require dirname(__DIR__) . '/config.php';
        $this->assertArrayHasKey('chapter_gate', $config);
        $this->assertNull($config['chapter_gate']);
        Gate::init($config);
        $this->assertNull(Gate::current());
    }

    public static function brokenGates(): array
    {
        return ['missing class' => ['App\\Nope\\MissingGate'], 'wrong interface' => [\stdClass::class], 'not a string' => [true]];
    }

    #[DataProvider('brokenGates')]
    public function test_a_named_gate_that_cannot_load_refuses_to_boot(mixed $class): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('chapter_gate');
        Gate::init(['chapter_gate' => $class]);
    }

    public static function entryPoints(): array
    {
        return ['front controller' => ['public/index.php', ''], 'bin/kip' => ['bin/kip', 'help']];
    }

    #[DataProvider('entryPoints')]
    public function test_entry_points_refuse_to_boot_on_a_broken_gate(string $script, string $args): void
    {
        $env = 'KIP_CHAPTER_GATE=' . escapeshellarg('App\\Nope\\MissingGate') . ' KIP_DB_DSN=' . escapeshellarg('sqlite:' . $this->path)
            . ' KIP_CACHE_DB_DSN=' . escapeshellarg('sqlite::memory:')
            . ' KIP_STATIC_CACHE_DIR=' . escapeshellarg($this->path . '-static');
        exec($env . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/' . $script) . ' ' . $args . ' 2>&1', $out, $code);
        $this->assertNotSame(0, $code, implode("\n", $out));
        $this->assertStringContainsString('chapter_gate', implode("\n", $out));
    }

    public function test_the_static_builder_refuses_a_broken_gate(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('chapter_gate');
        \App\StaticCache\Builder::build($this->config() + ['chapter_gate' => 'App\\Nope\\MissingGate'], $this->path . '-static', );
    }

    // ── Reading ────────────────────────────────────────────────────────

    public function test_a_gate_that_adds_nothing_leaves_pages_byte_for_byte(): void
    {
        $paths = ['/story/view/gx', '/story/read/gx/1', '/story/read/gx/2', '/story/download/gx/html'];
        $plain = array_map(fn (string $p): string => $this->client()->get($p)->body, $paths);
        Gate::init(['chapter_gate' => \App\Tests\Support\SilentGate::class]);
        foreach ($paths as $i => $p) {
            $this->assertSame($plain[$i], $this->client()->get($p)->body, $p);
        }
    }

    public function test_story_page_shows_the_badge_true_word_counts_and_panel(): void
    {
        $this->on();
        $body = $this->client()->get('/story/view/gx')->body;
        $this->assertStringContainsString('GATEBADGE &lt;tag:' . $this->chapterId(2) . '&gt;', $body);
        $this->assertStringContainsString('4,321', $body);
        $this->assertStringContainsString('8,645', $body, 'the story total carries the true counts (9 - 6 + 2 x 4321)');
        $this->assertStringContainsString('<span data-gate="story">story:gx</span>', $body);
    }

    public function test_the_reader_stops_infinite_scroll_before_a_gated_chapter(): void
    {
        $plain = $this->client()->get('/story/read/gx/1')->body;
        $this->assertStringContainsString('data-next-url="/story/fragment/gx/2"', $plain);
        $this->on();
        foreach (['/story/read/gx/1', '/story/read/gx/2', '/story/fragment/gx/2'] as $p) {
            $body = $this->client(1)->get($p)->body;
            $this->assertStringNotContainsString('data-next-url="/', $body, $p);
        }
        $first = $this->client()->get('/story/read/gx/1')->body;
        $this->assertStringContainsString('href="/story/read/gx/2"', $first, 'the ordinary next link stays');
        $this->assertStringContainsString('GATEBADGE', $first, 'the contents sheet carries the badge');
    }

    public function test_gated_teasers_stay_out_of_reading_history(): void
    {
        $this->on();
        $count = fn (): int => (int) $this->db->one('SELECT COUNT(*) c FROM reading_history WHERE user_id = 1')['c'];
        $body = $this->client(1)->get('/story/read/gx/2')->body;
        $this->assertStringNotContainsString('data-progress-url', $body);
        $this->assertSame(0, $count());
        $res = $this->post('/reader/progress/gx/2', ['para' => '1']);
        $this->assertSame(204, $res->status);
        $this->assertSame(0, $count());
        $this->client(1)->get('/story/read/gx/1');
        $this->assertSame(1, $count(), 'ordinary chapters still record');
    }

    public function test_the_free_export_takes_the_label_only_when_something_is_gated(): void
    {
        $this->on();
        $this->assertStringContainsString('GATEFREE', $this->client()->get('/story/download/gx/html')->body);
        $this->db->query("UPDATE chapters SET title = 'Plain' WHERE story_id = ?", [$this->storyId]);
        $this->assertStringNotContainsString('GATEFREE', $this->client()->get('/story/download/gx/html')->body);
    }

    public function test_a_comic_with_gated_episodes_left_never_reads_as_finished(): void
    {
        $this->on();
        $this->db->query("INSERT OR REPLACE INTO settings (key, value) VALUES ('chapter_images_on', '1')");
        \App\Features::init($this->db, []);
        $this->db->query("UPDATE stories SET comic_view = 'scroll' WHERE id = ?", [$this->storyId]);
        // The gated teasers carry no pages of their own: the free episode is every page core can count.
        $this->db->query("UPDATE chapters SET content = '![](/uploads/00000000000000a1.png)' WHERE story_id = ? AND position = 1", [$this->storyId]);
        $this->client(1)->get('/story/read/gx/1');

        $view = $this->client(1)->get('/story/view/gx')->body;
        $this->assertStringContainsString('Episode 1 · 33%', $view);
        foreach (['/', '/browse/recent'] as $path) {
            $body = $this->client(1)->get($path)->body;
            $this->assertStringContainsString('33%', $body, $path);
            $this->assertStringNotContainsString('100%', $body, $path);
        }
    }

    public function test_rounding_never_finishes_a_story(): void
    {
        $this->assertSame(99, \App\Comic::percent(999, 1000));
        $this->assertSame(100, \App\Comic::percent(1000, 1000));
        $this->assertSame(0, \App\Comic::percent(0, 0));
    }

    // ── Writing ────────────────────────────────────────────────────────

    public function test_a_chapter_gated_while_its_save_is_in_flight_keeps_its_teaser(): void
    {
        $this->on();
        $row = $this->db->one('SELECT id AS chapter_id, title, content, notes_before, notes_after, publish_at, access_hash, is_draft FROM chapters WHERE id = ?', [$this->chapterId(1)]);
        $app = new App($this->config());
        $db = $app->container->make(Database::class);
        // The gate takes the chapter after the controller's own look, just before the write reads the row.
        \App\Tests\Support\QueryTap::on($db, function (string $sql) use ($db): void {
            if (str_contains($sql, 'ch.release_cleared, s.is_draft AS story_draft')) $db->query('UPDATE chapters SET word_count = 777 WHERE story_id = ? AND position = 1', [$this->storyId]);
        });
        $c = new TestClient($app);
        $c->actingAs(1);
        $res = $c->post('/chapter/update/gx/1', ['title' => 'One', 'content' => 'Overwritten.', 'base_revision' => \App\ChapterRevision::of($row), '_token' => $c->csrfToken()]);
        $this->assertSame(302, $res->status);
        $this->assertSame('/gate/edit?v=' . rawurlencode('tag:' . $this->chapterId(1)), $res->headers['Location']);
        $this->assertSame('Some words here.', $this->db->one('SELECT content FROM chapters WHERE id = ?', [$this->chapterId(1)])['content']);
    }

    public function test_a_gated_chapter_edits_somewhere_else(): void
    {
        $this->on();
        $to = '/gate/edit?v=' . rawurlencode('tag:' . $this->chapterId(2));
        $res = $this->client(1)->get('/chapter/edit/gx/2');
        $this->assertSame(302, $res->status);
        $this->assertSame($to, $res->headers['Location']);
        $res = $this->post('/chapter/update/gx/2', ['title' => 'Early Two', 'content' => 'Overwritten.', 'base_revision' => str_repeat('a', 64)]);
        $this->assertSame(302, $res->status);
        $this->assertSame($to, $res->headers['Location']);
        $this->assertStringContainsString(self::SECOND, (string) $this->db->one('SELECT content FROM chapters WHERE id = ?', [$this->chapterId(2)])['content']);
        $this->assertSame(200, $this->client(1)->get('/chapter/edit/gx/1')->status);
    }

    public function test_editor_story_settings_and_new_chapter_entry_points(): void
    {
        $this->on();
        $editor = $this->client(1)->get('/chapter/edit/gx/1')->body;
        $this->assertStringContainsString('<span data-gate="editor"></span>', $editor);
        $this->assertSame('gx', FakeGate::$seen['editor']['slug']);
        $this->assertSame(1, FakeGate::$seen['editor']['position']);
        $this->assertSame($this->chapterId(1), FakeGate::$seen['editor']['chapterId']);
        $this->assertNotSame('', FakeGate::$seen['editor']['csrf']);
        $this->assertSame('note:' . $this->chapterId(1), FakeGate::$seen['editor']['note']);
        $this->assertStringContainsString('<span data-gate="story_settings">story:gx</span>', $this->client(1)->get('/story/edit/gx')->body);
        $res = $this->client(1)->get('/chapter/new/gx');
        $this->assertSame('/gate/new/gx', $res->headers['Location'] ?? null);
        $this->assertSame('story:gx', FakeGate::$seen['redirect_new_chapter']['value']);
        $this->assertSame(200, $this->client(1)->get('/chapter/new/gx', ['answered' => '1'])->status);
    }

    private function row(int $pos): array
    {
        return $this->db->one('SELECT * FROM chapters WHERE story_id = ? AND position = ?', [$this->storyId, $pos]);
    }

    /** A gate with its own audience for a chapter: the dialog names it and Publish never reaches everyone. */
    public function test_the_publish_dialog_shows_the_gates_audience(): void
    {
        $this->on();
        FakeGate::$audience = true;
        $body = $this->client(1)->get('/chapter/new/gx', ['answered' => '1'])->body;
        $this->assertStringContainsString('Club Members First', $body);
        $this->assertStringContainsString('name="audience" value="gate" checked', $body);
        $this->assertStringContainsString('name="audience" value="everyone"', $body);
        $this->assertMatchesRegularExpression('~data-ed-go>Choose a Date<~', $body);
        $this->assertSame(['answered' => '1'], FakeGate::$seen['audience']['query']);
        $this->assertNull(FakeGate::$seen['audience']['chapterId']);
        // A live chapter is already everyone's.
        $this->assertStringNotContainsString('name="audience"', $this->client(1)->get('/chapter/edit/gx/1')->body);
    }

    public function test_publishing_for_the_gates_audience_saves_a_draft_and_moves_on(): void
    {
        $this->on();
        FakeGate::$audience = true;
        $res = $this->answeredCreate(['title' => 'Four', 'content' => 'Held words.', 'publish_at' => '2000-01-01T00:00', 'access_password' => 'x']);
        $row = $this->row(4);
        $this->assertSame('/gate/next/' . $row['id'], $res->headers['Location'] ?? null);
        $this->assertSame([1, 0, null, null], [(int) $row['is_draft'], (int) $row['validated'], $row['publish_at'], $row['access_hash']]);
        $this->assertSame([[(int) $row['id'], true]], FakeGate::$held);

        $res = $this->post('/chapter/update/gx/4', ['title' => 'Four', 'content' => 'More held words.', 'base_revision' => \App\ChapterRevision::of(['chapter_id' => $row['id']] + $row)]);
        $this->assertSame('/gate/next/' . $row['id'], $res->headers['Location'] ?? null);
        $this->assertSame(1, (int) $this->row(4)['is_draft']);
    }

    public function test_save_draft_keeps_the_audience_and_stays_in_the_editor(): void
    {
        $this->on();
        FakeGate::$audience = true;
        $res = $this->answeredCreate(['title' => 'Four', 'content' => 'Held words.', 'draft' => '1']);
        $this->assertStringStartsWith('/chapter/edit/gx/4', $res->headers['Location'] ?? '');
        $this->assertSame([[(int) $this->row(4)['id'], true]], FakeGate::$held);
    }

    public function test_choosing_everyone_publishes_and_lets_the_gate_forget(): void
    {
        $this->on();
        FakeGate::$audience = true;
        $this->answeredCreate(['title' => 'Four', 'content' => 'Open words.', 'audience' => 'everyone']);
        $row = $this->row(4);
        $this->assertSame(0, (int) $row['is_draft']);
        $this->assertSame([[(int) $row['id'], false]], FakeGate::$held);
    }

    public function test_a_chain_asks_each_gate_for_an_audience(): void
    {
        Gate::init(['chapter_gate' => [\App\Tests\Support\SilentGate::class, FakeGate::class]]);
        FakeGate::$audience = true;
        $this->assertStringContainsString('Club Members First', $this->client(1)->get('/chapter/new/gx', ['answered' => '1'])->body);
    }

    private function chapterCount(): int
    {
        return (int) $this->db->one('SELECT COUNT(*) c FROM chapters WHERE story_id = ?', [$this->storyId])['c'];
    }

    /** A create post to the address the answered New Chapter form submits to. */
    private function answeredCreate(array $data): object
    {
        $c = $this->client(1);
        return $c->request('POST', '/chapter/create/gx', ['answered' => '1'], $data + ['_token' => $c->csrfToken()]);
    }

    public static function unansweredSaves(): array
    {
        return ['publish' => [[]], 'draft' => [['draft' => '1']]];
    }

    #[DataProvider('unansweredSaves')]
    public function test_a_create_post_that_skipped_the_new_chapter_step_keeps_the_text_and_saves_nothing(array $extra): void
    {
        $this->on();
        $res = $this->post('/chapter/create/gx', $extra + ['title' => 'Stale Tab', 'content' => 'Words from a stale tab.']);
        $this->assertSame(409, $res->status);
        $this->assertSame(3, $this->chapterCount());
        $this->assertStringContainsString('Words from a stale tab.', $res->body);
        $this->assertStringContainsString('value="Stale Tab"', $res->body);
        $this->assertStringContainsString('href="/gate/new/gx" target="_blank"', $res->body, 'the step opens beside the text');
        $this->assertSame('story:gx', FakeGate::$seen['redirect_new_chapter']['value']);
    }

    public function test_a_json_create_that_skipped_the_step_is_refused_with_its_address(): void
    {
        $this->on();
        $c = $this->client(1);
        $data = ['title' => 'N', 'content' => 'Editor words.', 'save_key' => '11111111-1111-4111-8111-111111111111', '_token' => $c->csrfToken()];
        $res = $c->post('/chapter/create/gx', $data, ['accept' => 'application/json']);
        $this->assertSame(409, $res->status);
        $body = json_decode($res->body, true);
        $this->assertSame('/gate/new/gx', $body['gate'] ?? null);
        $this->assertArrayHasKey('error', $body);
        $this->assertArrayNotHasKey('redirect', $body, 'an editor must not read this as saved');
        $this->assertSame(3, $this->chapterCount());

        $saved = $c->request('POST', '/chapter/create/gx', ['answered' => '1'], $data, ['accept' => 'application/json']);
        $this->assertSame(200, $saved->status, $saved->body);
        $this->assertSame(4, $this->chapterCount());
        $again = $c->post('/chapter/create/gx', $data, ['accept' => 'application/json']);
        $this->assertSame($saved->body, $again->body, 'a retry of a saved chapter is replayed, not questioned');
        $this->assertSame(4, $this->chapterCount());
    }

    public function test_the_answer_on_the_new_chapter_address_rides_along_to_the_save(): void
    {
        $this->on();
        $form = $this->client(1)->get('/chapter/new/gx', ['answered' => '1'])->body;
        $this->assertStringContainsString('action="/chapter/create/gx?answered=1"', $form);
        $this->assertStringContainsString('data-writer-check-url="/chapter/new/gx?answered=1"', $form);
        $refused = $this->answeredCreate(['title' => 'N', 'content' => '']);
        $this->assertStringContainsString('action="/chapter/create/gx?answered=1"', $refused->body, 'an error page keeps the answer');
        $res = $this->answeredCreate(['title' => 'N', 'content' => 'Answered words.']);
        $this->assertSame(302, $res->status);
        $this->assertSame(4, $this->chapterCount());
    }

    public function test_a_draft_story_keeps_its_answers_when_the_save_is_refused(): void
    {
        $this->on();
        $this->db->query('UPDATE stories SET is_draft = 1 WHERE id = ?', [$this->storyId]);
        $res = $this->post('/chapter/create/gx', ['story_title' => 'Renamed Draft', 'content' => 'Draft words.', 'draft' => '1']);
        $this->assertSame(409, $res->status);
        $this->assertStringContainsString('Draft words.', $res->body);
        $this->assertStringContainsString('value="Renamed Draft"', $res->body);
        $this->assertStringContainsString('href="/gate/new/gx"', $res->body);
        $this->assertSame(3, $this->chapterCount());
    }

    public function test_a_create_post_by_a_stranger_stays_not_found(): void
    {
        $this->db->query('INSERT INTO users (email, password_hash, penname, profile_slug, email_verified_at, approved_at) VALUES (?, ?, ?, ?, ?, ?)',
            ['s@example.test', password_hash('pw-123456789', PASSWORD_DEFAULT), 'stranger', 'stranger', date('c'), date('c')]);
        $uid = (int) $this->db->lastInsertId();
        $this->on();
        $c = $this->client($uid);
        $res = $c->post('/chapter/create/gx', ['title' => 'N', 'content' => 'Words.', '_token' => $c->csrfToken()]);
        $this->assertSame(404, $res->status);
        $this->assertArrayNotHasKey('redirect_new_chapter', FakeGate::$seen);
    }

    public function test_without_a_gate_the_new_chapter_form_and_save_are_unchanged(): void
    {
        $form = $this->client(1)->get('/chapter/new/gx', ['answered' => '1'])->body;
        $this->assertStringContainsString('action="/chapter/create/gx"', $form);
        $this->assertStringContainsString('data-writer-check-url="/chapter/new/gx"', $form);
        $res = $this->post('/chapter/create/gx', ['title' => 'N', 'content' => 'Plain words.']);
        $this->assertSame(302, $res->status);
        $this->assertSame(4, $this->chapterCount());
    }

    public function test_menu_account_your_stories_profile_and_queue_slots(): void
    {
        $this->on();
        $slug = (string) $this->db->one('SELECT profile_slug FROM users WHERE id = 1')['profile_slug'];
        $account = $this->client(1)->get('/account')->body;
        $this->assertStringContainsString('data-gate="menu"', $account);
        $this->assertStringContainsString('data-gate="your_stories"', $account);
        $this->assertStringContainsString('data-gate="account"', $this->client(1)->get('/account/settings')->body);
        $profile = $this->client()->get('/user/view/' . rawurlencode($slug))->body;
        $this->assertStringContainsString('<span data-gate="profile">profile:1</span>', $profile);
        $this->assertStringNotContainsString('data-gate="menu"', $profile, 'no member slot on a guest page');
        $this->db->query("UPDATE users SET role = 'admin' WHERE id = 1");
        $this->assertStringContainsString('<span data-gate="queue">queue:2</span>', $this->client(1)->get('/queue')->body);
    }

    public static function budgetPages(): array
    {
        return [['/story/view/gx', 0], ['/story/read/gx/1', 0], ['/story/read/gx/1', 1], ['/story/read/gx/2', 1],
            ['/chapter/edit/gx/1', 1], ['/story/edit/gx', 1], ['/queue', 1], ['/user/view/{me}', 0]];
    }

    #[DataProvider('budgetPages')]
    public function test_one_content_query_with_the_gate(string $path, int $uid): void
    {
        $this->db->query("UPDATE users SET role = 'admin' WHERE id = 1");
        $path = str_replace('{me}', rawurlencode((string) $this->db->one('SELECT profile_slug FROM users WHERE id = 1')['profile_slug']), $path);
        $count = function () use ($path, $uid): int {
            $c = $this->client($uid);
            $db = (new \ReflectionProperty(TestClient::class, 'app'))->getValue($c)->container->make(Database::class);
            $n = 0;
            \App\Tests\Support\QueryTap::on($db, function () use (&$n): void { $n++; });
            $this->assertSame(200, $c->get($path)->status, $path);
            \App\Tests\Support\QueryTap::off($db);
            return $n;
        };
        $plain = $count();
        $this->on();
        // Never more statements; a gated teaser drops the progress write.
        $this->assertLessThanOrEqual($plain, $count(), $path);
    }

    // ── Deleting ───────────────────────────────────────────────────────

    /** @return array{story: int, chapter: int, plain: int} one held story, one held chapter, one ordinary chapter */
    private function queued(): array
    {
        $this->db->query("UPDATE users SET role = 'admin' WHERE id = 1");
        $this->db->query('INSERT INTO stories (title, slug, summary, author_id, rating_id, validated) VALUES (?, ?, ?, 1, (SELECT id FROM ratings LIMIT 1), 0)', ['Held Tale', 'held-tale', 's.']);
        $story = (int) $this->db->lastInsertId();
        $this->db->query("INSERT INTO chapters (story_id, position, title, content, validated) VALUES (?, 1, 'Opening', 'Words.', 0)", [$story]);
        $this->db->query('UPDATE chapters SET validated = 0 WHERE story_id = ? AND position IN (1, 2)', [$this->storyId]);
        $id = fn (int $position): int => (int) $this->db->one('SELECT id FROM chapters WHERE story_id = ? AND position = ?', [$this->storyId, $position])['id'];
        return ['story' => $story, 'chapter' => $id(2), 'plain' => $id(1)];
    }

    private function validated(string $table, int $id): int
    {
        return (int) $this->db->one("SELECT validated FROM {$table} WHERE id = ?", [$id])['validated'];
    }

    public function test_the_queue_sends_a_held_story_or_chapter_to_its_review_screen(): void
    {
        $ids = $this->queued();
        $this->on();
        foreach ([['stories', 'story', $ids['story'], 's'], ['chapters', 'chapter', $ids['chapter'], 'c']] as [$table, $kind, $id, $prefix]) {
            $page = $this->client(1)->get('/queue', ['tab' => $table, 'item' => (string) $id])->body;
            $this->assertMatchesRegularExpression('#<a class="btn btn-primary queue-review" href="/gate/review/' . $prefix . $id . '" data-queue-approve>#', $page, $kind);
            $this->assertStringNotContainsString("action=\"/queue/{$kind}/{$id}/approve\"", $page);
            $this->assertStringContainsString("action=\"/queue/{$kind}/{$id}/remove\"", $page);

            $response = $this->post("/queue/{$kind}/{$id}/approve");
            $this->assertSame("/gate/review/{$prefix}{$id}", $response->headers['Location'] ?? null);
            $this->assertSame(0, $this->validated($table, $id), "{$kind} was approved from the queue");
        }
    }

    public function test_an_ordinary_chapter_and_a_reviewed_one_are_approved_as_before(): void
    {
        $ids = $this->queued();
        $this->on();
        $page = $this->client(1)->get('/queue', ['tab' => 'chapters', 'item' => (string) $ids['plain']])->body;
        $this->assertStringContainsString("action=\"/queue/chapter/{$ids['plain']}/approve\"", $page);
        $this->post("/queue/chapter/{$ids['plain']}/approve");
        $this->assertSame(1, $this->validated('chapters', $ids['plain']));

        FakeGate::$reviewed = true;
        $this->post("/queue/story/{$ids['story']}/approve");
        $this->assertSame(1, $this->validated('stories', $ids['story']));
        $this->post("/queue/chapter/{$ids['chapter']}/approve");
        $this->assertSame(1, $this->validated('chapters', $ids['chapter']));
    }

    public function test_a_scheduled_release_the_installation_holds_is_not_reported_as_released(): void
    {
        $held = $this->chapterId(2);
        $sent = $this->chapterId(3);
        $this->db->query("UPDATE chapters SET validated = 0, publish_at = '2000-01-01T00:00:00Z', release_cleared = 1 WHERE id IN (?, ?)", [$held, $sent]);
        // An installation's own database rule may put a released chapter back on hold.
        $this->db->query("CREATE TRIGGER hold_one AFTER UPDATE OF validated ON chapters WHEN NEW.validated = 1 AND NEW.id = {$held}
                          BEGIN UPDATE chapters SET validated = 0 WHERE id = NEW.id; END");
        $released = (new AuthoringRepository($this->db))->releaseDue();
        $this->assertCount(1, $released, 'only the live chapter is announced');
        $this->assertSame(0, $this->validated('chapters', $held));
        $this->assertSame(1, $this->validated('chapters', $sent));
    }

    public function test_a_held_item_can_still_be_removed(): void
    {
        $ids = $this->queued();
        $this->on();
        $this->post("/queue/chapter/{$ids['chapter']}/remove", ['confirmed' => '1']);
        $this->assertNull($this->db->one('SELECT id FROM chapters WHERE id = ?', [$ids['chapter']]));
    }

    public function test_the_queue_names_pictures_instead_of_printing_their_markdown(): void
    {
        $ids = $this->queued();
        $picture = '![A red door](/uploads/0123456789abcdef.png)';
        $cut = str_repeat('x', 560) . ' ![Cut off](/uploads/0123456789abcdef0123456789abcdef.png)';
        $this->db->query('UPDATE chapters SET content = ? WHERE id = ?', ["Before. {$picture} ![](/uploads/a.png) After.", $ids['plain']]);
        $this->db->query('UPDATE chapters SET content = ? WHERE id = ?', [$cut, $ids['chapter']]);
        $this->db->query('UPDATE chapters SET content = ? WHERE story_id = ?', [$picture, $ids['story']]);

        $page = $this->client(1)->get('/queue', ['tab' => 'chapters', 'item' => (string) $ids['plain']])->body;
        $this->assertStringContainsString('Before. [Picture: A red door] [Picture] After.', $page);
        $page = $this->client(1)->get('/queue', ['tab' => 'chapters', 'item' => (string) $ids['chapter']])->body;
        $this->assertStringContainsString('[Picture: Cut off]', $page);
        $this->assertStringNotContainsString('](/upl', $page);
        $page = $this->client(1)->get('/queue', ['tab' => 'stories', 'item' => (string) $ids['story']])->body;
        $this->assertStringContainsString('[Picture: A red door]', $page);
        $this->assertStringNotContainsString('![', $page);
    }

    /** A gate that holds changes for review must know who made a cover or rating change. */
    public function test_cover_and_rating_writes_tell_the_gate_who_made_them(): void
    {
        $this->on();
        $this->db->query("UPDATE users SET role = 'admin', is_admin = 1 WHERE id = 1");
        $rating = (int) $this->db->one('SELECT rating_id FROM stories WHERE id = ?', [$this->storyId])['rating_id'];
        (new AuthoringRepository($this->db))->updateStory('gx', 1, 'Gated Fixture', 's.', '', $rating, [], false, false, 'en');
        $this->assertSame([1], FakeGate::$writers, 'story settings');

        @mkdir(sys_get_temp_dir() . '/kiption-gate-upl');
        $file = tempnam(sys_get_temp_dir(), 'png') . '.png';
        file_put_contents($file, (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
        // The default mover refuses a file that did not arrive over HTTP.
        $app = new App($this->config());
        $app->container->instance(\Kip\Storage::class, new \Kip\Storage(sys_get_temp_dir() . '/kiption-gate-upl', 2097152, ['png'],
            mover: fn(string $from, string $to): bool => copy($from, $to)));
        $uploader = (new TestClient($app))->actingAs(1);
        $res = $uploader->postWithFile('/story/cover/gx', [], 'cover',
            ['name' => 'c.png', 'type' => 'image/png', 'tmp_name' => $file, 'error' => UPLOAD_ERR_OK, 'size' => filesize($file)]);
        $this->assertSame(302, $res->status, $res->body);
        $this->assertSame([1, 1], FakeGate::$writers, 'cover upload');

        $other = (int) $this->db->one('SELECT id FROM ratings WHERE id <> ? LIMIT 1', [$rating])['id'];
        $this->assertSame(302, $this->post('/ratings/delete/' . $rating, ['move_to' => (string) $other])->status);
        $this->assertSame([1, 1, 1], FakeGate::$writers, 'rating removal moves stories');

        $this->db->query("INSERT INTO takedown_requests (path, url, refs, complainant_name, email, signature, statement, status, created_at)
            VALUES ('/uploads/0123456789abcdef.png', 'u', ?, 'n', 'e@example.test', 's', 't', 'suspended', '2026-01-01')",
            [json_encode([['cover', $this->storyId]])]);
        $this->db->query('UPDATE stories SET cover_path = NULL WHERE id = ?', [$this->storyId]);
        $take = new \App\Features\Takedown\ImageTakedown($this->db, sys_get_temp_dir(), sys_get_temp_dir() . '/kiption-gate-quarantine');
        $this->assertTrue($take->restore((int) $this->db->lastInsertId(), 1));
        $this->assertSame([1, 1, 1, 1], FakeGate::$writers, 'takedown restore');
    }

    public function test_choosing_a_pen_name_is_written_as_the_writer(): void
    {
        $this->on();
        $this->db->query("INSERT INTO pseuds (user_id, name, description, created_at) VALUES (1, 'Night Owl', '', '2026-01-01')");
        $pseud = (int) $this->db->lastInsertId();
        // Stands for an installation's rule that reads who is writing.
        $this->db->query('CREATE TEMP TABLE writing (x)');
        $this->db->query("CREATE TEMP TRIGGER writer_known BEFORE UPDATE ON stories WHEN NOT EXISTS (SELECT 1 FROM writing)
                          BEGIN SELECT RAISE(ABORT, 'no writer'); END");
        FakeGate::$around = fn (Database $db, bool $on) => $db->query($on ? 'INSERT INTO writing VALUES (1)' : 'DELETE FROM writing');
        $rating = (int) $this->db->one('SELECT rating_id FROM stories WHERE id = ?', [$this->storyId])['rating_id'];
        (new AuthoringRepository($this->db))->updateStory('gx', 1, 'Gated Fixture', 's.', '', $rating, [], false, false, 'en', postAs: $pseud);
        $this->assertSame($pseud, (int) $this->db->one('SELECT pseud_id FROM stories WHERE id = ?', [$this->storyId])['pseud_id']);
    }

    public function test_delete_hooks_run_for_chapters_stories_and_accounts(): void
    {
        $this->on();
        $repo = new AuthoringRepository($this->db);
        [$one, $two, $three] = [$this->chapterId(1), $this->chapterId(2), $this->chapterId(3)];
        $repo->deleteChapter('gx', 3, 1);
        $this->db->query('UPDATE chapters SET validated = 0 WHERE id = ?', [$two]); // only a queued chapter can be rejected
        $repo->removeChapter($two);
        $repo->deleteStory('gx', 1);
        $this->db->query('UPDATE stories SET deleted_at = NULL, validated = 0 WHERE id = ?', [$this->storyId]);
        $repo->removeStory($this->storyId);
        $this->assertSame([['chapter', $three], ['chapter', $two], ['story', $this->storyId], ['story', $this->storyId]], FakeGate::$deleted);
    }

    public function test_delete_hooks_run_on_account_removal_and_report_takedown(): void
    {
        $this->on();
        $this->db->query("UPDATE users SET role = 'admin', is_admin = 1 WHERE id = 1");
        $uid = [];
        foreach (['leaver', 'removed'] as $name) {
            $this->db->query('INSERT INTO users (email, password_hash, penname, profile_slug, email_verified_at, approved_at) VALUES (?, ?, ?, ?, ?, ?)',
                [$name . '@example.test', password_hash('pw-123456789', PASSWORD_DEFAULT), $name, $name, date('c'), date('c')]);
            $uid[$name] = (int) $this->db->lastInsertId();
        }
        $this->db->query('INSERT INTO reports (reporter_id, story_id, reason) VALUES (?, ?, ?)', [$uid['leaver'], $this->storyId, 'Spam']);
        $report = (int) $this->db->lastInsertId();
        $c = $this->client($uid['leaver']);
        $fixture = 'pw-123456789';
        $c->post('/account/destroy', ['stories' => 'keep', 'current_password' => $fixture, '_token' => $c->csrfToken()]);
        $this->assertSame(302, $this->post('/adminmembers/destroy/' . $uid['removed'], ['stories' => 'remove'])->status);
        $this->assertSame(302, $this->post('/report/takedown/' . $report, ['reason' => 'x'])->status);
        $this->assertSame([['account', $uid['leaver']], ['account', $uid['removed']], ['story', $this->storyId]], FakeGate::$deleted);
    }

    public function test_a_refusing_gate_keeps_everything(): void
    {
        $this->on();
        FakeGate::$refuseDelete = true;
        $this->db->query('UPDATE chapters SET validated = 0 WHERE id = ?', [$this->chapterId(2)]);
        $repo = new AuthoringRepository($this->db);
        foreach ([fn () => $repo->deleteChapter('gx', 3, 1), fn () => $repo->removeChapter($this->chapterId(2)), fn () => $repo->deleteStory('gx', 1),
            function () use ($repo): void {
                $this->db->query('UPDATE stories SET validated = 0 WHERE id = ?', [$this->storyId]);
                $repo->removeStory($this->storyId);
            }] as $delete) {
            try {
                $delete();
                $this->fail('the refusal must surface');
            } catch (\RuntimeException $e) {
                $this->assertSame('gate refuses this delete', $e->getMessage());
            }
        }
        $this->assertSame(3, (int) $this->db->one('SELECT COUNT(*) c FROM chapters WHERE story_id = ?', [$this->storyId])['c']);
        $this->assertNull($this->db->one('SELECT deleted_at FROM stories WHERE id = ?', [$this->storyId])['deleted_at']);
    }
}
