<?php // tests/ReadOnlyTest.php
namespace App\Tests;
use PHPUnit\Framework\Attributes\Medium;

use App\Lang;
use App\ReadOnlyMode;
use App\Tests\Support\DevServerHttp;
use Kip\{App, Database, Session};
use Kip\Http\{Request, Response};
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/** The owner's read-only switch (/settings, setting read_only_on): readers
 *  keep reading, and only an admin can change anything. */
#[Medium]
final class ReadOnlyTest extends TestCase
{
    use DevServerHttp;

    /** Every state-changing route that stays open. A route added later is
     *  refused until it is written down here and in ReadOnlyMode. */
    private const OPEN = [
        'account/destroy', 'auth/attempt', 'auth/confirm', 'auth/enter', 'auth/logout',
        'auth/remind', 'auth/send', 'contact/send', 'reader/settings', 'reader/unlock',
        'report/review', 'report/story', 'takedown', 'warning/accept',
    ];

    private string $path = '';
    private string $root = '';
    private Database $db;
    private int $adminId = 0;
    private int $memberId = 0;
    private int $modId = 0;

    protected function setUp(): void
    {
        $this->path = \App\Tests\Support\SchemaTemplate::seededPath('kiption-readonly-');
        $this->root = sys_get_temp_dir() . '/kiption-readonly-' . uniqid('', true);
        mkdir($this->root . '/app', 0775, true);
        $this->db = new Database('sqlite:' . $this->path);
        $this->adminId = $this->user('boss', 'admin', 1);
        $this->memberId = $this->user('quill', 'member', 0);
        $this->modId = $this->user('warden', 'moderator', 0);

        // The member owns things, so an open archive would offer them controls.
        $this->db->query('UPDATE stories SET author_id = ? WHERE id = 2', [$this->memberId]);
        $this->db->query('UPDATE series SET owner_id = ? WHERE id = 1', [$this->memberId]);
        $this->db->query('INSERT INTO reviews (story_id, user_id, body, rating, created_at) VALUES (1, ?, ?, 5, ?)', [$this->memberId, 'A review from the member.', date('c')]);
        $this->db->query('INSERT INTO reviews (story_id, user_id, body, rating, created_at) VALUES (2, ?, ?, 4, ?)', [$this->adminId, 'A review from the admin.', date('c')]);
        $this->db->query('INSERT INTO favorites (user_id, story_id, created_at) VALUES (?, 1, ?)', [$this->memberId, date('c')]);
        $this->db->query('INSERT INTO messages (sender_id, recipient_id, body, created_at) VALUES (?, ?, ?, ?)', [$this->adminId, $this->memberId, 'Hello there.', date('c')]);
        $this->db->query("INSERT INTO notifications (user_id, kind, story_id, actor_id, story_title, created_at) VALUES (?, 'review', 2, ?, 'After Hours', ?)", [$this->memberId, $this->adminId, date('c')]);
        $this->db->query("INSERT INTO reading_lists (title, slug, owner_id, is_public, created_at, updated_at) VALUES ('Shelf', 'shelf', ?, 1, ?, ?)", [$this->memberId, date('c'), date('c')]);
        $this->reset();
    }

    protected function tearDown(): void
    {
        $this->reset();
        unset($this->db);
        exec('rm -rf ' . escapeshellarg($this->root));
        @unlink($this->path); @unlink($this->path . '-wal'); @unlink($this->path . '-shm');
        @unlink(substr($this->path, 0, -7));
    }

    private function reset(): void
    {
        $empty = [];
        \App\SessionGuard::valid($this->db, new Session($empty)); // forgets the last viewer's role, as a new process would
        \App\Features::reset();
        \App\Maintenance::reset();
        \App\SiteName::reset();
        \App\Features\Wordfilter\WordFilter::forget();
        Lang::reset();
    }

    private function user(string $name, string $role, int $isAdmin): int
    {
        $this->db->query(
            'INSERT INTO users (email, password_hash, penname, role, is_admin, email_verified_at, approved_at, profile_slug) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$name . '@e.test', \App\Tests\Support\Hashes::of('password123'), $name, $role, $isAdmin, date('c'), date('c'), $name]
        );
        return (int) $this->db->lastInsertId();
    }

    private function switchOn(): void
    {
        \App\Features::init($this->db, []);
        \App\Settings::put('read_only_on', '1');
    }

