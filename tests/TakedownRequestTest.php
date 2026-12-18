<?php // tests/TakedownRequestTest.php
namespace App\Tests;

use Kip\App;
use Kip\Database;
use Kip\Migrations\Migrator;
use Kip\Testing\TestClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The public /takedown form: a complainant names an image hosted here, and a
 *  valid request suspends it on the spot (out of the public uploads folder,
 *  out of every column that shows it, out of the page cache) and puts it in
 *  the moderation queue for a moderator to restore or uphold. Images only. */
final class TakedownRequestTest extends TestCase
{
    private string $path = '';
    private string $root = '';
    private string $mailLog = '';
    private Database $db;

    protected function setUp(): void
    {
        \App\Features::reset();
        $this->path = \App\Tests\Support\SchemaTemplate::seededPath('kiption-td-');
        $this->root = sys_get_temp_dir() . '/kiption-td-' . bin2hex(random_bytes(5));
        foreach (['uploads', 'data', 'static'] as $d) mkdir($this->root . '/' . $d, 0777, true);
        $this->mailLog = $this->root . '/mail.log';
        $this->db = new Database('sqlite:' . $this->path);
        (new Migrator($this->db, \App\Tests\Support\AppLayout::migrations()))->migrate();
        \App\Features::init($this->db, []);
        \App\Adminness::setRole($this->db, 1, 'moderator');
    }

