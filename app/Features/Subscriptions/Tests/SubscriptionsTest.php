<?php // app/Features/Subscriptions/Tests/SubscriptionsTest.php
namespace App\Features\Subscriptions\Tests;
use PHPUnit\Framework\Attributes\Medium;
use Kip\App;
use Kip\Database;
use Kip\Http\Request;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

#[Medium]
final class SubscriptionsTest extends TestCase
{
    private const STORY = 'the-rabbit-hole';
    private const SERIES = 'down-the-rabbit-hole';

    private string $path = '';
    private Database $db;
    private string $mailLog = '';
    private int $member = 0;

    protected function setUp(): void
    {
        $this->path = \App\Tests\Support\SchemaTemplate::seededPath('kiption-subs-');
        $this->mailLog = tempnam(sys_get_temp_dir(), 'kiption-subs-mail-') . '.log';
        touch($this->mailLog);
        $this->db = new Database('sqlite:' . $this->path);
        $this->member = $this->newMember('sub@e.test', 'subscriberone');
    }

    protected function tearDown(): void
    {
        @unlink($this->path); @unlink($this->path . '-wal'); @unlink($this->path . '-shm');
        @unlink($this->mailLog);
    }

    private function newMember(string $email, string $penname): int
    {
        $this->db->query('INSERT INTO users (email, password_hash, penname, profile_slug, email_verified_at, approved_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$email, \App\Tests\Support\Hashes::of('password123'), $penname, $penname, date('c'), date('c')]);
        return (int) $this->db->lastInsertId();
    }

    private function config(): array
    {
        return [
            'app_dir' => dirname(__DIR__, 4) . '/app',
            'env' => 'prod',
            'views' => dirname(__DIR__, 4) . '/app/views',
            'db' => ['dsn' => 'sqlite:' . $this->path],
            'log_db' => ['dsn' => 'sqlite::memory:'],
            'mail' => ['transport' => 'log', 'log_path' => $this->mailLog, 'from' => 'noreply@localhost'],
            'static_cache' => ['enabled' => true, 'dir' => sys_get_temp_dir() . '/kiption-subs-cache-' . md5($this->path)],
            'site_name' => 'Kiption', 'base_url' => 'https://archive.example',
        ];
    }

    private function app(): App
    {
        $app = new App($this->config());
        // Story and series pages autowire Storage, which needs the upload root
        $app->container->instance(\Kip\Storage::class, new \Kip\Storage(sys_get_temp_dir() . '/kiption-subs-up-' . md5($this->path)));
        return $app;
    }

    private function client(int $as): TestClient
    {
        return (new TestClient($this->app()))->actingAs($as);
    }

    private function page(string $path, int $as = 0): string
    {
        if ($as !== 0) return $this->client($as)->get($path)->body;
        return $this->app()->handle(new Request('GET', $path, [], [], []))->body;
    }

    private function id(string $table, string $slug): int
    {
        return (int) $this->db->one("SELECT id FROM {$table} WHERE slug = ?", [$slug])['id'];
    }

    private function total(string $sql, array $binds = []): int
    {
        return (int) $this->db->one($sql, $binds)['c'];
    }

    private function notices(int $user, string $kind = 'update'): int
    {
        return $this->total('SELECT COUNT(*) c FROM notifications WHERE user_id = ? AND kind = ?', [$user, $kind]);
    }

    private function publishChapter(): void
    {
        $this->client(1)->postWithToken('/chapter/create/' . self::STORY,
            ['title' => 'Again', 'content' => 'Back down once more.', 'notes_before' => '', 'notes_after' => '']);
    }

    private function liveStory(string $slug, string $title): void
    {
        $this->db->query('INSERT INTO stories (title, slug, summary, author_id, rating_id, validated)
            VALUES (?, ?, ?, 1, (SELECT MIN(id) FROM ratings), 1)', [$title, $slug, 'S']);
        $this->db->query('INSERT INTO chapters (story_id, position, title, content, word_count, validated) VALUES (?, 1, ?, ?, 1, 1)',
            [(int) $this->db->lastInsertId(), 'One', 'x']);
    }

    public function test_story_and_series_subscribe_toggle(): void
    {
        $this->assertStringContainsString('/subscriptions/story/' . self::STORY, $this->page('/story/view/' . self::STORY, $this->member));
        $this->client($this->member)->postWithToken('/subscriptions/story/' . self::STORY);
        $this->client($this->member)->postWithToken('/subscriptions/series/' . self::SERIES);
        $this->assertSame(2, $this->total('SELECT COUNT(*) c FROM subscriptions WHERE user_id = ?', [$this->member]));
        $this->assertStringContainsString('Unsubscribe', $this->page('/story/view/' . self::STORY, $this->member));
        $this->assertStringContainsString('Unsubscribe', $this->page('/series/view/' . self::SERIES, $this->member));
        $index = $this->page('/subscriptions', $this->member);
        $this->assertStringContainsString('The Rabbit Hole', $index);
        $this->assertStringContainsString('Down the Rabbit Hole', $index);
        $this->client($this->member)->postWithToken('/subscriptions/story/' . self::STORY);
        $this->client($this->member)->postWithToken('/subscriptions/series/' . self::SERIES);
        $this->assertSame(0, $this->total('SELECT COUNT(*) c FROM subscriptions'));
    }

    public function test_guests_get_a_login_link_and_never_a_members_state(): void
    {
        $this->client($this->member)->postWithToken('/subscriptions/story/' . self::STORY);
        foreach (['/story/view/' . self::STORY, '/series/view/' . self::SERIES] as $path) {
            $body = $this->page($path);
            $this->assertStringNotContainsString('Unsubscribe', $body);
            $this->assertStringNotContainsString('/subscriptions/', $body);
            $this->assertStringContainsString('Subscribe', $body);
        }
    }

    public function test_hidden_unknown_and_own_works_are_refused(): void
    {
        $this->assertSame(404, $this->client($this->member)->postWithToken('/subscriptions/story/nope')->status);
        $this->assertSame(404, $this->client($this->member)->postWithToken('/subscriptions/series/nope')->status);
        $this->liveStory('hidden-one', 'Hidden One');
        $this->db->query("UPDATE stories SET validated = 0 WHERE slug = 'hidden-one'");
        $this->assertSame(404, $this->client($this->member)->postWithToken('/subscriptions/story/hidden-one')->status);
        $this->client(1)->postWithToken('/subscriptions/story/' . self::STORY);
        $this->assertSame(0, $this->total('SELECT COUNT(*) c FROM subscriptions'));
    }

    public function test_only_the_owner_changes_or_removes_a_subscription(): void
    {
        $this->client($this->member)->postWithToken('/subscriptions/story/' . self::STORY);
        $id = (int) $this->db->one('SELECT id FROM subscriptions')['id'];
        $other = $this->newMember('other@e.test', 'otherperson');
        $this->assertSame(404, $this->client($other)->postWithToken('/subscriptions/mode/' . $id)->status);
        $this->assertSame(404, $this->client($other)->postWithToken('/subscriptions/stop/' . $id)->status);
        $this->assertStringNotContainsString('The Rabbit Hole', $this->page('/subscriptions', $other));
        foreach (['email', 'digest', 'site'] as $mode) {
            $this->client($this->member)->postWithToken('/subscriptions/mode/' . $id);
            $this->assertSame($mode, $this->db->one('SELECT notify_mode m FROM subscriptions')['m']);
        }
        $this->client($this->member)->postWithToken('/subscriptions/stop/' . $id);
        $this->assertSame(0, $this->total('SELECT COUNT(*) c FROM subscriptions'));
    }

    public function test_new_chapter_notifies_each_audience_member_once(): void
    {
        $this->client($this->member)->postWithToken('/subscriptions/story/' . self::STORY);
        $this->client($this->member)->postWithToken('/subscriptions/series/' . self::SERIES);
        $this->client($this->member)->postWithToken('/follow/author/1');
        $series = $this->newMember('series@e.test', 'seriesfan');
        $this->client($series)->postWithToken('/subscriptions/series/' . self::SERIES);
        $this->db->query('DELETE FROM notifications');
        $this->publishChapter();
        $this->assertSame(1, $this->notices($this->member));
        $this->assertSame(1, $this->notices($series));
        $this->assertSame('', (string) file_get_contents($this->mailLog));
    }

    public function test_email_mode_mails_the_subscriber(): void
    {
        $this->client($this->member)->postWithToken('/subscriptions/story/' . self::STORY);
        $this->client($this->member)->postWithToken('/subscriptions/mode/' . (int) $this->db->one('SELECT id FROM subscriptions')['id']);
        $this->publishChapter();
        $mail = (string) file_get_contents($this->mailLog);
        $this->assertStringContainsString('sub@e.test', $mail);
        $this->assertStringContainsString('/story/read/' . self::STORY . '/', $mail);
    }

    public function test_a_work_joining_a_series_notifies_its_subscribers_once(): void
    {
        $this->client($this->member)->postWithToken('/subscriptions/series/' . self::SERIES);
        $this->client($this->member)->postWithToken('/subscriptions/mode/' . (int) $this->db->one('SELECT id FROM subscriptions')['id']);
        $this->liveStory('second-fall', 'Second Fall');
        $this->client(1)->postWithToken('/series/add/' . self::SERIES, ['story_slug' => 'second-fall']);
        $this->assertSame(1, $this->notices($this->member, 'series_work'));
        $this->assertStringContainsString('/story/view/second-fall', (string) file_get_contents($this->mailLog));
        $this->assertStringContainsString('Second Fall', $this->page('/notifications', $this->member));
        $this->client(1)->postWithToken('/series/remove/' . self::SERIES . '/second-fall');
        $this->client(1)->postWithToken('/series/add/' . self::SERIES, ['story_slug' => 'second-fall']);
        $this->assertSame(1, $this->notices($this->member, 'series_work'));
    }

    public function test_a_pending_work_notifies_only_once_confirmed(): void
    {
        $this->client($this->member)->postWithToken('/subscriptions/series/' . self::SERIES);
        $this->db->query("UPDATE series SET membership = 'moderated' WHERE slug = ?", [self::SERIES]);
        $writer = $this->newMember('writer@e.test', 'otherwriter');
        $this->liveStory('pending-fall', 'Pending Fall');
        $this->db->query("UPDATE stories SET author_id = ? WHERE slug = 'pending-fall'", [$writer]);
        $this->client($writer)->postWithToken('/series/add/' . self::SERIES, ['story_slug' => 'pending-fall']);
        $this->assertSame(0, $this->notices($this->member, 'series_work'));
        $item = (int) $this->db->one('SELECT id FROM series_items WHERE confirmed = 0')['id'];
        $this->client(1)->postWithToken('/series/confirm/' . self::SERIES . '/' . $item);
        $this->assertSame(1, $this->notices($this->member, 'series_work'));
    }

    public function test_digest_reaches_a_subscriber_with_no_saved_preferences(): void
    {
        $this->client($this->member)->postWithToken('/subscriptions/series/' . self::SERIES);
        $id = (int) $this->db->one('SELECT id FROM subscriptions')['id'];
        $this->client($this->member)->postWithToken('/subscriptions/mode/' . $id);
        $this->client($this->member)->postWithToken('/subscriptions/mode/' . $id); // digest
        $this->db->query('DELETE FROM user_prefs WHERE user_id = ?', [$this->member]);
        $this->liveStory('second-fall', 'Second Fall');
        $this->client(1)->postWithToken('/series/add/' . self::SERIES, ['story_slug' => 'second-fall']);
        $this->assertSame('', (string) file_get_contents($this->mailLog));
        $app = new App($this->config());
        $digest = new \App\Digest($this->db, $app->container->make(\App\MailGuard::class), 'https://archive.example');
        $this->assertSame(1, $digest->send());
        $this->assertStringContainsString('New work in a series: Second Fall', (string) file_get_contents($this->mailLog));
        $this->assertSame(0, $digest->send());
    }

    public function test_deleting_the_account_or_the_work_removes_subscriptions(): void
    {
        $this->client($this->member)->postWithToken('/subscriptions/story/' . self::STORY);
        $this->client($this->member)->postWithToken('/subscriptions/series/' . self::SERIES);
        $this->db->query('DELETE FROM series WHERE slug = ?', [self::SERIES]);
        $this->assertSame(1, $this->total('SELECT COUNT(*) c FROM subscriptions'));
        $this->db->query('DELETE FROM users WHERE id = ?', [$this->member]);
        $this->assertSame(0, $this->total('SELECT COUNT(*) c FROM subscriptions'));
    }

    public function test_member_pages_stay_inside_the_one_query_budget(): void
    {
        $this->client($this->member)->postWithToken('/subscriptions/story/' . self::STORY);
        foreach (['/subscriptions', '/favorites'] as $path) {
            $app = $this->app();
            $client = (new TestClient($app))->actingAs($this->member);
            $queries = [];
            $db = $app->container->make(Database::class);
            \App\Tests\Support\QueryTap::on($db, function (string $sql = '') use (&$queries): void { $queries[] = $sql; });
            $this->assertSame(200, $client->get($path)->status);
            \App\Tests\Support\QueryTap::off($db);
            $content = array_filter($queries, static fn (string $q): bool => !str_contains($q, 'password_hash FROM users'));
            $this->assertLessThanOrEqual(1, count($content), $path . ":\n" . implode("\n", $content));
        }
    }

    private function favoriteId(int $user): int
    {
        return (int) $this->db->one('SELECT id FROM favorites WHERE user_id = ? ORDER BY id DESC LIMIT 1', [$user])['id'];
    }

    public function test_a_favorite_note_shows_on_the_shelf_and_the_public_profile(): void
    {
        $this->client($this->member)->postWithToken('/favorites/toggle/' . self::STORY);
        $id = $this->favoriteId($this->member);
        $this->assertSame(302, $this->client($this->member)->postWithToken('/favorites/note/' . $id, ['note' => '  Read the <b>tea</b> party.  '])->status);
        $shelf = $this->page('/favorites', $this->member);
        $this->assertStringContainsString('Read the &lt;b&gt;tea&lt;/b&gt; party.', $shelf);
        $slug = (string) $this->db->one('SELECT profile_slug FROM users WHERE id = ?', [$this->member])['profile_slug'];
        foreach (['/user/view/' . $slug, '/user/favorites/' . $slug] as $path) {
            $r = $this->app()->handle(new Request('GET', $path, [], [], []));
            if ($r->status === 301) continue; // an unpaged tab forwards to the profile
            $this->assertStringContainsString('Read the &lt;b&gt;tea&lt;/b&gt; party.', $r->body, $path);
        }
        $this->assertSame(404, $this->client(1)->postWithToken('/favorites/note/' . $id, ['note' => 'mine now'])->status);
    }

    public function test_a_series_favorite_is_listed_with_its_note(): void
    {
        $this->db->query('INSERT INTO favorites (user_id, series_id) VALUES (?, ?)', [$this->member, $this->id('series', self::SERIES)]);
        $this->client($this->member)->postWithToken('/favorites/note/' . $this->favoriteId($this->member), ['note' => 'Whole arc']);
        $shelf = $this->page('/favorites', $this->member);
        $this->assertStringContainsString('/series/view/' . self::SERIES, $shelf);
        $this->assertStringContainsString('Whole arc', $shelf);
    }

    public function test_a_blocked_word_is_refused_in_a_note(): void
    {
        $this->client($this->member)->postWithToken('/favorites/toggle/' . self::STORY);
        $this->db->query("INSERT INTO word_filter (word) VALUES ('zzbadword')");
        \App\Features\Wordfilter\WordFilter::forget();
        $r = $this->client($this->member)->postWithToken('/favorites/note/' . $this->favoriteId($this->member), ['note' => 'zzbadword']);
        $this->assertSame(422, $r->status);
        $this->assertSame('', (string) $this->db->one('SELECT note FROM favorites')['note']);
    }

    public function test_a_private_list_holds_a_series(): void
    {
        $this->client($this->member)->postWithToken('/lists/create', ['title' => 'Saved Arcs']);
        $this->assertSame(302, $this->client($this->member)->postWithToken('/lists/series/saved-arcs',
            ['series_slug' => self::SERIES, 'note' => 'for later'])->status);
        $this->assertSame(422, $this->client($this->member)->postWithToken('/lists/series/saved-arcs', ['series_slug' => self::SERIES])->status);
        $this->assertSame(422, $this->client($this->member)->postWithToken('/lists/series/saved-arcs', ['series_slug' => 'nope'])->status);
        $this->assertSame(404, $this->client(1)->postWithToken('/lists/series/saved-arcs', ['series_slug' => self::SERIES])->status);
        foreach (['/lists/view/saved-arcs', '/lists/edit/saved-arcs'] as $path) {
            $body = $this->page($path, $this->member);
            $this->assertStringContainsString('/series/view/' . self::SERIES, $body, $path);
            $this->assertStringContainsString('for later', $body, $path);
        }
        $this->assertSame(1, (new \App\Repositories\ListsRepository($this->db))->indexFor($this->member)[0]['item_count']);
        $guest = $this->app()->handle(new Request('GET', '/lists/view/saved-arcs', [], [], []));
        $this->assertSame(404, $guest->status);
        $this->assertSame(404, $this->client(1)->postWithToken('/lists/unseries/saved-arcs/' . self::SERIES)->status);
        $this->assertSame(302, $this->client($this->member)->postWithToken('/lists/unseries/saved-arcs/' . self::SERIES)->status);
        $this->assertSame(0, $this->total('SELECT COUNT(*) c FROM reading_list_series'));
    }

    public function test_renaming_a_series_drops_the_cached_public_lists_that_name_it(): void
    {
        $this->client($this->member)->postWithToken('/lists/create', ['title' => 'Saved Arcs', 'is_public' => '1']);
        $this->client($this->member)->postWithToken('/lists/create', ['title' => 'Other Shelf', 'is_public' => '1']);
        $this->client($this->member)->postWithToken('/lists/series/saved-arcs', ['series_slug' => self::SERIES]);
        $dir = $this->config()['static_cache']['dir'] . '/lists/view/';
        foreach (['saved-arcs', 'other-shelf'] as $list) {
            @mkdir($dir . $list, 0775, true);
            file_put_contents($dir . $list . '/index.html', 'cached');
        }
        $owner = (int) $this->db->one('SELECT owner_id FROM series WHERE slug = ?', [self::SERIES])['owner_id'];
        $this->assertSame(302, $this->client($owner)->postWithToken('/series/update/' . self::SERIES,
            ['title' => 'Renamed Arc', 'summary' => '', 'membership' => 'closed'])->status);
        $this->assertFileDoesNotExist($dir . 'saved-arcs/index.html');
        $this->assertFileExists($dir . 'other-shelf/index.html');
    }

    private function emailMode(): void
    {
        $this->client($this->member)->postWithToken('/subscriptions/mode/' . (int) $this->db->one('SELECT MAX(id) id FROM subscriptions')['id']);
    }

    private function penName(int $user, string $name): int
    {
        $this->db->query('INSERT INTO pseuds (user_id, name, description, created_at) VALUES (?, ?, \'\', ?)', [$user, $name, date('c')]);
        return (int) $this->db->lastInsertId();
    }

    public function test_followers_and_subscribers_hear_about_a_work_under_a_pen_name(): void
    {
        $this->db->query('UPDATE stories SET pseud_id = ? WHERE slug = ?', [$this->penName(1, 'Night Owl'), self::STORY]);
        $this->client($this->member)->postWithToken('/follow/author/1');
        $reader = $this->newMember('work@e.test', 'workreader');
        $this->client($reader)->postWithToken('/subscriptions/story/' . self::STORY);
        $this->db->query('DELETE FROM notifications');
        $this->publishChapter();
        $this->assertSame(1, $this->notices($this->member));
        $this->assertSame(1, $this->notices($reader));
    }

    public function test_a_moved_work_is_announced_to_nobody(): void
    {
        $this->client($this->member)->postWithToken('/subscriptions/series/' . self::SERIES);
        $this->emailMode();
        $this->client($this->member)->postWithToken('/follow/author/1');
        $this->liveStory('second-fall', 'Second Fall');
        \App\Moves::story($this->db, 'second-fall', 'https://elsewhere.example');
        $this->client(1)->postWithToken('/series/add/' . self::SERIES, ['story_slug' => 'second-fall']);
        $app = new App($this->config());
        (new \App\PublishFanout($this->db, $app->container->make(\App\MailGuard::class), 'https://archive.example'))->publish('second-fall');
        $this->assertSame(0, $this->total('SELECT COUNT(*) c FROM notifications WHERE user_id = ?', [$this->member]));
        $this->assertSame('', (string) file_get_contents($this->mailLog));
    }

    public function test_a_series_subscription_follows_a_moved_work_to_its_new_address(): void
    {
        $this->client($this->member)->postWithToken('/subscriptions/story/' . self::STORY);
        $this->client($this->member)->postWithToken('/subscriptions/series/' . self::SERIES);
        \App\Moves::story($this->db, self::STORY, 'https://elsewhere.example');
        $request = new Request('GET', '/story/view/' . self::STORY, [], [], []);
        \App\Features::init($this->db, [], \App\Moves::keys($request->path));
        $r = \App\Moves::response($request, \App\Features::move());
        \App\Features::reset();
        $this->assertSame(301, $r->status);
        $this->assertSame('https://elsewhere.example/story/view/' . self::STORY, $r->headers['Location']);
        $this->assertStringContainsString('/series/view/' . self::SERIES, $this->page('/subscriptions', $this->member));
        $id = (int) $this->db->one('SELECT id FROM subscriptions WHERE story_id IS NOT NULL')['id'];
        $this->assertSame(302, $this->client($this->member)->postWithToken('/subscriptions/stop/' . $id)->status);
    }

    public function test_a_hidden_work_is_not_named_by_a_saved_series_notice(): void
    {
        $this->client($this->member)->postWithToken('/subscriptions/series/' . self::SERIES);
        $this->emailMode();
        $this->emailMode(); // digest
        $this->liveStory('second-fall', 'Second Fall');
        $this->client(1)->postWithToken('/series/add/' . self::SERIES, ['story_slug' => 'second-fall']);
        $this->db->query("UPDATE stories SET validated = 0 WHERE slug = 'second-fall'");
        $this->assertStringNotContainsString('Second Fall', $this->page('/notifications', $this->member));
        $app = new App($this->config());
        (new \App\Digest($this->db, $app->container->make(\App\MailGuard::class), 'https://archive.example'))->send();
        $this->assertStringNotContainsString('Second Fall', (string) file_get_contents($this->mailLog));
    }

}