    private function config(): array
    {
        return \App\Settings::apply([
            'env' => 'prod',
            'views' => dirname(__DIR__) . '/app/views',
            'db' => ['dsn' => 'sqlite:' . $this->path],
            'log_db' => ['dsn' => 'sqlite::memory:'],
            'mail' => ['transport' => 'log', 'log_path' => $this->root . '/mail.log', 'from' => 'noreply@localhost'],
            'uploads' => ['dir' => $this->root . '/upl'],
            'site_name' => 'Kiption', 'base_url' => 'https://archive.example', 'ui_lang' => 'en',
            'registration_mode' => 'verify',
            'admin' => ['enabled' => true],
            'nav_file' => $this->root . '/nav.json',
            'app_dir' => $this->root . '/app',
            'features_dir' => dirname(__DIR__) . '/app/Features',
            'static_cache' => ['dir' => $this->root . '/static'],
            'cache_db' => ['dsn' => 'sqlite:' . $this->root . '/app/cache.sqlite'],
            'site_text_dir' => $this->root . '/site-text',
        ]);
    }

    private function client(?int $as = null, string $skin = 'default'): TestClient
    {
        $this->reset();
        \App\Features::init(new Database('sqlite:' . $this->path), []);
        Lang::useSiteText($this->root . '/site-text');
        $config = $this->config();
        \App\Posting::init($config);
        $config['skin'] = $skin;
        $config['views_override'] = \App\Skins::overrideDir($config);
        $c = new TestClient(new App($config));
        return $as === null ? $c : $c->actingAs($as);
    }

    /** What the front controller's gate answers for one request: null lets it through. */
    private function gate(string $method, string $path, ?int $as = null): ?Response
    {
        $this->reset();
        \App\Features::init(new Database('sqlite:' . $this->path), []);
        $store = [];
        $session = new Session($store);
        $cookies = [];
        if ($as !== null) {
            $hash = (string) $this->db->one('SELECT password_hash FROM users WHERE id = ?', [$as])['password_hash'];
            $store = ['user_id' => $as, 'pwd_epoch' => substr($hash, 0, \Kip\Auth::EPOCH_LEN)];
            $session = new Session($store);
            $cookies = ['kip_test_session' => '1'];
            \App\SessionGuard::enforce($this->db, $session);
        }
        $config = $this->config();
        $app = new App($config, $session);
        return ReadOnlyMode::gate($config, new Request($method, $path, [], [], $cookies, '127.0.0.1', [], [], '', false), $session, $app);
    }

    /** Every route a controller declares for a verb other than GET, as
     *  "controller/action" (an index action is the bare controller).
     *  @return list<string> */
    private static function writingRoutes(): array
    {
        $classes = [\Kip\Admin\Controllers\AdminController::class];
        foreach (glob(dirname(__DIR__) . '/app/Features/*/*Controller.php') as $file) {
            $classes[] = 'App\\Features\\' . basename(dirname($file)) . '\\' . basename($file, '.php');
        }
        $routes = [];
        foreach ($classes as $class) {
            $name = strtolower(substr((new \ReflectionClass($class))->getShortName(), 0, -10));
            foreach ((new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
                foreach ($m->getAttributes() as $attribute) {
                    if (!in_array($attribute->getName(), [\Kip\Routing\Post::class, \Kip\Routing\Put::class, \Kip\Routing\Delete::class], true)) continue;
                    $action = strtolower($m->name);
                    $routes[] = $action === 'index' ? ($name === 'home' ? '' : $name) : $name . '/' . $action;
                }
            }
        }
        sort($routes);
        return array_values(array_unique($routes));
    }

    public function test_every_state_changing_route_is_refused_to_members_and_guests_unless_listed(): void
    {
        $this->switchOn();
        $routes = self::writingRoutes();
        $this->assertGreaterThan(80, count($routes), 'the enumeration found the app routes');
        $this->assertSame([], array_values(array_diff(self::OPEN, $routes)), 'every open route exists');
        foreach ($routes as $route) {
            foreach (['guest' => null, 'member' => $this->memberId, 'moderator' => $this->modId] as $who => $as) {
                $answer = $this->gate('POST', '/' . $route, $as);
                if (in_array($route, self::OPEN, true)) {
                    $this->assertNull($answer, "$who POST /$route stays open");
                } else {
                    $this->assertSame(403, $answer?->status, "$who POST /$route is refused");
                }
                // Extra path arguments must not slip past.
                $this->assertSame(in_array($route, self::OPEN, true) && str_contains($route, '/') ? null : 403, $this->gate('POST', '/' . $route . '/1', $as)?->status, "$who POST /$route/1");
            }
            $this->assertNull($this->gate('POST', '/' . $route, $this->adminId), "admin POST /$route");
        }
    }

    public function test_unknown_routes_and_other_verbs_are_refused(): void
    {
        $this->switchOn();
        foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'] as $method) {
            $this->assertSame(403, $this->gate($method, '/brand/new', $this->memberId)?->status, $method);
        }
        $this->assertSame(403, $this->gate('DELETE', '/auth/logout')?->status, 'open routes are open to POST only');
        $this->assertSame(403, $this->gate('POST', '/auth/store')?->status);
    }

