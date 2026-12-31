<?php // tests/PseudTest.php
namespace App\Tests;

use App\Repositories\PseudRepository;
use App\Tests\Support\{AppLayout, SchemaTemplate};
use Kip\App;
use Kip\Database;
use Kip\Migrations\Migrator;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/** Several pen names per account: who may use them and where they show. */
final class PseudTest extends TestCase
{
    private string $dbPath;
    private Database $db;
    private int $author;

    protected function setUp(): void
    {
        $this->dbPath = SchemaTemplate::seededPath('kiption-pseud-');
        $this->db = new Database('sqlite:' . $this->dbPath);
        (new Migrator($this->db, AppLayout::migrations()))->migrate();
        $this->author = (int) $this->db->one("SELECT id FROM users WHERE penname = 'Demo Author'")['id'];
    }

    protected function tearDown(): void
    {
        unset($this->db);
        @unlink($this->dbPath);
    }

    private function client(int $as = 0): TestClient
    {
        $app = new App([
            'app_dir' => dirname(__DIR__) . '/app', 'env' => 'prod', 'views' => dirname(__DIR__) . '/app/views',
            'db' => ['dsn' => 'sqlite:' . $this->dbPath], 'log_db' => ['dsn' => 'sqlite::memory:'],
            'mail' => ['transport' => 'log', 'log_path' => sys_get_temp_dir() . '/kiption-pseud-mail.log', 'from' => 'noreply@localhost'],
            'uploads' => ['dir' => sys_get_temp_dir() . '/kiption-pseud-upl'],
            'site_name' => 'Kiption', 'base_url' => 'https://archive.example',
        ]);
        $client = new TestClient($app);
        return $as === 0 ? $client : $client->actingAs($as);
    }

    private function pseud(int $user, string $name): int
    {
        self::assertTrue((new PseudRepository($this->db))->add($user, $name, ''));
        return (int) $this->db->one('SELECT id FROM pseuds WHERE user_id = ? AND name = ?', [$user, $name])['id'];
    }

    private function story(): array
    {
        return $this->db->one("SELECT id, author_id, pseud_id FROM stories WHERE slug = 'the-rabbit-hole'");
    }

    public function testAMemberAddsEditsAndDeletesAPenName(): void
    {
        $client = $this->client($this->author);
        self::assertSame(302, $client->postWithToken('/account/pseud', ['name' => 'Night Owl', 'description' => 'Late things.'])->status);
        $id = (int) $this->db->one('SELECT id FROM pseuds WHERE user_id = ?', [$this->author])['id'];
        self::assertStringContainsString('Night Owl', $client->get('/account/settings')->body);

        self::assertSame(302, $client->postWithToken("/account/pseudsave/{$id}", ['name' => 'Day Owl', 'description' => ''])->status);
        self::assertSame('Day Owl', $this->db->one('SELECT name FROM pseuds WHERE id = ?', [$id])['name']);

        self::assertSame(302, $client->postWithToken("/account/pseuddelete/{$id}", [])->status);
        self::assertNull($this->db->one('SELECT 1 AS x FROM pseuds WHERE id = ?', [$id]));
    }

    public function testARefusedNameIsExplained(): void
    {
        $this->pseud($this->author, 'Night Owl');
        foreach (['night owl' => 'account.pseud_taken', '<b>' => 'account.pseud_bad_name', str_repeat('a', 41) => 'account.pseud_bad_name'] as $name => $why) {
            $r = $this->client($this->author)->postWithToken('/account/pseud', ['name' => (string) $name, 'description' => '']);
            self::assertSame(422, $r->status, (string) $name);
            self::assertStringContainsString(htmlspecialchars(\App\Lang::t($why), ENT_QUOTES), $r->body);
        }
        self::assertSame(1, (int) $this->db->one('SELECT COUNT(*) c FROM pseuds')['c']);
    }

