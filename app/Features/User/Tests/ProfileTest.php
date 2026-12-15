<?php // app/Features/User/Tests/ProfileTest.php
namespace App\Features\User\Tests;
use PHPUnit\Framework\Attributes\Medium;
use Kip\App;
use Kip\Database;
use Kip\Migrations\Migrator;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

#[Medium]
final class ProfileTest extends TestCase
{
    private string $path = '';
    private Database $db;
    private App $app;

    protected function setUp(): void
    {
        $this->path = \App\Tests\Support\SchemaTemplate::seededPath('kiption-prof-');
        $this->db = new Database('sqlite:' . $this->path);
        (new Migrator($this->db, \App\Tests\Support\AppLayout::migrations()))->migrate();
        $this->app = $this->newApp();
    }

    protected function tearDown(): void
    {
        @unlink($this->path); @unlink($this->path . '-wal'); @unlink($this->path . '-shm');
    }

    private function newApp(): App
    {
        return new App($this->configFor());
    }

    private function configFor(): array
    {
        return [
            'app_dir' => dirname(__DIR__, 4) . '/app',
            'env' => 'prod',
            'views' => dirname(__DIR__, 4) . '/app/views',
            'db' => ['dsn' => 'sqlite:' . $this->path],
            'log_db' => ['dsn' => 'sqlite::memory:'],
            'mail' => ['transport' => 'log', 'log_path' => tempnam(sys_get_temp_dir(), 'kiption-prof-mail-') . '.log', 'from' => 'noreply@localhost'],
            'uploads' => ['dir' => sys_get_temp_dir() . '/kiption-prof-upl'],
            'site_name' => 'Kiption', 'base_url' => 'https://archive.example',
        ];
    }

    /** The factory keeps the App instance as $this->app: TestClient drives
     *  App::handle directly, which bypasses the static cache entirely (plan
     *  review finding 3); drive $this->app->handle(new Request(...)) when a
     *  request needs explicit cookies or a cache roundtrip. */
    private function client(?int $as = null): TestClient
    {
        $this->app = $this->newApp();
        $client = new TestClient($this->app);
        return $as === null ? $client : $client->actingAs($as);
    }

    private function authorId(): int
    {
        return (int) $this->db->one("SELECT id FROM users WHERE penname = 'Demo Author'")['id'];
    }

    private function memberId(): int
    {
        return (int) $this->db->one("SELECT id FROM users WHERE penname = 'betafriend'")['id'];
    }

    public function test_profile_renders_public_data(): void
    {
        $res = $this->client()->get('/user/view/demo-author');
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('Demo Author', $res->body);
        // the stories sit on the profile itself, linked by an in-page anchor
        $this->assertStringContainsString('id="stories"', $res->body);
        $this->assertStringNotContainsString('href="#stories"', $res->body, 'one target needs no jump link');
        $this->assertStringContainsString('The Rabbit Hole', $res->body);
        $this->assertStringContainsString('After Hours', $res->body);
        // no favorites yet: no empty section, no dead anchor
        $this->assertStringNotContainsString('id="favorites"', $res->body);
        $this->assertStringNotContainsString('href="#favorites"', $res->body);
        $this->assertStringNotContainsString('demo@example.test', $res->body); // email never leaks
    }

    public function test_hcard_url_sits_on_the_name_link_to_the_canonical_profile(): void
    {
        $body = $this->client()->get('/user/view/demo-author')->body;
        $this->assertMatchesRegularExpression('#<h1 class="p-name"><a class="u-url" href="/user/view/demo-author">Demo Author</a></h1>#', $body);
        $this->assertSame(1, substr_count($body, 'u-url'), 'the one u-url is the name link');
    }

    public function test_jump_links_need_two_targets(): void
    {
        $this->client($this->authorId())->postWithToken('/favorites/toggle/the-rabbit-hole', []);
        $both = $this->client()->get('/user/view/demo-author')->body;
        $this->assertStringContainsString('href="#stories"', $both);
        $this->assertStringContainsString('href="#favorites"', $both);
    }

    public function test_zero_counts_are_hidden(): void
    {
        $body = $this->client()->get('/user/view/betafriend')->body;
        $this->assertStringNotContainsString('0 works', $body);
        $this->assertStringNotContainsString('0 series', $body);
        $this->assertStringContainsString('Member since', $body);
        $this->assertStringContainsString('2 works', $this->client()->get('/user/view/demo-author')->body);
    }