    public function test_nothing_is_refused_while_the_switch_is_off(): void
    {
        foreach (['/kudos/add', '/review/add', '/auth/store'] as $path) {
            $this->assertNull($this->gate('POST', $path));
        }
        $this->assertNull($this->gate('GET', '/auth/register'));
        $this->assertSame(200, $this->client()->get('/auth/register')->status);
    }

    public function test_the_refusal_page_says_why_and_is_never_indexed(): void
    {
        $this->switchOn();
        $answer = $this->gate('POST', '/review/add', $this->memberId);
        $this->assertStringContainsString(Lang::t('posting.readonly_body'), $answer->body);
        $this->assertStringContainsString('noindex', $answer->body);
        $this->assertStringContainsString('/auth/logout', $answer->body, 'the member still sees a signed-in header');
    }

    public function test_form_pages_reached_by_get_are_refused(): void
    {
        $this->switchOn();
        $this->assertNotSame([], ReadOnlyMode::CLOSED_PAGES);
        foreach (ReadOnlyMode::CLOSED_PAGES as $route) {
            [$controller, $action] = explode('/', $route . '/index');
            $this->assertTrue(
                method_exists('App\\Features\\' . ucfirst($controller) . '\\' . ucfirst($controller) . 'Controller', $action),
                "$route is a real page"
            );
            foreach (['GET', 'HEAD'] as $method) {
                $this->assertSame(403, $this->gate($method, '/' . $route)?->status, "guest $method /$route");
                $this->assertSame(403, $this->gate($method, '/' . $route . '/x', $this->memberId)?->status, "member $method /$route/x");
                $this->assertSame(403, $this->gate($method, '/' . $route, $this->modId)?->status, "moderator $method /$route");
                $this->assertNull($this->gate($method, '/' . $route, $this->adminId), "admin $method /$route");
            }
        }
    }

    public function test_reading_pages_stay_open(): void
    {
        $this->switchOn();
        foreach (['/', '/browse', '/story/view/the-rabbit-hole', '/story/read/the-rabbit-hole/1', '/auth/login', '/auth/remind', '/contact', '/takedown', '/account', '/account/delete', '/series/view/down-the-rabbit-hole'] as $path) {
            $this->assertNull($this->gate('GET', $path), "guest $path");
            $this->assertNull($this->gate('GET', $path, $this->memberId), "member $path");
        }
    }

    public function test_sign_up_is_closed(): void
    {
        $this->switchOn();
        $this->assertSame(403, $this->gate('GET', '/auth/register')?->status);
        $this->assertSame(403, $this->gate('POST', '/auth/store')?->status);
        $this->assertSame(403, $this->gate('GET', '/auth/verify/sometoken')?->status, 'a pending sign-up cannot finish');
        $login = $this->client()->get('/auth/login')->body;
        $this->assertStringNotContainsString('/auth/register', $login);
        $this->assertFalse(\App\Posting::registrationOpen());
        $this->assertFalse(\App\Posting::guestOffered());
    }

    private const PAGES = [
        '/', '/browse', '/browse/authors', '/top', '/news', '/story/view/the-rabbit-hole', '/story/view/after-hours',
        '/story/read/the-rabbit-hole/1', '/story/read/after-hours/1', '/story/whole/the-rabbit-hole', '/series',
        '/series/view/down-the-rabbit-hole', '/challenges', '/challenges/view/community-challenge', '/lists', '/lists/view/shelf',
        '/user/view/demo-author', '/auth/login', '/account', '/account/settings', '/notifications', '/messages',
        '/messages/view/boss',
    ];

