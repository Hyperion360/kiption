<?php // tests/QueryBudgetTest.php
namespace App\Tests;
use PHPUnit\Framework\Attributes\Medium;
use Kip\App;
use Kip\Database;
use Kip\Http\Request;
use Kip\Migrations\Migrator;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

#[Medium]
final class QueryBudgetTest extends TestCase
{
    private string $path = '';

    protected function setUp(): void
    {
        $this->path = \App\Tests\Support\SchemaTemplate::seededPath('kiption-budget-');
        $db = new Database('sqlite:' . $this->path);
        (new Migrator($db, \App\Tests\Support\AppLayout::migrations()))->migrate();
    }

    protected function tearDown(): void
    {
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
            'mail' => ['transport' => 'log', 'log_path' => sys_get_temp_dir() . '/kiption-budget-test.log', 'from' => 'noreply@kiption.test'],
            'uploads' => ['dir' => sys_get_temp_dir() . '/kiption-budget-upl'],
        ];
    }

    /** Guards the counter itself. With a page cache configured (the
     *  production shape) App::handle() replaces the Database's onQuery
     *  listener, so a tap set the old way reads 0 for every page and every
     *  budget assertion would pass vacuously. The PDO-level tap must still
     *  see the page's query. */
    public function test_the_counter_sees_queries_even_when_the_app_owns_the_onquery_tap(): void
    {
        $app = new App($this->config() + ['cache_db' => ['dsn' => 'sqlite::memory:', 'ttl_seconds' => 60]]);
        $db = $app->container->make(Database::class);
        $old = 0; $real = 0;
        $db->onQuery(function () use (&$old): void { $old++; });
        \App\Tests\Support\QueryTap::on($db, function () use (&$real): void { $real++; });
        $res = $app->handle(new Request('GET', '/browse', [], [], []));
        \App\Tests\Support\QueryTap::off($db);
        $this->assertSame(200, $res->status);
        $this->assertSame(0, $old, 'precondition: the app replaced the onQuery listener, which is why the PDO tap exists');
        $this->assertGreaterThan(0, $real, 'the tap saw no query on /browse: the budget assertions would pass vacuously');
    }

    #[DataProvider('pages')]
    public function test_every_page_stays_inside_the_one_query_budget(string $page): void
    {
        [$path, $query] = array_pad(explode('?', $page, 2), 2, '');
        $get = [];
        if ($query !== '') parse_str($query, $get);
        $app = new App($this->config());
        $db = $app->container->make(Database::class);
        $queries = 0;
        \App\Tests\Support\QueryTap::on($db, function () use (&$queries): void { $queries++; });
        $res = $app->handle(new Request('GET', $path, $get, [], []));
        \App\Tests\Support\QueryTap::off($db);
        $this->assertSame(200, $res->status, $page);
        $this->assertLessThanOrEqual(1, $queries, "{$page} ran {$queries} content queries, budget is 1");
    }

    /** The paged listings hold only the overflow past the profile shelf, so
     *  they need a second page to render (a page past the end redirects):
     *  one story or favorite per page, and demo-author holds two of each. */
    public function test_paged_listings_stay_inside_the_one_query_budget(): void
    {
        $db = new Database('sqlite:' . $this->path);
        $db->query("INSERT INTO favorites (user_id, story_id) SELECT u.id, s.id FROM users u, stories s WHERE u.penname = 'Demo Author' AND s.slug IN ('the-rabbit-hole', 'after-hours')");
        foreach (['/user/stories/demo-author', '/user/favorites/demo-author'] as $path) {
            $app = new App(['items_per_page' => 1] + $this->config());
            $tapped = $app->container->make(Database::class);
            $queries = 0;
            \App\Tests\Support\QueryTap::on($tapped, function () use (&$queries): void { $queries++; });
            $res = $app->handle(new Request('GET', $path, ['page' => '2'], [], []));
            \App\Tests\Support\QueryTap::off($tapped);
            $this->assertSame(200, $res->status, $path);
            $this->assertLessThanOrEqual(1, $queries, "{$path}?page=2 ran {$queries} content queries, budget is 1");
        }
    }

    /** The member home rides the same UNION ALL fold as the guest render
     *  (the 2026-10-27 review closed the last exception): the shelves, the
     *  Continue card, and the operator-block probe are arms of ONE content
     *  query, so the pinned budget is the contract's 1 for every viewer. */
    public function test_member_home_stays_inside_the_documented_one_query_budget(): void
    {
        $app = new App($this->config());
        $client = new \Kip\Testing\TestClient($app);
        $client->post('/auth/attempt', ['email' => 'beta@example.test', 'password' => 'password123']);
        $db = $app->container->make(Database::class);
        $queries = 0;
        \App\Tests\Support\QueryTap::on($db, function (string $sql) use (&$queries): void {
            if ($sql === 'SELECT password_hash FROM users WHERE id = ?' || $sql === \App\SessionGuard::SQL) return; // auth-session validation, excluded by rule
            $queries++;
        });
        $res = $client->get('/');
        \App\Tests\Support\QueryTap::off($db);
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('id="home-latest"', $res->body, 'the member render really ran the home controller');
        $this->assertLessThanOrEqual(1, $queries, "member / ran {$queries} content queries, budget is 1");
    }

    public static function pages(): array
    {
        return [['/'], ['/browse'], ['/browse/recent'], ['/feed/subscribe'],
                // C10: the recent-screen facets fold into the ONE listing
                // query as WHERE clauses; every filtered shape stays budget-1
                // (and cache-ineligible by the queryless rule).
                ['/browse/recent?filter=complete'], ['/browse/recent?filter=wip'], ['/browse/recent?filter=under10k'],
                ['/browse/recent?filter=10kto50k'], ['/browse/recent?filter=over50k'],
                // The category chip's bound facet folds into the same single
                // statement (the EXISTS probe is a bind, never a second query).
                ['/browse/recent?cat=general'],
                // Task 6: the infinite-scroll fragment renders ONLY the card
                // partial from the same ONE listing query; the query string
                // keeps every fragment cache-ineligible.
                ['/browse/recent?fragment=1'], ['/browse/recent?page=2&fragment=1'],
                ['/browse/category/general'],
                ['/story/view/the-rabbit-hole'], ['/story/read/the-rabbit-hole/1'], ['/story/read/the-rabbit-hole/3'],
                ['/story/read/after-hours/1'], // adult story, cookieless: the age-gate render is a page shape too
                // The reader fragment (comp M3): one unit rendered from the
                // SAME findStoryWithChapter query as the read page; the last
                // chapter rides the row too (the no-next shape).
                ['/story/fragment/the-rabbit-hole/1'], ['/story/fragment/the-rabbit-hole/3'],
                // The whole-work view rides the same one-query fold (finding 6:
                // the seed story backs the row; no in-file probe needed).
                ['/story/whole/the-rabbit-hole'],
                // The download reuses wholeWork for every format (finding 16:
                // a one-query render); the html variant joins pages() and the
                // epub and doc variants ride the identical query path.
                ['/story/download/the-rabbit-hole/html'],
                ['/story/download/the-rabbit-hole/doc'],
                ['/series/view/down-the-rabbit-hole'],
                // The series index: title/penname/count in ONE listing query
                // (comp nav surface; series has no feature flag, so the page
                // is always on and always budget-1).
                ['/series'],
                // The challenges surfaces (Task 3): the index's one-query listing
                // and the seeded fixture's view fold (finding 14 pins both).
                ['/challenges'], ['/challenges/view/community-challenge'],
                // The seeded about page: a real pages row so the budget row
                // exercises the actual page render, not a 404.
                ['/page/view/about'],
                // News surfaces: the seeded Welcome row (id 1 on a fresh DB)
                // backs the item row.
                ['/news'], ['/news/view/1'],
                ['/user/view/demo-author'],
                ['/browse/authors'], ['/browse/authors/b'],
                // Query-string surfaces stay budget-1 shapes (one query each) but are
                // cache-ineligible by the queryless rule: the static whitelist matches
                // paths only, so ?beta=/?sort= variants always render live.
                ['/browse/authors?beta=1'], ['/user/stories/demo-author?sort=alpha'],
                // The search fold carries the filter taxonomies AND the results
                // in ONE compound statement, query string and all. The slice-3
                // tag fields ride TagFilter inside that same compound.
                ['/search?q=wonderland'],
                ['/search?q=wonderland&tags=Slow+Burn&xtags=gore&tag[]=1&sort=updated'],
                // The filter page: the tag picker, taxonomies and the results are
                // arms of ONE compound statement, bare and fully filtered.
                ['/browse/filter'],
                ['/browse/filter?tag[]=1&xtag[]=2&status=complete&sort=words&wmin=1000&language=en'],
                // The toplists hub: all four sections ride one zero-bind compound.
                ['/top'],
                ['/feed'], ['/rss'],
                // The anchor-row feeds: ONE flat query each (the config read
                // never touches the database).
                ['/feed/author/demo-author'], ['/feed/category/general']];
    }

    public static function authPages(): array
    {
        return [['/manage'], ['/adminmembers'],
                // The delete-member page: the live-session check supplies the admin gate, and one
                // statement carries the member and the counts the card reads (betafriend is id 2).
                ['/adminmembers/remove/2'], ['/adminmembers/fields/2'], ['/story/new'], ['/story/edit/the-rabbit-hole'],
                ['/chapter/new/the-rabbit-hole'], ['/chapter/edit/the-rabbit-hole/2'],
                // C4: the member story view runs the progress-folded statement
                // (reading_history LEFT JOIN + the pct/minutes columns); the
                // member chapter read below carries the same fold plus the
                // titled TOC blob, both still one query.
                ['/story/view/the-rabbit-hole'],
                ['/story/read/the-rabbit-hole/1'],
                ['/series/new'], ['/series/edit/down-the-rabbit-hole'],
                // The contact form targets the OTHER seeded member: the shared login
                // here is demo-author, and self-contact 404s on GET (Task 8 ruling).
                ['/user/contact/betafriend'],
                ['/queue'], ['/takedown'], ['/notifications'], ['/favorites'],
                // The PM surfaces (Task 3): the inbox's pair fold and the
                // thread's anchor-row fold, each one statement; the send path
                // is a POST and never budget-bound. betafriend is the partner
                // (the shared login here is demo-author, and self-threads 404).
                ['/messages'], ['/messages/view/betafriend'],
                // The account fold's seven-branch compound, muted branch
                // included (the flag defaults on in tests): first-ever budget
                // pin for the page, landed with the Task-1 QA ruling.
                ['/account'], ['/account/settings'],
                // The author stats dashboard: the acting user (demo-author) owns
                // both seeded stories, so the row exercises the real render; the
                // four scalar subqueries ride the single own-works query.
                ['/stats']];
    }

    #[DataProvider('authPages')]
    public function test_author_pages_stay_inside_the_one_query_budget(string $page): void
    {
        $app = new App($this->config());
        $client = new \Kip\Testing\TestClient($app);
        $client->post('/auth/attempt', ['email' => 'demo@example.test', 'password' => 'password123']);
        $db = $app->container->make(Database::class);
        if ($page === '/queue') {
            $demoId = (int) $db->one('SELECT id FROM users WHERE email = ?', ['demo@example.test'])['id'];
            \App\Adminness::setRole($db, $demoId, 'moderator');
        }
        if ($page === '/manage' || str_starts_with($page, '/adminmembers')) { // the admin home and the member roster: gate, counts and recent activity in one statement
            $demoId = (int) $db->one('SELECT id FROM users WHERE email = ?', ['demo@example.test'])['id'];
            \App\Adminness::setRole($db, $demoId, 'admin');
        }
        if ($page === '/adminmembers/fields/2') { // a staff field with a value, so the data path is counted
            $db->query("INSERT INTO profile_fields (label, type, position, staff_only) VALUES ('Bibliography', 'url', 1, 1)");
            $db->query("INSERT INTO profile_field_values (user_id, field_id, value) VALUES (2, ?, 'https://example.test/')", [(int) $db->lastInsertId()]);
        }
        $queries = 0;
        \App\Tests\Support\QueryTap::on($db, function (string $sql) use (&$queries): void {
            if ($sql === 'SELECT password_hash FROM users WHERE id = ?' || $sql === \App\SessionGuard::SQL) return; // auth-session validation, excluded by rule
            if ($sql === 'INSERT INTO reading_history (user_id, story_id, last_position) VALUES (?, ?, ?)
             ON CONFLICT (user_id, story_id) DO UPDATE SET
                last_position = MAX(last_position, excluded.last_position),
                marked_at = NULL,
                updated_at = excluded.updated_at') return; // progress upsert, the logged-in read shape's extra write
            if ($sql === 'UPDATE messages SET read_at = ? WHERE recipient_id = ? AND sender_id = ? AND read_at IS NULL') return; // thread-open mark-read, the PM shape's extra write (finding 4, the reading_history precedent)
            $queries++;
        });
        $res = $client->get($page);
        \App\Tests\Support\QueryTap::off($db);
        $this->assertSame(200, $res->status, $page);
        $this->assertLessThanOrEqual(1, $queries, "{$page} ran {$queries} content queries, budget is 1");
    }

    /** A draft story reopens in the chapter editor with the story's own answers: still one content query, and no scan or temp sort in its plan. */
    public function test_a_draft_story_in_the_chapter_editor_stays_inside_the_one_query_budget(): void
    {
        $app = new App($this->config());
        $client = new \Kip\Testing\TestClient($app);
        $client->post('/auth/attempt', ['email' => 'demo@example.test', 'password' => 'password123']);
        $db = $app->container->make(Database::class);
        $db->query("UPDATE stories SET is_draft = 1, validated = 0 WHERE slug = 'the-rabbit-hole'");
        $db->query("UPDATE chapters SET is_draft = 1, validated = 0 WHERE story_id = (SELECT id FROM stories WHERE slug = 'the-rabbit-hole') AND position = 1");
        $seen = [];
        \App\Tests\Support\QueryTap::on($db, function (string $sql) use (&$seen): void {
            if ($sql === 'SELECT password_hash FROM users WHERE id = ?' || $sql === \App\SessionGuard::SQL) return;
            $seen[] = $sql;
        });
        $res = $client->get('/chapter/edit/the-rabbit-hole/1');
        \App\Tests\Support\QueryTap::off($db);
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('data-ed-mode="draft-story"', $res->body);
        $this->assertCount(1, $seen, 'the draft-story editor ran ' . count($seen) . " content queries:\n" . implode("\n", $seen));
        $plan = implode("\n", array_column($db->all('EXPLAIN QUERY PLAN ' . $seen[0], array_fill(0, substr_count($seen[0], '?'), 1)), 'detail'));
        $this->assertStringNotContainsString('TEMP B-TREE', $plan);
    }

    /** The language-filtered browse page renders its section ABOVE the categories,
     *  so its budget is 2 content queries: one categoriesWithCounts plus one
     *  storiesInLanguage (the plan text said 1, but the categories list stays on
     *  the filtered page by design; probe-verified before pinning). The query
     *  string keeps the shape cache-ineligible, which is covered elsewhere. */
    public function test_language_filtered_browse_stays_inside_its_two_query_budget(): void
    {
        $this->seedLanguageOnOneStory();
        $app = new App($this->config());
        $client = new \Kip\Testing\TestClient($app);
        $client->post('/auth/attempt', ['email' => 'demo@example.test', 'password' => 'password123']);
        $db = $app->container->make(Database::class);
        $queries = 0;
        \App\Tests\Support\QueryTap::on($db, function (string $sql) use (&$queries): void {
            if ($sql === 'SELECT password_hash FROM users WHERE id = ?' || $sql === \App\SessionGuard::SQL) return; // auth-session validation, excluded by rule
            if ($sql === 'INSERT INTO reading_history (user_id, story_id, last_position) VALUES (?, ?, ?)
             ON CONFLICT (user_id, story_id) DO UPDATE SET
                last_position = MAX(last_position, excluded.last_position),
                marked_at = NULL,
                updated_at = excluded.updated_at') return; // progress upsert, the logged-in read shape's extra write
            $queries++;
        });
        $res = $client->get('/browse', ['language' => 'en']);
        \App\Tests\Support\QueryTap::off($db);
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('Stories in en', $res->body); // the filter really engaged the listing
        $this->assertLessThanOrEqual(2, $queries, "/browse?language=en ran {$queries} content queries, budget is 2");
    }

    private function seedLanguageOnOneStory(): void
    {
        (new Database('sqlite:' . $this->path))
            ->query("UPDATE stories SET language = 'en' WHERE slug = 'the-rabbit-hole'");
    }

    /** Finding 4's Task-2 pin: a MEMBER-rendered /browse/recent with mute
     *  rows planted stays a 1-query render. The clause rides the same
     *  statement as a conditional fragment; it is never a second query. The
     *  body assertion proves the member path really engaged (the stories are
     *  gone for the muter), so the row cannot pass vacuously through the
     *  anonymous shape. */
    public function test_member_recent_listing_with_mutes_planted_stays_inside_the_one_query_budget(): void
    {
        (new Database('sqlite:' . $this->path))->query(
            'INSERT INTO muted (user_id, author_id)
             VALUES ((SELECT id FROM users WHERE penname = ?), (SELECT id FROM users WHERE penname = ?))',
            ['betafriend', 'Demo Author']
        );
        $app = new App($this->config());
        $client = new \Kip\Testing\TestClient($app);
        $client->post('/auth/attempt', ['email' => 'beta@example.test', 'password' => 'password123']);
        $db = $app->container->make(Database::class);
        $queries = 0;
        \App\Tests\Support\QueryTap::on($db, function (string $sql) use (&$queries): void {
            if ($sql === 'SELECT password_hash FROM users WHERE id = ?' || $sql === \App\SessionGuard::SQL) return; // auth-session validation, excluded by rule
            $queries++;
        });
        $res = $client->get('/browse/recent');
        \App\Tests\Support\QueryTap::off($db);
        $this->assertSame(200, $res->status);
        $this->assertStringNotContainsString('/story/view/the-rabbit-hole', $res->body, 'the muter really lost the listing rows');
        $this->assertLessThanOrEqual(1, $queries, "member /browse/recent ran {$queries} content queries, budget is 1");
    }

    /** C10's heaviest listing shape: a MEMBER render with an active filter,
     *  the mute clause, AND the progress fold (reading_history LEFT JOIN +
     *  derived read_pct) in the same single statement. The pill in the body
     *  proves the member path really engaged, so the row cannot pass
     *  vacuously through the anonymous shape. */
    public function test_member_recent_listing_with_filter_and_progress_stays_inside_the_one_query_budget(): void
    {
        (new Database('sqlite:' . $this->path))->query(
            'INSERT INTO reading_history (user_id, story_id, last_position)
             VALUES ((SELECT id FROM users WHERE penname = ?), (SELECT id FROM stories WHERE slug = ?), 2)',
            ['betafriend', 'the-rabbit-hole']
        );
        $app = new App($this->config());
        $client = new \Kip\Testing\TestClient($app);
        $client->post('/auth/attempt', ['email' => 'beta@example.test', 'password' => 'password123']);
        $db = $app->container->make(Database::class);
        $queries = 0;
        \App\Tests\Support\QueryTap::on($db, function (string $sql) use (&$queries): void {
            if ($sql === 'SELECT password_hash FROM users WHERE id = ?' || $sql === \App\SessionGuard::SQL) return; // auth-session validation, excluded by rule
            $queries++;
        });
        $res = $client->get('/browse/recent', ['filter' => 'under10k']);
        \App\Tests\Support\QueryTap::off($db);
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('continue-pill', $res->body, 'the progress fold really engaged');
        $this->assertLessThanOrEqual(1, $queries, "member filtered /browse/recent ran {$queries} content queries, budget is 1");
    }

    /** The chip task's heaviest listing shape: a MEMBER render with a bound
     *  cat (the EXISTS probe) AND the progress fold in the same single
     *  statement. The pill proves the member path really engaged; the chip
     *  row decoding from cats_blob proves the fold really engaged; neither
     *  may cost a second query. */
    public function test_member_recent_listing_with_cat_and_progress_stays_inside_the_one_query_budget(): void
    {
        (new Database('sqlite:' . $this->path))->query(
            'INSERT INTO reading_history (user_id, story_id, last_position)
             VALUES ((SELECT id FROM users WHERE penname = ?), (SELECT id FROM stories WHERE slug = ?), 2)',
            ['betafriend', 'the-rabbit-hole']
        );
        $app = new App($this->config());
        $client = new \Kip\Testing\TestClient($app);
        $client->post('/auth/attempt', ['email' => 'beta@example.test', 'password' => 'password123']);
        $db = $app->container->make(Database::class);
        $queries = 0;
        \App\Tests\Support\QueryTap::on($db, function (string $sql) use (&$queries): void {
            if ($sql === 'SELECT password_hash FROM users WHERE id = ?' || $sql === \App\SessionGuard::SQL) return; // auth-session validation, excluded by rule
            $queries++;
        });
        $res = $client->get('/browse/recent', ['cat' => 'general']);
        \App\Tests\Support\QueryTap::off($db);
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('continue-pill', $res->body, 'the progress fold really engaged');
        $this->assertStringContainsString('<a class="chip is-active" href="/browse/recent?cat=general" aria-current="true">General</a>', $res->body, 'the category chip really rendered from the fold');
        $this->assertLessThanOrEqual(1, $queries, "member cat-filtered /browse/recent ran {$queries} content queries, budget is 1");
    }
    /** Task 6's fragment shape of the same fold: a MEMBER fragment render
     *  (?fragment=1) carries the mute clause AND the progress pill in the
     *  card partial, still from the ONE listing query. The pill in the
     *  fragment body proves the member path engaged (no vacuous guest pass);
     *  the query string keeps the fragment cache-ineligible. */
    public function test_member_recent_fragment_with_progress_stays_inside_the_one_query_budget(): void
    {
        (new Database('sqlite:' . $this->path))->query(
            'INSERT INTO reading_history (user_id, story_id, last_position)
             VALUES ((SELECT id FROM users WHERE penname = ?), (SELECT id FROM stories WHERE slug = ?), 2)',
            ['betafriend', 'the-rabbit-hole']
        );
        $app = new App($this->config());
        $client = new \Kip\Testing\TestClient($app);
        $client->post('/auth/attempt', ['email' => 'beta@example.test', 'password' => 'password123']);
        $db = $app->container->make(Database::class);
        $queries = 0;
        \App\Tests\Support\QueryTap::on($db, function (string $sql) use (&$queries): void {
            if ($sql === 'SELECT password_hash FROM users WHERE id = ?' || $sql === \App\SessionGuard::SQL) return; // auth-session validation, excluded by rule
            $queries++;
        });
        $res = $client->get('/browse/recent', ['page' => '1', 'fragment' => '1']);
        \App\Tests\Support\QueryTap::off($db);
        $this->assertSame(200, $res->status);
        $this->assertStringNotContainsString('<html', $res->body, 'the fragment really is the card partial');
        $this->assertStringContainsString('continue-pill', $res->body, 'the progress fold really engaged');
        $this->assertLessThanOrEqual(1, $queries, "member /browse/recent fragment ran {$queries} content queries, budget is 1");
    }

    /** The reader fragment's heaviest shape (comp M3): a MEMBER render of
     *  /story/fragment carries the reading-history and bookmarks folds and
     *  stamps the kudos token, all from the ONE findStoryWithChapter query.
     *  NO reading_history exclusion runs here: unlike the read page, the
     *  fragment records NO progress (an append is not a chapter open), and
     *  the empty table proves the member path really engaged without the
     *  write the page shape would have made. */
    public function test_member_story_fragment_stays_inside_the_one_query_budget_and_writes_no_progress(): void
    {
        $app = new App($this->config());
        $client = new \Kip\Testing\TestClient($app);
        $client->post('/auth/attempt', ['email' => 'beta@example.test', 'password' => 'password123']);
        $db = $app->container->make(Database::class);
        $queries = 0;
        \App\Tests\Support\QueryTap::on($db, function (string $sql) use (&$queries): void {
            if ($sql === 'SELECT password_hash FROM users WHERE id = ?' || $sql === \App\SessionGuard::SQL) return; // auth-session validation, excluded by rule
            $queries++;
        });
        $res = $client->get('/story/fragment/the-rabbit-hole/2');
        \App\Tests\Support\QueryTap::off($db);
        $this->assertSame(200, $res->status);
        $this->assertStringNotContainsString('<html', $res->body, 'the fragment really is the unit partial');
        $this->assertStringContainsString('name="_token"', $res->body, 'the member kudos form proves the member path engaged');
        $this->assertLessThanOrEqual(1, $queries, "member /story/fragment ran {$queries} content queries, budget is 1");
        $this->assertSame(0, (int) (new Database('sqlite:' . $this->path))->one('SELECT COUNT(*) c FROM reading_history')['c'],
            'the fragment render recorded no reading progress');
    }
}