    public function test_profile_with_nothing_to_show_has_an_empty_state(): void
    {
        $body = $this->client()->get('/user/view/betafriend')->body;
        $this->assertStringContainsString('class="profile-empty"', $body);
        $this->assertStringNotContainsString('class="profile-empty"', $this->client()->get('/user/view/demo-author')->body);
    }

    public function test_the_middle_dot_stays_with_the_fact_before_it(): void
    {
        $body = $this->client()->get('/user/view/demo-author')->body;
        $this->assertStringNotContainsString('</span> · <span class="fact">', $body);
        $this->assertMatchesRegularExpression('#<span class="fact">[^<]*[^<\s] ·</span> <span class="fact">#', $body);
    }

    public function test_paged_listings_link_back_to_the_profile(): void
    {
        $app = new App(['items_per_page' => 1] + $this->configFor());
        $page2 = (new TestClient($app))->get('/user/stories/demo-author', ['page' => '2'])->body;
        $this->assertStringContainsString('class="back-link" href="/user/view/demo-author"', $page2);
        $this->assertStringContainsString('Back to Demo Author&#039;s Profile', $page2);
    }

    public function test_contact_shows_on_other_profiles_but_not_your_own(): void
    {
        $me = $this->client($this->memberId());
        $this->assertStringContainsString('href="/user/contact/demo-author"', $me->get('/user/view/demo-author')->body);
        $this->assertStringNotContainsString('href="/user/contact/betafriend"', $me->get('/user/view/betafriend')->body, 'writing to yourself led to a 404');
    }

    public function test_newer_on_page_two_goes_straight_to_the_profile_shelf(): void
    {
        // Page one with no sort is a 301 to the profile, so the link skips the hop.
        $fan = $this->client($this->memberId());
        $fan->postWithToken('/favorites/toggle/the-rabbit-hole', []);
        $fan->postWithToken('/favorites/toggle/after-hours', []);
        $app = new App(['items_per_page' => 1] + $this->configFor());
        $stories = (new TestClient($app))->get('/user/stories/demo-author', ['page' => '2'])->body;
        $this->assertStringContainsString('href="/user/view/demo-author#stories" rel="prev"', $stories);
        $favs = (new TestClient($app))->get('/user/favorites/betafriend', ['page' => '2'])->body;
        $this->assertStringContainsString('href="/user/view/betafriend#favorites" rel="prev"', $favs);
    }

    public function test_unpaged_listings_redirect_to_the_profile(): void
    {
        $stories = $this->client()->get('/user/stories/demo-author');
        $this->assertSame(301, $stories->status);
        $this->assertSame('/user/view/demo-author#stories', $stories->headers['Location'] ?? '');
        $favs = $this->client()->get('/user/favorites/betafriend');
        $this->assertSame(301, $favs->status);
        $this->assertSame('/user/view/betafriend#favorites', $favs->headers['Location'] ?? '');
        $this->assertSame(404, $this->client()->get('/user/stories/nobody-here')->status, 'a missing profile is a 404, not a redirect to one');
    }

    public function test_tracking_params_and_page_one_still_redirect_to_the_profile(): void
    {
        foreach ([['utm_source' => 'newsletter'], ['page' => '1'], ['page' => 'junk']] as $query) {
            $res = $this->client()->get('/user/stories/demo-author', $query);
            $this->assertSame(301, $res->status, http_build_query($query));
            $this->assertSame('/user/view/demo-author#stories', $res->headers['Location'] ?? '');
        }
        // a permanent redirect still expires, so a later change reaches browsers
        $this->assertSame('public, max-age=86400', $res->headers['Cache-Control'] ?? '');
        $this->assertSame(200, $this->client()->get('/user/stories/demo-author', ['sort' => 'alpha'])->status, 'a sort choice still renders');
    }

    public function test_a_listing_file_left_from_before_is_never_served(): void
    {
        // The listings used to be cached as static files. A file an older
        // release left on disk must not answer in place of the redirect, and a
        // purge still clears it.
        $dir = sys_get_temp_dir() . '/kiption-prof-old-' . uniqid('', true);
        $old = $dir . '/user/stories/demo-author/index.html';
        @mkdir(dirname($old), 0775, true);
        file_put_contents($old, 'old listing');
        $cache = new \App\StaticCache\Cache($dir);
        $this->assertNull($cache->serve(new \Kip\Http\Request('GET', '/user/stories/demo-author', [], [], [])));
        $this->assertNull($cache->fileFor('/user/favorites/demo-author'));
        $cache->purgeUser('demo-author');
        $this->assertFileDoesNotExist($old);
    }