    public function testNobodyTouchesAnotherMembersPenName(): void
    {
        $other = $this->other();
        $theirs = $this->pseud($other, 'Theirs');
        self::assertSame(404, $this->client($this->author)->postWithToken("/account/pseudsave/{$theirs}", ['name' => 'Mine', 'description' => ''])->status);
        self::assertSame(404, $this->client($this->author)->postWithToken("/account/pseuddelete/{$theirs}", [])->status);
        (new PseudRepository($this->db))->assignStory((int) $this->story()['id'], $this->author, $theirs);
        self::assertNull($this->story()['pseud_id']);
        // even a stray row never prints someone else's name
        $this->db->query("UPDATE stories SET pseud_id = ? WHERE slug = 'the-rabbit-hole'", [$theirs]);
        self::assertStringNotContainsString('Theirs', $this->client()->get('/story/view/the-rabbit-hole')->body);
    }

    private function other(): int
    {
        $this->db->query("INSERT INTO users (email, password_hash, penname, role, created_at) VALUES ('other@example.test', '!', 'Other Writer', 'member', ?)", [gmdate('c')]);
        return (int) $this->db->lastInsertId();
    }

    public function testTheBylineNamesBothAndReadersFindTheProfile(): void
    {
        $id = $this->pseud($this->author, 'Night Owl');
        (new PseudRepository($this->db))->assignStory((int) $this->story()['id'], $this->author, $id);
        foreach (['/story/view/the-rabbit-hole', '/browse/recent'] as $url) {
            self::assertStringContainsString('Night Owl (Demo Author)', $this->client()->get($url)->body, $url);
        }
        $slug = (string) $this->db->one('SELECT profile_slug FROM users WHERE id = ?', [$this->author])['profile_slug'];
        $profile = $this->client()->get('/user/view/' . $slug)->body;
        self::assertStringContainsString(\App\Lang::t('user.pseuds_heading'), $profile);
        self::assertStringContainsString('Night Owl', $profile);
    }

    public function testTheQueuePreviewShowsTheBylineReadersWillSee(): void
    {
        $id = $this->pseud($this->author, 'Night Owl');
        (new PseudRepository($this->db))->assignStory((int) $this->story()['id'], $this->author, $id);
        $this->db->query("UPDATE stories SET validated = 0 WHERE slug = 'the-rabbit-hole'");
        $this->db->query("UPDATE users SET role = 'admin', is_admin = 1 WHERE id = ?", [$this->author]);
        $body = $this->client($this->author)->get('/queue/preview/' . $this->story()['id'])->body;
        self::assertStringContainsString('Night Owl (Demo Author)', $body);
    }

    public function testDeletingAPenNameReturnsTheWorkToTheMainName(): void
    {
        $id = $this->pseud($this->author, 'Night Owl');
        $repo = new PseudRepository($this->db);
        $repo->assignStory((int) $this->story()['id'], $this->author, $id);
        $repo->delete($this->author, $id);
        self::assertNull($this->story()['pseud_id']);
        self::assertStringNotContainsString('Night Owl', $this->client()->get('/story/view/the-rabbit-hole')->body);
    }

    public function testPostingFormOffersTheNamesAndSavesTheChoice(): void
    {
        $id = $this->pseud($this->author, 'Night Owl');
        $client = $this->client($this->author);
        self::assertStringContainsString('name="post_as"', $client->get('/story/new')->body);
        $form = $client->get('/story/edit/the-rabbit-hole')->body;
        self::assertStringContainsString('name="post_as"', $form);

        $fields = $this->editFields($form);
        self::assertSame(302, $client->postWithToken('/story/update/the-rabbit-hole', ['post_as' => (string) $id] + $fields)->status);
        self::assertSame($id, (int) $this->story()['pseud_id']);
        self::assertStringContainsString('<option value="' . $id . '" selected>Night Owl</option>', $client->get('/story/edit/the-rabbit-hole')->body);
        // a form without the control leaves the name alone
        unset($fields['post_as']);
        $client->postWithToken('/story/update/the-rabbit-hole', $fields);
        self::assertSame($id, (int) $this->story()['pseud_id']);
        $client->postWithToken('/story/update/the-rabbit-hole', ['post_as' => '0'] + $fields);
        self::assertNull($this->story()['pseud_id']);
    }