    /** The routes a page's POST forms and reading-progress hooks would write to.
     *  @return list<string> */
    private static function writesOffered(string $html): array
    {
        $found = [];
        preg_match_all('/<form\b[^>]*>/i', $html, $forms);
        foreach ($forms[0] as $tag) {
            if (preg_match('/\bmethod="post"/i', $tag) !== 1) continue;
            preg_match('/\baction="([^"#?]*)/', $tag, $m);
            $found[] = $m[1] ?? '(self)';
        }
        preg_match_all('/\b(?:formaction|data-progress-url)="([^"#?]*)/', $html, $extra);
        $routes = [];
        foreach (array_merge($found, $extra[1]) as $url) {
            $parts = explode('/', trim($url, '/'));
            $routes[] = implode('/', array_slice($parts, 0, 2));
        }
        return $routes;
    }

    public function test_no_page_offers_a_form_or_link_that_would_be_refused(): void
    {
        // Control: an open archive offers these, so their absence below means something.
        $open = [];
        foreach (self::PAGES as $path) {
            $open = array_merge($open, self::writesOffered($this->client($this->memberId)->get($path)->body));
        }
        foreach (['kudos/add', 'review/add', 'favorites/toggle', 'reader/progress', 'messages/send', 'account/password'] as $route) {
            $this->assertContains($route, $open, "open archive offers $route");
        }

        $this->switchOn();
        foreach (['default', 'classic', 'manuscript'] as $skin) {
            foreach (['guest' => null, 'member' => $this->memberId, 'moderator' => $this->modId] as $who => $as) {
                foreach (self::PAGES as $path) {
                    $res = $this->client($as, $skin)->get($path);
                    if ($as !== null) $this->assertSame(200, $res->status, "$who $path [$skin]");
                    $refused = array_values(array_diff(self::writesOffered($res->body), self::OPEN));
                    $this->assertSame([], $refused, "$who $path [$skin] offers a refused form");
                    preg_match_all('/href="\/([^"#?]*)/', $res->body, $links);
                    foreach ($links[1] as $link) {
                        $route = implode('/', array_slice(explode('/', trim($link, '/')), 0, 2));
                        $this->assertNotContains($route, ReadOnlyMode::CLOSED_PAGES, "$who $path [$skin] links to /$link");
                        $this->assertNotContains(explode('/', $route)[0], array_filter(ReadOnlyMode::CLOSED_PAGES, static fn (string $r): bool => !str_contains($r, '/')), "$who $path [$skin] links to /$link");
                    }
                }
            }
        }
    }

    public function test_existing_reviews_series_and_profiles_stay_visible(): void
    {
        $this->switchOn();
        $guest = $this->client()->get('/story/view/the-rabbit-hole');
        $this->assertSame(200, $guest->status);
        $this->assertStringContainsString('A review from the member.', $guest->body);
        $this->assertStringContainsString('A review from the admin.', $this->client($this->memberId)->get('/story/view/after-hours')->body);
        $this->assertSame(200, $this->client()->get('/series/view/down-the-rabbit-hole')->status);
        $this->assertSame(200, $this->client()->get('/user/view/demo-author')->status);
    }

    public function test_readers_see_a_notice_and_admins_see_a_banner(): void
    {
        $notice = 'class="readonly-notice"';
        $banner = 'class="maintenance-banner"';
        $this->assertStringNotContainsString($notice, $this->client()->get('/')->body);
        $this->switchOn();
        foreach (['default', 'classic', 'manuscript'] as $skin) {
            foreach ([null, $this->memberId] as $as) {
                $body = $this->client($as, $skin)->get('/browse')->body;
                $this->assertStringContainsString($notice, $body, $skin);
                $this->assertStringContainsString(Lang::t('posting.readonly_notice'), $body);
                $this->assertStringNotContainsString($banner, $body);
            }
            $admin = $this->client($this->adminId, $skin)->get('/browse')->body;
            $this->assertStringContainsString(Lang::t('maintenance.readonly_banner'), $admin, $skin);
            $this->assertStringNotContainsString($notice, $admin);
            $this->assertLessThan(strpos($admin, $banner), strpos($admin, 'class="skip-link"'), "$skin: the skip link comes before the banner's own link");
        }
    }

    public function test_an_admin_keeps_the_forms(): void
    {
        $this->switchOn();
        $body = $this->client($this->adminId)->get('/story/view/the-rabbit-hole')->body;
        $this->assertStringContainsString('action="/review/add', $body);
        $this->assertStringContainsString('action="/kudos/add', $body);
    }

