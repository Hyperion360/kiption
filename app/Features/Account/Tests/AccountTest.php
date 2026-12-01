<?php // app/Features/Account/Tests/AccountTest.php
namespace App\Features\Account\Tests;
use PHPUnit\Framework\Attributes\Medium;
use Kip\App;
use Kip\Database;
use Kip\Migrations\Migrator;
use Kip\Storage;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

#[Medium]
final class AccountTest extends TestCase
{
    private string $path = '';
    private string $uploads = '';
    private Database $db;

    protected function setUp(): void
    {
        $this->path = \App\Tests\Support\SchemaTemplate::seededPath('kiption-acct-');
        $this->uploads = sys_get_temp_dir() . '/kiption-upl-' . bin2hex(random_bytes(4));
        $this->db = new Database('sqlite:' . $this->path);
        (new Migrator($this->db, \App\Tests\Support\AppLayout::migrations()))->migrate();
    }

    protected function tearDown(): void
    {
        @unlink($this->path); @unlink($this->path . '-wal'); @unlink($this->path . '-shm');
        foreach (glob($this->uploads . '/*') ?: [] as $f) @unlink($f);
        @rmdir($this->uploads);
    }

    private function client(): TestClient
    {
        $app = new App([
            'app_dir' => dirname(__DIR__, 4) . '/app',
            'env' => 'prod',
            'views' => dirname(__DIR__, 4) . '/app/views',
            'db' => ['dsn' => 'sqlite:' . $this->path],
            'log_db' => ['dsn' => 'sqlite::memory:'],
            'site_name' => 'Kiption', 'base_url' => 'https://archive.example',
            'uploads' => ['dir' => $this->uploads, 'max_bytes' => 2097152, 'ext' => ['png', 'jpg', 'jpeg', 'webp', 'gif']],
        ]);
        // CLI has no SAPI uploads: swap the mover for copy(), the seam Storage ships for this.
        $app->container->instance(Storage::class,
            new Storage($this->uploads, 2097152, ['png', 'jpg', 'jpeg', 'webp', 'gif'], mover: fn(string $t, string $d): bool => copy($t, $d)));
        return (new TestClient($app))->actingAs(1);
    }

    private function pngFile(string $name = 'me.png'): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'png') . '.png';
        file_put_contents($tmp, (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
        return ['name' => $name, 'type' => 'image/png', 'tmp_name' => $tmp,
            'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)];
    }

    public function test_account_requires_login(): void
    {
        $app = new App([
            'app_dir' => dirname(__DIR__, 4) . '/app',
            'env' => 'prod',
            'views' => dirname(__DIR__, 4) . '/app/views',
            'db' => ['dsn' => 'sqlite:' . $this->path],
            'log_db' => ['dsn' => 'sqlite::memory:'],
        ]);
        $res = (new TestClient($app))->get('/account');
        $this->assertSame(302, $res->status);
        $this->assertSame('/auth/login', $res->headers['Location']);
    }

    public function test_account_lists_my_stories_with_status(): void
    {
        $res = $this->client()->get('/account');
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('Demo Author', $res->body);
        $this->assertStringContainsString('The Rabbit Hole', $res->body);
        $this->assertStringContainsString('name="robots" content="noindex, follow"', $res->body);
    }

    public function test_my_stories_are_labelled_published_scheduled_draft_or_in_review(): void
    {
        $ids = array_column($this->db->all('SELECT id FROM stories WHERE author_id = 1 ORDER BY id'), 'id');
        $this->assertGreaterThanOrEqual(2, count($ids));
        [$a, $b] = $ids;
        $this->db->query('UPDATE stories SET validated = 1, is_draft = 0 WHERE id = ?', [$a]);
        $this->db->query('UPDATE stories SET validated = 0, is_draft = 1 WHERE id = ?', [$b]);
        $this->db->query("UPDATE chapters SET publish_at = '2031-03-09 08:00:00' WHERE story_id = ?", [$b]);
        $body = $this->client()->get('/account')->body;
        $this->assertStringContainsString('>Published<', $body);
        $this->assertStringContainsString('>Scheduled for ', $body);
        $this->assertStringNotContainsString('awaiting validation', $body);
        $this->db->query('UPDATE stories SET validated = 0, is_draft = 1 WHERE id = ?', [$a]);
        $this->db->query('UPDATE chapters SET publish_at = NULL WHERE story_id = ?', [$b]);
        $this->db->query('UPDATE stories SET validated = 0, is_draft = 0 WHERE id = ?', [$b]);
        $body = $this->client()->get('/account')->body;
        $this->assertStringContainsString('>Draft<', $body);
        $this->assertStringContainsString('>In Review<', $body);
    }

    /** The Library/Settings split: the Library is the reading shelf with a
     *  Settings link and no preference forms; Settings carries every form,
     *  its eyebrow links back, and a save lands on Settings again. */
    public function test_library_and_settings_are_separate_pages(): void
    {
        $client = $this->client();
        $library = $client->get('/account')->body;
        $this->assertStringContainsString('<h1>Library</h1>', $library);
        $this->assertStringContainsString('<a href="/account/settings">Settings</a>', $library);
        $this->assertStringNotContainsString('action="/account/prefs"', $library);
        $this->assertStringNotContainsString('action="/account/avatar"', $library);
        $settings = $client->get('/account/settings');
        $this->assertSame(200, $settings->status);
        $this->assertStringContainsString('<h1>Settings</h1>', $settings->body);
        $this->assertStringContainsString('action="/account/prefs"', $settings->body);
        $this->assertStringContainsString('action="/account/avatar"', $settings->body);
        $this->assertStringContainsString('<a href="/account">Library</a>', $settings->body);
        $saved = $client->postWithToken('/account/support', ['support_url' => 'https://example.test/tip']);
        $this->assertSame('/account/settings', $saved->headers['Location'] ?? '');
    }

    public function test_avatar_upload_stores_and_replaces(): void
    {
        $client = $this->client();
        $res = $client->postWithFile('/account/avatar', [], 'avatar', $this->pngFile());
        $this->assertSame(302, $res->status, $res->body);
        $row = $this->db->one('SELECT avatar_path FROM users WHERE id = 1');
        $this->assertMatchesRegularExpression('#^/uploads/[0-9a-f]{16}\.png$#', (string) $row['avatar_path']);
        $this->assertFileExists($this->uploads . '/' . basename((string) $row['avatar_path']));
        $first = $row['avatar_path'];
        $res = $client->postWithFile('/account/avatar', [], 'avatar', $this->pngFile());
        $this->assertSame(302, $res->status, $res->body);
        $row = $this->db->one('SELECT avatar_path FROM users WHERE id = 1');
        $this->assertNotSame($first, $row['avatar_path']);
        $this->assertFileDoesNotExist($this->uploads . '/' . basename((string) $first), 'the replaced avatar file must be deleted');
        $this->assertFileExists($this->uploads . '/' . basename((string) $row['avatar_path']));
    }

    public function test_avatar_rejects_wrong_content(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'fake') . '.png';
        file_put_contents($tmp, '<?php echo "not a png";');
        $file = ['name' => 'evil.png', 'type' => 'image/png', 'tmp_name' => $tmp,
            'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)];
        $res = $this->client()->postWithFile('/account/avatar', [], 'avatar', $file);
        $this->assertSame(422, $res->status);
        $this->assertNull($this->db->one('SELECT avatar_path FROM users WHERE id = 1')['avatar_path']);
    }
}
