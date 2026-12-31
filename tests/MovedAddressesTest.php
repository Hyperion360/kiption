<?php // tests/MovedAddressesTest.php
namespace App\Tests;

use App\Features;
use App\Moves;
use App\Repositories\AuthoringRepository;
use App\Seo\Sitemap;
use App\StaticCache\Builder;
use App\Tests\Support\DevServerHttp;
use App\Tests\Support\SchemaTemplate;
use Kip\Database;
use Kip\Http\Request;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\TestCase;

/** A story or author that moved to another site: the old addresses redirect,
 *  writes are refused, and nothing on this site rebuilds or releases it. */
#[Medium]
final class MovedAddressesTest extends TestCase
{
    use DevServerHttp;

    private const STORY = 'the-rabbit-hole';
    private string $path = '';
    private Database $db;
    /** @var list<string> */
    private array $tmp = [];

    protected function setUp(): void
    {
        $this->path = SchemaTemplate::seededPath('kiption-moved-');
        $this->db = new Database('sqlite:' . $this->path);
        (new \Kip\Migrations\Migrator($this->db, \App\Tests\Support\AppLayout::migrations()))->migrate();
    }

    protected function tearDown(): void
    {
        Features::reset();
        foreach ($this->tmp as $dir) exec('rm -rf ' . escapeshellarg($dir));
        @unlink($this->path); @unlink($this->path . '-wal'); @unlink($this->path . '-shm');
        @unlink(substr($this->path, 0, -7));
    }

    private function answer(string $path, string $method = 'GET', array $get = []): ?\Kip\Http\Response
    {
        $request = new Request($method, $path, $get, [], []);
        Features::init($this->db, [], Moves::keys($request->path));
        return Moves::response($request, Features::move());
    }

    private function location(string $path, array $get = []): ?string
    {
        return $this->answer($path, 'GET', $get)?->headers['Location'] ?? null;
    }

    public function test_every_address_of_a_moved_story_redirects_to_the_same_page_on_the_new_site(): void
    {
        Moves::story($this->db, self::STORY, 'https://new.example/');
        foreach (['view/%s', 'read/%s', 'read/%s/2', 'fragment/%s/2', 'whole/%s', 'download/%s/epub', 'edit/%s'] as $shape) {
            $from = '/story/' . sprintf($shape, self::STORY);
            $this->assertSame('https://new.example' . $from, $this->location($from), $from);
        }
        $this->assertSame('https://new.example/chapter/edit/the-rabbit-hole/1', $this->location('/chapter/edit/' . self::STORY . '/1'));
        $response = $this->answer('/story/view/' . self::STORY);
        $this->assertSame(301, $response->status);
        $this->assertSame('private, no-store', $response->headers['Cache-Control']);
        $this->assertSame('https://new.example/story/read/the-rabbit-hole?focus=1', $this->location('/story/read/' . self::STORY, ['focus' => '1']));
    }

    public function test_a_later_slug_change_on_the_new_site_updates_the_target(): void
    {
        Moves::story($this->db, self::STORY, 'https://new.example/archive');
        Moves::story($this->db, self::STORY, 'https://new.example/archive', 'down-the-hole');
        $this->assertSame('https://new.example/archive/story/read/down-the-hole/2', $this->location('/story/read/' . self::STORY . '/2'));
    }

    public function test_writes_to_a_moved_story_are_refused(): void
    {
        Moves::story($this->db, self::STORY, 'https://new.example');
        foreach (['/story/update/', '/story/delete/', '/story/mark/', '/chapter/create/', '/coauthor/add/', '/kudos/add/', '/review/add/', '/recommend/add/', '/adminstories/featured/'] as $write) {
            $this->assertSame(409, $this->answer($write . self::STORY, 'POST')?->status, $write);
        }
        $this->assertNull($this->answer('/favorites/toggle/' . self::STORY, 'POST'), 'a member may still tidy their own lists');
    }

    public function test_other_stories_and_unrelated_paths_pass_through(): void
    {
        Moves::story($this->db, self::STORY, 'https://new.example');
        foreach (['/', '/browse', '/story/new', '/story/view/' . self::STORY . '-2', '/user/view/demo-author'] as $path) {
            $this->assertNull($this->answer($path), $path);
        }
    }