    public function test_only_an_admin_keeps_the_series_add_form(): void
    {
        $this->db->query("UPDATE series SET membership = 'closed' WHERE id = 1");
        $form = 'action="/series/add';
        $page = '/series/view/down-the-rabbit-hole';
        $this->assertStringContainsString($form, $this->client($this->memberId)->get($page)->body, 'the owner, archive open');
        $this->switchOn();
        $this->assertStringNotContainsString($form, $this->client($this->memberId)->get($page)->body, 'the owner, read-only');
        $this->assertStringContainsString($form, $this->client($this->adminId)->get($page)->body, 'an admin, read-only');
    }

    public function test_reading_records_nothing(): void
    {
        $this->switchOn();
        $this->client($this->memberId)->get('/story/read/the-rabbit-hole/1');
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) AS n FROM reading_history WHERE user_id = ?', [$this->memberId])['n']);
        $this->client($this->memberId)->get('/messages/view/boss');
        $this->assertSame(1, (int) $this->db->one('SELECT COUNT(*) AS n FROM messages WHERE read_at IS NULL')['n']);
        $before = $this->db->all('SELECT * FROM page_stats');
        $beacon = $this->gate('GET', '/beacon/read/1/1');
        $this->assertSame('image/gif', $beacon?->headers['Content-Type']);
        $this->assertSame($before, $this->db->all('SELECT * FROM page_stats'));
        $this->assertNull($this->gate('GET', '/beacon/read/1/1', $this->adminId));
    }

    public function test_the_owner_switches_it_from_settings_and_the_caches_are_cleared(): void
    {
        $token = 'read_only_on';
        $page = $this->client($this->adminId)->get('/settings')->body;
        $this->assertStringContainsString('name="' . $token . '"', $page);
        $this->assertStringContainsString(Lang::t('settings.read_only_note'), $page);

        foreach (['1', '0'] as $value) {
            mkdir($this->root . '/static', 0775, true);
            file_put_contents($this->root . '/static/index.html', 'stale');
            $cache = new Database('sqlite:' . $this->root . '/app/cache.sqlite');
            new \Kip\Cache\PageCache($cache); // the framework's own table
            $cache->query("INSERT OR REPLACE INTO pages (key, body, headers, etag, created_at) VALUES ('stale', 'stale', '[]', 'e', ?)", [time()]);

            $data = ['section' => 'maintenance'] + ($value === '1' ? ['read_only_on' => '1'] : []);
            $this->assertSame(302, $this->client($this->adminId)->postWithToken('/settings/save', $data)->status);
            \App\Features::init($this->db, []);
            $this->assertSame($value, \App\Settings::get('read_only_on'));
            $this->assertFileDoesNotExist($this->root . '/static/index.html');
            $this->assertSame([], $cache->all('SELECT * FROM pages'));
            exec('rm -rf ' . escapeshellarg($this->root . '/static'));
        }
    }

    public function test_a_member_cannot_switch_it(): void
    {
        $this->assertSame(403, $this->client($this->memberId)->postWithToken('/settings/save', ['section' => 'maintenance', 'read_only_on' => '1'])->status);
    }

    public function test_the_front_controller_runs_the_gate(): void
    {
        $this->switchOn();
        $shared = $this->root . '/shared';
        $public = $this->root . '/public';
        mkdir($shared, 0775, true);
        mkdir($public, 0775, true);
        $router = $this->root . '/router.php';
        $env = [
            'KIP_DB_DSN' => 'sqlite:' . $this->path,
            'KIP_CACHE_DB_DSN' => 'sqlite:' . $shared . '/cache.sqlite',
            'KIP_STATIC_CACHE_DIR' => $public . '/cache',
        ];
        file_put_contents($router, '<?php '
            . 'foreach (' . var_export($env, true) . ' as $k => $v) putenv("$k=$v");'
            . 'define("KIPTION_ROOT", ' . var_export(dirname(__DIR__), true) . ');'
            . 'define("KIPTION_SHARED_DIR", ' . var_export($shared, true) . ');'
            . 'define("KIPTION_PUBLIC_DIR", ' . var_export($public, true) . ');'
            . 'require ' . var_export(dirname(__DIR__) . '/public/index.php', true) . ';');
        $port = $this->freePort();
        $server = $this->startServer($port, $public, $router);
        try {
            [$status, , $headers, $body] = $this->httpFetch($port, '/auth/register');
            $this->assertSame(403, $status);
            $this->assertSame('private, no-store', $headers['cache-control']);
            $this->assertStringContainsString(Lang::t('posting.readonly_body'), $body);
            [$status, , , $body] = $this->httpFetch($port, '/browse');
            $this->assertSame(200, $status);
            $this->assertStringContainsString('class="readonly-notice"', $body);
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }
}