    protected function tearDown(): void
    {
        @unlink($this->path); @unlink($this->path . '-wal'); @unlink($this->path . '-shm');
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) $f->isDir() ? @rmdir((string) $f) : @unlink((string) $f);
        @rmdir($this->root);
        \App\Features::reset();
    }

    private function app(array $extra = []): App
    {
        return new App([
            'app_dir' => dirname(__DIR__) . '/app',
            'data_dir' => $this->root . '/data',
            'env' => 'prod',
            'views' => dirname(__DIR__) . '/app/views',
            'db' => ['dsn' => 'sqlite:' . $this->path],
            'log_db' => ['dsn' => 'sqlite::memory:'],
            'mail' => ['transport' => 'log', 'log_path' => $this->mailLog, 'from' => 'noreply@localhost'],
            'uploads' => ['dir' => $this->root . '/uploads', 'max_bytes' => 2097152, 'ext' => ['png', 'jpg', 'jpeg', 'webp', 'gif']],
            'static_cache' => ['dir' => $this->root . '/static'],
            'site_name' => 'Kiption', 'base_url' => 'https://archive.example',
        ] + $extra);
    }

    private function client(array $extra = []): TestClient
    {
        return new TestClient($this->app($extra));
    }

    private function moderator(): TestClient
    {
        return $this->client()->actingAs(1);
    }

    /** A stored upload: a real file under uploads/, returned as its on-site path. */
    private function upload(string $name): string
    {
        file_put_contents($this->root . '/uploads/' . $name, "\x89PNG\r\n\x1a\nfake");
        return '/uploads/' . $name;
    }

    private function form(string $url, array $over = []): array
    {
        return $over + ['url' => $url, 'name' => 'Pat Complainant', 'email' => 'pat@example.test',
            'signature' => 'Pat Complainant', 'good_faith' => '1', 'penalty' => '1'];
    }

    private function row(string $needle): ?array
    {
        return $this->db->one('SELECT * FROM takedown_requests WHERE path = ?', [$needle]);
    }

    private function suspendedCount(): int
    {
        return (int) $this->db->one("SELECT COUNT(*) c FROM takedown_requests WHERE status = 'suspended'")['c'];
    }

    // -- the form and what it refuses ---------------------------------------

    public function test_anonymous_get_renders_the_form_without_scripts(): void
    {
        $res = $this->client()->get('/takedown');
        $this->assertSame(200, $res->status);
        foreach (['name="url"', 'name="name"', 'name="email"', 'name="signature"', 'name="good_faith"', 'name="penalty"'] as $f) {
            $this->assertStringContainsString($f, $res->body);
        }
        $this->assertStringContainsString('action="/takedown"', $res->body);
        $this->assertDoesNotMatchRegularExpression('#<script(?![^>]*\bsrc=)#i', $res->body, 'no inline script');
    }

    #[DataProvider('incomplete')]
    public function test_a_post_missing_a_required_field_suspends_nothing(array $over): void
    {
        $p = $this->upload('aaaa000000000001.png');
        $res = $this->client()->postWithToken('/takedown', $this->form($p, $over));
        $this->assertSame(422, $res->status);
        $this->assertFileExists($this->root . '/uploads/aaaa000000000001.png');
        $this->assertSame(0, $this->suspendedCount());
    }

    public static function incomplete(): array
    {
        return [
            'no url' => [['url' => '']],
            'no signature' => [['signature' => '  ']],
            'no name' => [['name' => '']],
            'bad email' => [['email' => 'nope']],
            'good faith unchecked' => [['good_faith' => '']],
            'penalty unchecked' => [['penalty' => '']],
        ];
    }

    #[DataProvider('notOurImages')]
    public function test_a_url_that_is_not_an_image_hosted_here_suspends_nothing(string $url): void
    {
        $p = $this->upload('aaaa000000000002.png');
        file_put_contents($this->root . '/uploads/notes.txt', 'x');
        $res = $this->client()->postWithToken('/takedown', $this->form($url));
        $this->assertSame(422, $res->status, $url);
        $this->assertFileExists($this->root . '/uploads/aaaa000000000002.png');
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) c FROM takedown_requests')['c']);
    }

    public static function notOurImages(): array
    {
        return [
            'another host' => ['https://elsewhere.example/uploads/aaaa000000000002.png'],
            'host that merely contains ours' => ['https://archive.example.evil.test/uploads/aaaa000000000002.png'],
            'a story page' => ['https://archive.example/story/view/the-rabbit-hole'],
            'an asset' => ['https://archive.example/assets/app.js'],
            'missing file' => ['https://archive.example/uploads/ffff000000000000.png'],
            'a text file in uploads' => ['https://archive.example/uploads/notes.txt'],
            'traversal' => ['https://archive.example/uploads/../config.php'],
            'nested path' => ['https://archive.example/uploads/sub/aaaa000000000002.png'],
            'not a url' => ['not a url at all'],
            'ftp scheme' => ['ftp://archive.example/uploads/aaaa000000000002.png'],
        ];
    }

    // -- a valid request suspends -------------------------------------------

    public function test_a_valid_post_suspends_the_image_and_queues_it(): void
    {
        $p = $this->upload('aaaa000000000003.png');
        $this->db->query('UPDATE users SET avatar_path = ? WHERE id = 1', [$p]);
        $cached = (new \App\StaticCache\Cache($this->root . '/static'))->fileFor('/user/view/demo');
        @mkdir(dirname((string) $cached), 0777, true);
        file_put_contents((string) $cached, '<html>shows the avatar</html>');

        $res = $this->client()->postWithToken('/takedown', $this->form('https://archive.example' . $p));
        $this->assertSame(200, $res->status, $res->body);
        $this->assertStringContainsString('suspended', strtolower($res->body));

        // never served: gone from the folder the web server exposes, held in the private one
        $this->assertFileDoesNotExist($this->root . '/uploads/aaaa000000000003.png');
        $this->assertFileExists($this->root . '/data/suspended-uploads/aaaa000000000003.png');
        $this->assertSame(404, $this->client()->get($p)->status);
        // never shown: the column that put it on pages is cleared
        $this->assertNull($this->db->one('SELECT avatar_path FROM users WHERE id = 1')['avatar_path']);
        // the page cache is invalidated
        $this->assertFileDoesNotExist((string) $cached);
        // one request, one queue entry
        $row = $this->row($p);
        $this->assertSame('suspended', $row['status']);
        $this->assertSame('Pat Complainant', $row['signature']);
        $this->assertSame('pat@example.test', $row['email']);
        $this->assertNotSame('', (string) $row['statement']);
        $this->assertSame(1, $this->suspendedCount());
        $queue = $this->moderator()->get('/queue', ['tab' => 'takedowns']);
        $this->assertSame(200, $queue->status);
        $this->assertStringContainsString('aaaa000000000003.png', $queue->body);
        $this->assertSame(1, substr_count($queue->body, '/queue/takedown/' . $row['id'] . '/restore'));
        // the moderator sees what the complainant signed
        $this->assertStringContainsString('<dd>Pat Complainant</dd>', $queue->body);
        // the log has it, and the complainant's receipt names no uploader
        $this->assertSame(1, (int) $this->db->one("SELECT COUNT(*) c FROM activity_log WHERE action = 'takedown.suspend'")['c']);
        $this->assertStringNotContainsString('demo@example.test', $res->body);
    }

    /** One lookup maps an on-site URL to every place the file is referenced. */
    #[DataProvider('kinds')]
    public function test_every_image_kind_is_covered(string $kind): void
    {
        $name = 'bbbb00000000000' . strlen($kind) . '.png';
        $p = $this->upload($name);
        $ownerId = (int) $this->db->one("SELECT id FROM users WHERE penname = 'betafriend'")['id'];
        switch ($kind) {
            case 'avatar': $this->db->query('UPDATE users SET avatar_path = ? WHERE id = ?', [$p, $ownerId]); break;
            case 'cover': $this->db->query('UPDATE stories SET cover_path = ? WHERE id = (SELECT MIN(id) FROM stories)', [$p]); break;
            case 'series_cover': $this->db->query("INSERT INTO series (title, slug, owner_id, cover_path) VALUES ('S', 's-td', ?, ?)", [$ownerId, $p]); break;
            case 'author_image': $this->db->query("INSERT INTO author_images (owner_id, path, content_sha256, created_at) VALUES (?, ?, 'x', ?)", [$ownerId, $p, date('c')]); break;
            case 'file': break; // an upload no column points at (the admin library, an old embed)
        }
        $res = $this->client()->postWithToken('/takedown', $this->form('https://archive.example' . $p . '?download=1#top'));
        $this->assertSame(200, $res->status, $kind);
        $this->assertFileDoesNotExist($this->root . '/uploads/' . $name);
        $this->assertSame('suspended', $this->row($p)['status']);
        foreach (['users' => 'avatar_path', 'stories' => 'cover_path', 'series' => 'cover_path'] as $t => $c) {
            $this->assertSame(0, (int) $this->db->one("SELECT COUNT(*) n FROM {$t} WHERE {$c} = ?", [$p])['n'], "{$t}.{$c} still shows it");
        }
    }

    public static function kinds(): array
    {
        return [['avatar'], ['cover'], ['series_cover'], ['author_image'], ['file']];
    }

    public function test_a_relative_url_on_this_site_works_too(): void
    {
        $p = $this->upload('aaaa000000000004.png');
        $this->assertSame(200, $this->client()->postWithToken('/takedown', $this->form($p))->status);
        $this->assertFileDoesNotExist($this->root . '/uploads/aaaa000000000004.png');
    }

    public function test_a_suspended_author_image_cannot_be_embedded_in_a_new_chapter(): void
    {
        $p = $this->upload('aaaa000000000005.png');
        $this->db->query("INSERT INTO author_images (owner_id, path, content_sha256, created_at) VALUES (1, ?, 'x', ?)", [$p, date('c')]);
        $md = '![alt text](' . $p . ')';
        $this->assertNull(\App\ChapterImages::refusal($this->db, 1, '', $md, true));
        $this->client()->postWithToken('/takedown', $this->form($p));
        $this->assertSame('chapter.err_image_library', \App\ChapterImages::refusal($this->db, 1, '', $md, true));
    }

    public function test_the_uploader_is_told_and_the_complainant_identity_is_not_in_that_mail(): void
    {
        $p = $this->upload('aaaa000000000006.png');
        $this->db->query('UPDATE users SET avatar_path = ? WHERE id = 1', [$p]);
        $this->client()->postWithToken('/takedown', $this->form($p));
        $mail = (string) @file_get_contents($this->mailLog);
        $this->assertStringContainsString('demo@example.test', $mail);
        $this->assertStringNotContainsString('Pat Complainant', $mail);
        $this->assertStringNotContainsString('pat@example.test', $mail);
    }

    public function test_a_failed_file_move_rolls_everything_back(): void
    {
        $p = $this->upload('aaaa000000000007.png');
        $this->db->query('UPDATE users SET avatar_path = ? WHERE id = 1', [$p]);
        // A plain file where the private folder must be: the move cannot happen.
        file_put_contents($this->root . '/data/suspended-uploads', 'in the way');
        $res = $this->client()->postWithToken('/takedown', $this->form($p));
        $this->assertSame(503, $res->status);
        $this->assertFileExists($this->root . '/uploads/aaaa000000000007.png');
        $this->assertSame($p, $this->db->one('SELECT avatar_path FROM users WHERE id = 1')['avatar_path']);
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) c FROM takedown_requests')['c']);
    }

    // -- anti-abuse reuse ---------------------------------------------------

    public function test_the_sixth_request_in_a_window_is_rate_limited(): void
    {
        $c = $this->client();
        for ($i = 1; $i <= 5; $i++) {
            $p = $this->upload('cccc00000000000' . $i . '.png');
            $this->assertSame(200, $c->postWithToken('/takedown', $this->form($p))->status, "request {$i}");
        }
        $p = $this->upload('cccc0000000000ff.png');
        $res = $c->postWithToken('/takedown', $this->form($p));
        $this->assertSame(429, $res->status);
        $this->assertFileExists($this->root . '/uploads/cccc0000000000ff.png');
    }

    public function test_turnstile_when_on_must_pass_before_anything_is_suspended(): void
    {
        $p = $this->upload('aaaa000000000008.png');
        \App\Settings::put('turnstile_site_key', '1x00000000000000000000AA');
        \App\Settings::put('turnstile_secret', '1x0000000000000000000000000000000AA');
        $calls = 0;
        $answer = '{"success":false,"error-codes":["invalid-input-response"]}';
        $extra = ['turnstile_transport' => function () use (&$calls, &$answer): ?string { $calls++; return $answer; }];
        $c = $this->client($extra);
        $this->assertStringContainsString('cf-turnstile', $c->get('/takedown')->body);
        $this->assertSame(422, $c->postWithToken('/takedown', $this->form($p))->status, 'no token');
        $this->assertSame(0, $calls);
        $this->assertSame(422, $c->postWithToken('/takedown', $this->form($p, ['cf-turnstile-response' => 'XXXX.TOKEN']))->status, 'rejected token');
        $this->assertSame(1, $calls);
        $this->assertSame(0, $this->suspendedCount());
        $answer = '{"success":true}';
        $this->assertSame(200, $c->postWithToken('/takedown', $this->form($p, ['cf-turnstile-response' => 'XXXX.TOKEN']))->status);
        $this->assertSame(1, $this->suspendedCount());
    }

    // -- moderators decide --------------------------------------------------

    private function suspendOne(string $name = 'dddd000000000001.png'): array
    {
        $p = $this->upload($name);
        $this->db->query('UPDATE users SET avatar_path = ? WHERE id = 1', [$p]);
        $this->client()->postWithToken('/takedown', $this->form($p));
        return [$p, (int) $this->row($p)['id']];
    }

    public function test_restore_puts_the_image_back_and_is_logged(): void
    {
        [$p, $id] = $this->suspendOne();
        $res = $this->moderator()->postWithToken("/queue/takedown/{$id}/restore");
        $this->assertSame(302, $res->status, $res->body);
        $this->assertFileExists($this->root . '/uploads/dddd000000000001.png');
        $this->assertFileDoesNotExist($this->root . '/data/suspended-uploads/dddd000000000001.png');
        $this->assertSame($p, $this->db->one('SELECT avatar_path FROM users WHERE id = 1')['avatar_path']);
        $row = $this->db->one('SELECT status, resolved_at FROM takedown_requests WHERE id = ?', [$id]);
        $this->assertSame('restored', $row['status']);
        $this->assertNotNull($row['resolved_at']);
        $this->assertSame(1, (int) $this->db->one("SELECT COUNT(*) c FROM activity_log WHERE action = 'takedown.restore'")['c']);
        $this->assertStringNotContainsString('dddd000000000001.png', $this->moderator()->get('/queue', ['tab' => 'takedowns'])->body);
        // a second decision on the same request changes nothing
        $this->moderator()->postWithToken("/queue/takedown/{$id}/uphold", ['confirmed' => '1']);
        $this->assertSame('restored', $this->db->one('SELECT status FROM takedown_requests WHERE id = ?', [$id])['status']);
    }

    public function test_uphold_deletes_the_image_for_good_and_is_logged(): void
    {
        $p = $this->upload('dddd000000000002.png');
        $this->db->query("INSERT INTO author_images (owner_id, path, content_sha256, created_at) VALUES (1, ?, 'x', ?)", [$p, date('c')]);
        $this->client()->postWithToken('/takedown', $this->form($p));
        $id = (int) $this->row($p)['id'];
        $mod = $this->moderator();
        // without the confirmation it only asks
        $asked = $mod->postWithToken("/queue/takedown/{$id}/uphold");
        $this->assertSame(200, $asked->status);
        $this->assertSame('suspended', $this->db->one('SELECT status FROM takedown_requests WHERE id = ?', [$id])['status']);
        $this->assertFileExists($this->root . '/data/suspended-uploads/dddd000000000002.png');

        $res = $mod->postWithToken("/queue/takedown/{$id}/uphold", ['confirmed' => '1']);
        $this->assertSame(302, $res->status, $res->body);
        $this->assertFileDoesNotExist($this->root . '/data/suspended-uploads/dddd000000000002.png');
        $this->assertFileDoesNotExist($this->root . '/uploads/dddd000000000002.png');
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) c FROM author_images WHERE path = ?', [$p])['c']);
        $this->assertSame('upheld', $this->db->one('SELECT status FROM takedown_requests WHERE id = ?', [$id])['status']);
        $this->assertSame(1, (int) $this->db->one("SELECT COUNT(*) c FROM activity_log WHERE action = 'takedown.uphold'")['c']);
    }

    public function test_only_moderators_can_decide_or_preview(): void
    {
        [, $id] = $this->suspendOne();
        $member = $this->client()->actingAs((int) $this->db->one("SELECT id FROM users WHERE penname = 'betafriend'")['id']);
        $this->assertSame(403, $member->postWithToken("/queue/takedown/{$id}/restore")->status);
        $this->assertNotSame(200, $member->get("/queue/image/{$id}")->status);
        $this->assertNotSame(200, $this->client()->get("/queue/image/{$id}")->status);
        $this->assertSame('suspended', $this->db->one('SELECT status FROM takedown_requests WHERE id = ?', [$id])['status']);
        $img = $this->moderator()->get("/queue/image/{$id}");
        $this->assertSame(200, $img->status);
        $this->assertStringContainsString('image/png', (string) ($img->headers['Content-Type'] ?? ''));
    }

    public function test_an_unknown_decision_is_a_404(): void
    {
        [, $id] = $this->suspendOne();
        $this->assertSame(404, $this->moderator()->postWithToken("/queue/takedown/{$id}/delete")->status);
    }
}