    public function test_an_author_move_covers_the_profile_and_feed_and_a_path_move_covers_one_address(): void
    {
        Moves::author($this->db, 'demo-author', 'https://new.example', 'alice');
        Moves::path($this->db, '/r/abc123', 'https://new.example/follow/x');
        $this->assertSame('https://new.example/user/view/alice', $this->location('/user/view/demo-author'));
        $this->assertSame('https://new.example/feed/author/alice', $this->location('/feed/author/demo-author'));
        $this->assertSame('https://new.example/follow/x', $this->location('/r/abc123'));
        $this->assertSame(409, $this->answer('/user/contact/demo-author', 'POST')?->status);
    }

    public function test_a_moved_authors_old_address_is_never_handed_to_another_member(): void
    {
        Moves::author($this->db, 'demo-author', 'https://new.example');
        $id = (int) $this->db->one("SELECT id FROM users WHERE profile_slug = 'demo-author'")['id'];
        $users = new \App\Repositories\UserRepository($this->db);
        $users->rename($id, 'Someone Else');
        $this->db->query("INSERT INTO users (email, password_hash, penname) VALUES ('second@example.test', 'x', 'Demo Author')");
        $second = (int) $this->db->one("SELECT id FROM users WHERE email = 'second@example.test'")['id'];
        $this->assertSame('demo-author-2', $users->backfillProfileSlug($second), 'signup still works, on a free address');
    }