    public function testANewStoryCanBeSubmittedUnderAPenName(): void
    {
        $id = $this->pseud($this->author, 'Night Owl');
        $rating = (string) $this->db->one('SELECT MIN(id) id FROM ratings')['id'];
        $this->client($this->author)->postWithToken('/story/create', ['title' => 'Owl Song', 'summary' => 'Hoot.', 'rating_id' => $rating, 'post_as' => (string) $id]);
        self::assertSame($id, (int) $this->db->one("SELECT pseud_id FROM stories WHERE title = 'Owl Song'")['pseud_id']);
    }

    /** What the edit form would send back unchanged. */
    private function editFields(string $html): array
    {
        $story = $this->db->one("SELECT title, summary, notes, rating_id FROM stories WHERE slug = 'the-rabbit-hole'");
        return ['title' => $story['title'], 'summary' => (string) $story['summary'], 'notes' => (string) $story['notes'],
            'rating_id' => (string) $story['rating_id']];
    }

    public function testASeriesCanBeCreatedUnderAPenName(): void
    {
        $id = $this->pseud($this->author, 'Night Owl');
        $client = $this->client($this->author);
        self::assertStringContainsString('name="post_as"', $client->get('/series/new')->body);
        self::assertSame(302, $client->postWithToken('/series/create', ['title' => 'Owl Hours', 'summary' => '', 'membership' => 'open', 'post_as' => (string) $id])->status);
        $series = $this->db->one("SELECT slug, pseud_id FROM series WHERE title = 'Owl Hours'");
        self::assertSame($id, (int) $series['pseud_id']);
        self::assertStringContainsString('Night Owl (Demo Author)', $this->client()->get('/series/view/' . $series['slug'])->body);
        self::assertMatchesRegularExpression('~value="' . $id . '" selected~', $client->get('/series/edit/' . $series['slug'])->body);
    }

    public function testStaffSeeAndSearchTheNames(): void
    {
        $this->pseud($this->author, 'Night Owl');
        $admin = $this->other();
        $this->db->query("UPDATE users SET role = 'admin', is_admin = 1, approved_at = created_at, email_verified_at = created_at WHERE id = ?", [$admin]);
        $body = $this->client($admin)->get('/adminmembers', ['q' => 'Night'])->body;
        self::assertStringContainsString('Night Owl', $body);
        self::assertStringContainsString('Demo Author', $body);
    }

    public function testDeletingTheAccountTakesTheNamesWithIt(): void
    {
        $id = $this->pseud($this->author, 'Night Owl');
        (new PseudRepository($this->db))->assignStory((int) $this->story()['id'], $this->author, $id);
        $r = $this->client($this->author)->postWithToken('/account/destroy', ['stories' => 'keep', 'current_password' => 'password123']);
        self::assertLessThan(400, $r->status);
        self::assertSame(0, (int) $this->db->one('SELECT COUNT(*) c FROM pseuds')['c']);
        self::assertNull($this->story()['pseud_id']);
        self::assertStringNotContainsString('Night Owl', $this->client()->get('/story/view/the-rabbit-hole')->body);
    }

    public function testAnAccountWithoutExtraNamesSeesNoNewControl(): void
    {
        $client = $this->client($this->author);
        foreach (['/story/new', '/story/edit/the-rabbit-hole', '/series/new'] as $url) {
            self::assertStringNotContainsString('name="post_as"', $client->get($url)->body, $url);
        }
        self::assertStringNotContainsString('(Demo Author)', $this->client()->get('/story/view/the-rabbit-hole')->body);
    }
}