    public function test_pager_links_keep_a_sort_that_differs_from_the_default(): void
    {
        \App\Features::init($this->db, []);
        \App\Settings::put('default_sort', 'alpha');
        $app = new App(['items_per_page' => 1] + $this->configFor());
        $profile = (new TestClient($app))->get('/user/view/demo-author', ['sort' => 'recent'])->body;
        $this->assertStringContainsString('href="/user/stories/demo-author?page=2&amp;sort=recent"', $profile);
        $listing = (new TestClient($app))->get('/user/stories/demo-author', ['page' => '2', 'sort' => 'recent'])->body;
        $this->assertStringContainsString('href="/user/stories/demo-author?sort=recent&amp;page=1"', $listing, 'the listing pager carries the sort too');
    }

    public function test_a_coauthored_story_sits_on_the_coauthors_profile(): void
    {
        $this->db->query("INSERT INTO coauthors (story_id, user_id) VALUES ((SELECT id FROM stories WHERE slug = 'the-rabbit-hole'), ?)", [$this->memberId()]);
        $body = $this->client()->get('/user/view/betafriend')->body;
        $this->assertStringContainsString('id="stories"', $body);
        $this->assertStringContainsString('The Rabbit Hole', $body);
        $this->assertStringNotContainsString('After Hours', $body, 'only the stories this member wrote or cowrote');
    }

    public function test_profile_shows_favorites_shelf(): void
    {
        $fan = $this->client($this->memberId());
        $fan->postWithToken('/favorites/toggle/the-rabbit-hole', []);
        $body = $this->client()->get('/user/view/betafriend')->body;
        $this->assertStringContainsString('id="favorites"', $body);
        $this->assertStringNotContainsString('href="#favorites"', $body, 'one target needs no jump link');
        $this->assertStringContainsString('The Rabbit Hole', $body);
    }

    public function test_profile_without_about_text_is_noindex_follow(): void
    {
        $res = $this->app->handle(new \Kip\Http\Request('GET', '/user/view/demo-author', [], [], []));
        $this->assertStringContainsString('name="robots" content="noindex, follow"', $res->body);
        // meta only: a robots header would keep the page out of the static cache
        $this->assertArrayNotHasKey('X-Robots-Tag', $res->headers);
        $this->db->query("UPDATE users SET bio = '   ' WHERE id = ?", [$this->authorId()]);
        $this->assertStringContainsString('content="noindex, follow"', $this->client()->get('/user/view/demo-author')->body, 'whitespace is not about text');
        $this->db->query("UPDATE users SET bio = 'Writes about rabbits and late trains.' WHERE id = ?", [$this->authorId()]);
        $body = $this->client()->get('/user/view/demo-author')->body;
        $this->assertStringNotContainsString('name="robots"', $body);
        $this->assertStringContainsString('content="Writes about rabbits and late trains."', $body);
    }

    public function test_more_link_appears_past_one_page(): void
    {
        $app = new App(['items_per_page' => 1] + $this->configFor());
        $body = (new TestClient($app))->get('/user/view/demo-author')->body;
        $this->assertStringContainsString('href="/user/stories/demo-author?page=2"', $body);
        $page2 = (new TestClient($app))->get('/user/stories/demo-author', ['page' => '2']);
        $this->assertSame(200, $page2->status);
        $this->assertStringContainsString('noindex, follow', $page2->body);
        $this->assertSame('noindex, follow', $page2->headers['X-Robots-Tag'] ?? '');
    }

    public function test_stories_tab_lists_validated_works(): void
    {
        // one per page, A to Z: page 1 holds the first work, page 2 the next
        $app = new App(['items_per_page' => 1] + $this->configFor());
        $this->assertStringContainsString('After Hours', (new TestClient($app))->get('/user/stories/demo-author', ['sort' => 'alpha'])->body);
        $this->assertStringContainsString('The Rabbit Hole', (new TestClient($app))->get('/user/stories/demo-author', ['page' => '2', 'sort' => 'alpha'])->body);
    }

    public function test_favorites_tab_lists_public_shelf(): void
    {
        $fan = $this->client($this->memberId());
        $fan->postWithToken('/favorites/toggle/the-rabbit-hole', []);
        $fan->postWithToken('/favorites/toggle/after-hours', []);
        $app = new App(['items_per_page' => 1] + $this->configFor());
        $body = (new TestClient($app))->get('/user/favorites/betafriend', ['page' => '2'])->body;
        $this->assertStringContainsString('The Rabbit Hole', $body);
    }