    public function test_the_old_profile_migration_runs_before_the_moves_table_exists(): void
    {
        $this->db->query('DROP TABLE moved_addresses');
        $migration = require dirname(__DIR__) . '/app/migrations/012_profiles_series.php';
        $migration->down($this->db);
        $migration->up($this->db);
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) AS n FROM users WHERE penname IS NOT NULL AND profile_slug IS NULL')['n']);
    }

    public function test_removing_a_move_brings_the_local_page_back(): void
    {
        Moves::story($this->db, self::STORY, 'https://new.example');
        $this->assertTrue(Moves::remove($this->db, 'story', self::STORY));
        $this->assertNull($this->location('/story/view/' . self::STORY));
        $this->assertFalse(Moves::remove($this->db, 'story', self::STORY));
    }

    public function test_bad_targets_and_unknown_names_are_refused(): void
    {
        $bad = [
            fn () => Moves::story($this->db, 'no-such-story', 'https://new.example'),
            fn () => Moves::author($this->db, 'nobody', 'https://new.example'),
            fn () => Moves::story($this->db, self::STORY, 'javascript:alert(1)'),
            fn () => Moves::story($this->db, self::STORY, "https://new.example\r\nX: y"),
            fn () => Moves::story($this->db, self::STORY, 'https://new.example?x=1'),
            fn () => Moves::story($this->db, self::STORY, 'https://new.example', '../etc'),
            fn () => Moves::path($this->db, 'r/abc', 'https://new.example'),
            fn () => Moves::path($this->db, '/r/abc', '/relative'),
        ];
        foreach ($bad as $i => $call) {
            try {
                $call();
                $this->fail("case {$i} must be refused");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([], Moves::all($this->db));
    }

    public function test_the_lookup_rides_the_boot_statement_and_uses_the_primary_key(): void
    {
        Moves::story($this->db, self::STORY, 'https://new.example');
        $queries = [];
        $this->db->onQuery(static function (string $sql) use (&$queries): void { $queries[] = $sql; });
        Features::init($this->db, [], Moves::keys('/story/view/' . self::STORY));
        Features::settings();
        $this->assertNotNull(Features::move());
        $this->assertTrue(Features::on('comments'));
        $this->assertCount(1, $queries);
        foreach ($this->db->all('EXPLAIN QUERY PLAN ' . $queries[0], ['/x', 'story', 'x']) as $step) {
            $this->assertStringNotContainsString('SCAN moved_addresses', $step['detail']);
        }
    }

    public function test_the_sitemap_builder_and_scheduled_release_skip_moved_stories(): void
    {
        $this->db->query("UPDATE chapters SET validated = 0, publish_at = '2000-01-01T00:00:00.000Z', is_draft = 0
            WHERE story_id = (SELECT id FROM stories WHERE slug = ?) AND position = 2", [self::STORY]);
        Moves::story($this->db, self::STORY, 'https://new.example');
        Moves::author($this->db, 'demo-author', 'https://new.example');
        $this->assertSame([], (new AuthoringRepository($this->db))->releaseDue());

        $public = $this->dir();
        Sitemap::writeAll($this->db, $public, 'https://old.example', []);
        $xml = implode('', array_map('file_get_contents', glob($public . '/sitemap*.xml')));
        $this->assertStringNotContainsString('/' . self::STORY, $xml);
        $this->assertStringNotContainsString('/user/view/demo-author', $xml);

        $config = require dirname(__DIR__) . '/config.php';
        $config['db'] = ['dsn' => 'sqlite:' . $this->path];
        $config['views'] = $config['app_dir'] . '/views';
        $config['base_url'] = '';
        $cache = $this->dir();
        Builder::build($config, $cache);
        $this->assertDirectoryDoesNotExist($cache . '/story/view/' . self::STORY);
        $this->assertFileDoesNotExist($cache . '/user/view/demo-author/index.html');
    }

    public function test_the_front_controller_redirects_and_the_command_line_clears_the_cached_page(): void
    {
        $home = $this->dir();
        $env = [
            'KIP_DB_DSN' => 'sqlite:' . $this->path, 'KIP_STATIC_CACHE_DIR' => $home . '/cache',
            'KIP_CACHE_DB_DSN' => 'sqlite:' . $home . '/cache.sqlite', 'KIP_NAV_FILE' => $home . '/nav.json',
            'KIP_SITE_TEXT_DIR' => $home . '/text', 'KIP_SITE_LOOK_DIR' => $home . '/look',
        ];
        $saved = [];
        foreach ($env as $k => $v) { $saved[$k] = getenv($k); putenv("{$k}={$v}"); }
        mkdir($home . '/public', 0775, true);
        file_put_contents($home . '/router.php', '<?php define("KIPTION_ROOT", ' . var_export(dirname(__DIR__), true)
            . '); define("KIPTION_PUBLIC_DIR", ' . var_export($home . '/public', true)
            . '); return require ' . var_export(dirname(__DIR__) . '/public/index.php', true) . ';');
        $port = $this->freePort();
        $server = $this->startServer($port, $home . '/public', $home . '/router.php');
        try {
            [$status] = $this->httpFetch($port, '/story/view/' . self::STORY);
            $this->assertSame(200, $status);
            $this->assertFileExists($home . '/cache/story/view/' . self::STORY . '/index.html');
            $this->assertSame(0, $this->kip('move:add story ' . self::STORY . ' https://new.example'));
            [$status, , $headers] = $this->httpFetch($port, '/story/view/' . self::STORY);
            $this->assertSame(301, $status);
            $this->assertSame('https://new.example/story/view/' . self::STORY, $headers['location'] ?? '');
            $this->assertSame(1, $this->kip('move:add story no-such-story https://new.example'));
            $this->assertSame(0, $this->kip('move:list', $listed));
            $this->assertStringStartsWith("story\t" . self::STORY . "\thttps://new.example\t" . self::STORY . "\t", $listed[0] ?? '');
            $this->assertSame(0, $this->kip('move:remove story ' . self::STORY));
            [$status] = $this->httpFetch($port, '/story/view/' . self::STORY);
            $this->assertSame(200, $status);
        } finally {
            proc_terminate($server);
            proc_close($server);
            foreach ($saved as $k => $v) putenv($v === false ? $k : "{$k}={$v}");
        }
    }

    private function kip(string $args, ?array &$out = null): int
    {
        $out = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/kip') . ' ' . $args . ' 2>&1', $out, $code);
        return $code;
    }

    private function dir(): string
    {
        $dir = sys_get_temp_dir() . '/kiption-moved-' . bin2hex(random_bytes(4));
        mkdir($dir, 0775, true);
        return $this->tmp[] = $dir;
    }
}