    public function test_profile_pages_cache_and_purge(): void
    {
        // StaticCacheTest idiom (finding 3): fill via a real render, then purge.
        $dir = sys_get_temp_dir() . '/kiption-prof-cache-' . uniqid('', true);
        $cache = new \App\StaticCache\Cache($dir);
        $req = new \Kip\Http\Request('GET', '/user/view/demo-author', [], [], []);
        $cache->maybeStore($req, $this->app->handle($req));
        $this->assertNotNull($cache->serve($req));
        $cache->purgeUser('demo-author');
        $this->assertNull($cache->serve($req));
        // the through-controller wiring (purgeStory's authorSlug on chapter publish)
        // is exercised live in Task 9's ad-hoc-server smoke.
    }

    public function test_unknown_or_locked_profile_404s(): void
    {
        $this->assertSame(404, $this->client()->get('/user/view/ghost')->status);
    }

    public function test_directory_lists_members_with_links(): void
    {
        $res = $this->client()->get('/browse/authors');
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('href="/user/view/demo-author"', $res->body);
        $this->assertStringContainsString('Beta Reader', $res->body); // betafriend badge
        $this->assertStringContainsString('href="/user/view/betafriend"', $res->body);
    }

    public function test_directory_letter_filter_and_beta_filter(): void
    {
        $this->assertStringContainsString('betafriend', $this->client()->get('/browse/authors/b')->body);
        $this->assertStringNotContainsString('demo-author', $this->client()->get('/browse/authors/b')->body);
        $beta = $this->client()->get('/browse/authors', ['beta' => '1'])->body;
        $this->assertStringContainsString('betafriend', $beta);
        $this->assertStringNotContainsString('/user/view/demo-author"', $beta);
        $this->assertStringContainsString('noindex', $this->client()->get('/browse/authors', ['beta' => '1'])->body); // faceted
    }

    public function test_directory_junk_letter_coerces(): void
    {
        $this->assertSame(200, $this->client()->get('/browse/authors/zz9')->status); // arity 404s zz9? one arg only: 200 with coerced 'z'
    }

    public function test_directory_cacheable(): void
    {
        $dir = sys_get_temp_dir() . '/kiption-dir-cache-' . uniqid('', true);
        $cache = new \App\StaticCache\Cache($dir);
        $req = new \Kip\Http\Request('GET', '/browse/authors', [], [], []);
        $res = $this->app->handle($req);
        $this->assertSame(200, $res->status);
        $cache->maybeStore($req, $res);
        $this->assertNotNull($cache->serve($req));
        $cache->purgeAuthors();
        $this->assertNull($cache->serve($req));
    }

    // Regression: a page past the end said "No stories yet." under an author
    // with stories, with a pager to the page before it. Found by /qa on 2026-12-01.
    public function test_a_page_past_the_end_goes_back_to_the_profile_section(): void
    {
        foreach (['/user/stories/demo-author' => 'stories', '/user/favorites/demo-author' => 'favorites'] as $path => $section) {
            $res = $this->app->handle(new \Kip\Http\Request('GET', $path, ['page' => '99'], [], []));
            // 302: the page can fill again as the shelf grows
            $this->assertSame(302, $res->status, $path);
            $this->assertSame('/user/view/demo-author#' . $section, $res->headers['Location'] ?? '');
        }
    }

    // Regression: the listing named the unpaged URL, a 301, as its canonical.
    // Found by /qa on 2026-12-01.
    public function test_a_paged_listing_is_its_own_canonical(): void
    {
        $app = new App(['items_per_page' => 1] + $this->configFor());
        $body = (new TestClient($app))->get('/user/stories/demo-author', ['page' => '2', 'sort' => 'alpha'])->body;
        $this->assertMatchesRegularExpression('#<link rel="canonical" href="[^"]*/user/stories/demo-author\?page=2">#', $body);
    }

    public function test_hostile_page_param_stays_an_int(): void
    {
        // the offset guard keeps the LIMIT/OFFSET binds integral (a float there
        // would TypeError the repository into a 500)
        $res = $this->app->handle(new \Kip\Http\Request('GET', '/user/stories/demo-author', ['page' => '99999999999999999999'], [], []));
        $this->assertSame(302, $res->status);
    }
}
