<?php // app/src/StaticCache/Cache.php
namespace App\StaticCache;
use Kip\Http\{Request, Response};

final class Cache
{
    private const MARKER = '.maintenance-purged';
    /** What browsers see on a cacheable page: keep it, but ask first. The ETag
     *  makes the asking a cheap 304, and an owner's edit shows on the next load. */
    public const PUBLIC_CC = 'public, no-cache';
    /** The edge's own lifetime. Cloudflare reads Cloudflare-CDN-Cache-Control
     *  first and strips it; other CDNs read CDN-Cache-Control. Browsers never
     *  see it, so the edge keeps its copy until a purge while browsers revalidate. */
    private const EDGE_CC = 'public, max-age=14400';
    private const FEED_CC = 'public, max-age=300, s-maxage=3600';

    public function __construct(private string $dir) {}

    /** The configured cache directory: config first (KIP_STATIC_CACHE_DIR),
     *  the app tree's public/cache as the fallback. Every write path resolves
     *  the directory through these two statics and never guesses it: a purge
     *  against the fallback while pages are served from the configured
     *  directory leaves them stale. */
    public static function configuredDir(\Kip\App $app): string
    {
        return (string) (($app->config('static_cache', []) ?? [])['dir'] ?? dirname(__DIR__, 3) . '/public/cache');
    }

    public static function configured(\Kip\App $app): self
    {
        return new self(self::configuredDir($app));
    }

    /** Route shapes this layer may serve and fill. Mirrors the router's own
     *  segment whitelist; anything else maps to null and is never cached.
     *  The marketing top paths fold in from TopPaths (the one map). */
    public function fileFor(string $path): ?string
    {
        if (!preg_match('#^/(?:[a-z0-9_-]+(?:/[a-z0-9_-]+)*)?$#', $path)) return null;
        $marketing = implode('|', array_map(
            static fn(string $p): string => preg_quote($p, '#'), \App\Marketing\TopPaths::MAP));
        if (!preg_match('#^(?:/|/browse|/browse/recent|/browse/authors|/browse/authors/[a-z0-9]|/browse/category/[a-z0-9-]+|/story/view/[a-z0-9-]+|/story/read/[a-z0-9-]+(?:/[1-9][0-9]{0,8})?|/series|/series/view/[a-z0-9-]+|/lists/view/[a-z0-9-]+|/challenges|/challenges/view/[a-z0-9-]+|/user/view/[a-z0-9_-]+|/page/view/[a-z0-9-]+|/news|/news/view/[1-9][0-9]{0,8}|/top|' . $marketing . ')$#', $path)) return null;
        $prefix = $path === '/' ? '' : $path;   // '/' must not become '//'
        return $this->dir . $prefix . '/index.html';
    }

    /** $allowHead widens the method rule to HEAD for the 304 branches only:
     *  a 304 carries no body and never fills a store, so a HEAD poll is as
     *  safe as a GET revalidation; a 200 stays GET-only (the file cache
     *  fills from bodies, and a HEAD 200 has none). */
    public function isCacheable(Request $request, bool $allowHead = false): bool
    {
        return ($request->method === 'GET' || ($allowHead && $request->method === 'HEAD'))
            && $request->get === []
            && $request->cookies === []
            && $this->fileFor($request->path) !== null;
    }

    /** Serve a cached hit without booting App. Null = miss (caller falls through).
     *  A HIT is by definition a response this layer stored, so it leaves the
     *  origin carrying the shared-cache header (the CDN seam). */
    public function serve(Request $request): ?Response
    {
        if (!$this->isCacheable($request)) return null;
        $file = $this->fileFor($request->path);
        if ($file === null) return null;
        $body = @file_get_contents($file); // the read is the check: a purge between
        if ($body === false) return null;  // is_file and read yields a miss, not an empty HIT
        // The front controller sends a HIT without booting App, so the ETag and
        // the 304 for a revalidating browser are answered here.
        $etag = '"' . hash('sha256', $body) . '"';
        $headers = ['Cache-Control' => self::PUBLIC_CC, 'ETag' => $etag] + self::edgeHeaders();
        if (self::etagMatches($request->header('if-none-match'), $etag)) return new Response('', 304, $headers);
        return new Response($body, 200, ['X-Static-Cache' => 'HIT'] + $headers);
    }

    /** @return array<string, string> */
    public static function edgeHeaders(): array
    {
        return ['Cloudflare-CDN-Cache-Control' => self::EDGE_CC, 'CDN-Cache-Control' => self::EDGE_CC];
    }

    /** If-None-Match is a comma-separated list; weak and strong tags compare equal here. */
    private static function etagMatches(?string $sent, string $etag): bool
    {
        if ($sent === null || $sent === '') return false;
        foreach (explode(',', $sent) as $member) {
            $member = trim($member);
            if ($member === '*' || (str_starts_with($member, 'W/') ? substr($member, 2) : $member) === $etag) return true;
        }
        return false;
    }

    /** The one place a response gets its Cache-Control: the policy
     *  cacheControlFor() decides (or the feed's, or private), and the CDN lifetime
     *  headers only beside the public page policy. $static is null when the page
     *  cache is off. The front controller stamps every sent response with this. */
    public static function stamp(?self $static, Request $request, Response $response): Response
    {
        $cc = $static?->cacheControlFor($request, $response) ?? self::feedControl($request, $response) ?? self::lookControl($request, $response) ?? 'private, no-store';
        $response = $response->withHeader('Cache-Control', $cc);
        if ($cc === self::PUBLIC_CC) {
            foreach (self::edgeHeaders() as $name => $value) $response = $response->withHeader($name, $value);
        }
        return $response;
    }

    /** The Cache-Control a response deserves, decided at the one seam that
     *  knows store eligibility: a response this layer would store carries the
     *  page cache's shared bound, a 304 freshening a storable page repeats
     *  that same bound, the syndication XML carries its own bounded public
     *  lifetime (feedControl), and every other response is private and
     *  uncacheable. Single predicate, shared with maybeStore, so the file
     *  layer and the header can never disagree. The front controller stamps
     *  the returned value on every send path. */
    public function cacheControlFor(Request $request, Response $response): string
    {
        if ($response->status !== 304 && $this->storable($request, $response)) return self::PUBLIC_CC;
        if ($response->status === 304
            && $this->isCacheable($request, allowHead: true)
            && self::headersShareable($response)) {
            // A 304 repeats the stored 200's policy: RFC 9111 4.3.4 has
            // caches update the stored entry's headers from the 304's, so a
            // revalidation stamped no-store evicts the very entry it
            // freshens. GET or HEAD: a 304 carries no body and never fills
            // a store, so a HEAD poll (feed readers and monitors use them)
            // must keep the CDN entry alive exactly like a GET
            // revalidation. The remaining guards mirror storable()'s.
            return self::PUBLIC_CC;
        }
        return self::feedControl($request, $response) ?? self::lookControl($request, $response) ?? 'private, no-store';
    }

    /** The syndication XML's Cache-Control: the one app-served response shape
     *  a shared cache may hold. Every feed renders the same bytes for every
     *  reader (the queries select only validated, unrestricted, post-password
     *  rows and read no session state), and readers poll on their own
     *  schedule and revalidate with the ETag, so the browser window stays
     *  short while a CDN may hold the document for an hour. /feed/subscribe
     *  is a personalized HTML page and stays out; a non-200/304 and a
     *  Set-Cookie never ride a shared cache. Null = not a feed shape. */
    public static function feedControl(Request $request, Response $response): ?string
    {
        // Method by status: a 200 is GET-only (Kip strips a HEAD's body
        // after the ETag is computed, so a HEAD 200 carries no bytes and
        // must never ride the public lifetime), while a 304 may also answer
        // a HEAD poll: it only repeats the stored GET's policy and never
        // fills a store. Kip answers a reader's If-None-Match on a feed 200
        // with a 304, RFC 9111 has the 304 repeat the stored response's
        // Cache-Control, and the fallback would otherwise flip the stored
        // entry to no-store on the first revalidation.
        $methodOk = $response->status === 304
            ? in_array($request->method, ['GET', 'HEAD'], true)
            : $request->method === 'GET';
        if (!$methodOk
            || !in_array($response->status, [200, 304], true)
            || preg_match('#^/(?:feed(?:/(?:category/[a-z0-9-]+|author/[a-z0-9_-]+))?|rss)$#', $request->path) !== 1) {
            return null;
        }
        if (!self::headersShareable($response)) return null;
        return self::FEED_CC;
    }

    /** The owner stylesheet's own Cache-Control, kept as the route set it: the
     *  one app-served response whose lifetime the app decides (a year when the
     *  address carries the current revision, five minutes otherwise). Every
     *  reader gets the same bytes. Only a cookieless 200 to GET or HEAD on
     *  exactly /look/css whose header already names a public lifetime keeps
     *  it; anything else falls back to private. Null = not that shape. */
    public static function lookControl(Request $request, Response $response): ?string
    {
        if (!in_array($request->method, ['GET', 'HEAD'], true)
            || $response->status !== 200
            || $request->path !== '/look/css'
            || !self::headersShareable($response)) {
            return null;
        }
        $cc = (string) ($response->headers['Cache-Control'] ?? '');
        return preg_match('/^public, max-age=\d{1,9}(, immutable)?$/D', $cc) === 1 ? $cc : null;
    }

    /** The header shape every public policy demands, shared by the store
     *  predicate and both 304 branches: a response that starts a session
     *  (Set-Cookie) is personalized, and a page barred from indexing is not
     *  worth holding anywhere. Only the indexing directives withhold (the
     *  framework PageCache's stance, plus 'none', which is their exact
     *  synonym): other robots directives such as max-snippet or noimageindex
     *  do not personalize a response. Name-based, any casing: no guard may
     *  depend on a writer's spelling of the header (the list-valued scan's
     *  same stance). */
    private static function headersShareable(Response $response): bool
    {
        foreach (array_keys($response->headers) as $h) {
            if (strcasecmp((string) $h, 'set-cookie') === 0) return false;
            if (strcasecmp((string) $h, 'x-robots-tag') === 0) {
                foreach ((array) ($response->headers[$h] ?? []) as $leaf) {
                    $directives = strtolower((string) $leaf);
                    if (str_contains($directives, 'noindex') || str_contains($directives, 'none')) {
                        return false; // nothing worth indexing, nothing worth caching
                    }
                }
            }
        }
        return true;
    }

    /** The store predicate: exactly the responses maybeStore may fill with,
     *  which is exactly the responses the public page policy may name. 200
     *  only: a 304 freshens a held entry but never fills one (its body is
     *  empty; cacheControlFor carries its policy separately). */
    private function storable(Request $request, Response $response): bool
    {
        if (!$this->isCacheable($request)) return false;
        if ($response->status !== 200) return false;
        return self::headersShareable($response);
    }

    /** Fill after a successful anonymous render. Refuses anything that could
     *  poison the anonymous variant: non-200, Set-Cookie, or a request that
     *  was not cookieless/queryless/whitelisted to begin with. Known window,
     *  accepted by design: a guest render that started before a write's
     *  purge can finish after it and re-store pre-write bytes. Write paths
     *  heal on the next write to the same keys; the delete path closes the
     *  forever-stale version of this window with a deferred re-purge
     *  (StoryController::delete, App::defer) that runs after its response
     *  is sent. */
    public function maybeStore(Request $request, Response $response): void
    {
        if (!$this->storable($request, $response)) return;
        $file = $this->fileFor($request->path);
        if ($file === null) return;
        @mkdir(dirname($file), 0775, true);
        $tmp = $file . '.' . uniqid('', true) . '.tmp';
        if (file_put_contents($tmp, $response->body) !== false) {
            @rename($tmp, $file); // atomic swap; readers never see a torn file
        }
        if (is_file($tmp)) @unlink($tmp);
    }

    public function purgeAll(): void
    {
        $marker = $this->dir . '/' . self::MARKER;
        foreach (glob($this->dir . '/*') ?: [] as $entry) {
            is_dir($entry) ? exec('rm -rf ' . escapeshellarg($entry)) : @unlink($entry);
        }
        @mkdir($this->dir, 0775, true);
        if (is_file($marker)) touch($marker); // keep marker semantics across purge
    }

    /** Purge a story's pages plus the collection pages its updates affect.
     *  $categorySlugs are the story's categories (caller reads them from the
     *  DB before deleting/changing the row). $seriesSlugs are the confirmed
     *  series containing it and $authorProfileSlug the author's profile key (or a list: the author and
     *  every coauthor):
     *  a member story changing refreshes its series pages and the author's
     *  profile pages (the master plan's invalidation contract). $listSlugs
     *  are the PUBLIC reading lists containing the story (finding 4's rider:
     *  the caller looks them up before the write lands here, Cache stays
     *  DB-free): a listed story flipping restricted or deleting must not
     *  leave a stale guest-cached list (the restricted lesson). */
    public function purgeStory(string $slug, array $categorySlugs, array $seriesSlugs = [], string|array $authorProfileSlug = '', array $listSlugs = [], array $challengeSlugs = []): void
    {
        foreach (['/story/view/' . $slug, '/browse', '/browse/recent', '/series', '/'] as $p) {
            // /series rides the list (the /browse/recent rider's twin): the
            // index's counts move whenever any story's visibility does.
            $f = $this->fileFor($p);
            if ($f !== null && is_file($f)) @unlink($f);
        }
        $readDir = $this->dir . '/story/read/' . $slug;
        if (is_dir($readDir)) exec('rm -rf ' . escapeshellarg($readDir));
        foreach ($categorySlugs as $catSlug) {
            $f = $this->fileFor('/browse/category/' . $catSlug);
            if ($f !== null && is_file($f)) @unlink($f);
        }
        foreach ($seriesSlugs as $ss) $this->purgeSeries($ss);
        foreach ((array) $authorProfileSlug as $profile) if ($profile !== '') $this->purgeUser((string) $profile);
        foreach ($listSlugs as $ls) $this->purgeList($ls);
        foreach ($challengeSlugs as $cs) $this->purgeChallenge($cs);
        // The toplists hub aggregates every story's engagement, so any story's
        // kudos/favorites/reviews/visibility change can reorder it: every
        // engagement and visibility write path already calls purgeStory, and
        // /top rides them all through this unconditional unlink.
        $f = $this->fileFor('/top');
        if ($f !== null && is_file($f)) @unlink($f);
    }

    /** A series page plus the /series index: every series write (create,
     *  rename, items) can change its index row (title, owner, count). */
    public function purgeSeries(string $slug): void
    {
        foreach (['/series/view/' . $slug, '/series'] as $p) {
            $f = $this->fileFor($p);
            if ($f !== null && is_file($f)) @unlink($f);
        }
    }

    /** A challenge's two cached surfaces: its view page plus the challenges
     *  index (its listing row and item counts live there, the news-index
     *  idiom). Every challenge, item, and prompt write path calls this:
     *  prompts change the public page's blob, items change both surfaces. */
    public function purgeChallenge(string $slug): void
    {
        foreach (['/challenges', '/challenges/view/' . $slug] as $p) {
            $f = $this->fileFor($p);
            if ($f !== null && is_file($f)) @unlink($f);
        }
    }

    /** A reading list's single cache file; private lists never fill (their
     *  guest render is the SQL 404), so this only ever hits public pages. */
    public function purgeList(string $slug): void
    {
        $f = $this->fileFor('/lists/view/' . $slug);
        if ($f !== null && is_file($f)) @unlink($f);
    }

    /** A custom page's single cache file; the slug is immutable, so the
     *  file's path can never change under an edit. A mapped marketing page
     *  serves at its TopPaths spelling, so its edit purges THERE: purging the
     *  /page/view spelling would unlink a nonexistent file and leave the
     *  live one stale. */
    public function purgePage(string $slug): void
    {
        $f = $this->fileFor(\App\Marketing\TopPaths::path($slug) ?? '/page/view/' . $slug);
        if ($f !== null && is_file($f)) @unlink($f);
    }

    /** A news item's two cached surfaces: the item's own view file plus the
     *  index (its listing row and the comment-count scalar both live there).
     *  Admin writes and comment POSTs both change both surfaces. */
    public function purgeNews(int $id): void
    {
        foreach (['/news', '/news/view/' . $id] as $p) {
            $f = $this->fileFor($p);
            if ($f !== null && is_file($f)) @unlink($f);
        }
    }

    public function purgeUser(string $profileSlug): void
    {
        if (!preg_match('#^[a-z0-9_-]+$#', $profileSlug)) return;
        // stories and favorites are no longer cached, but an older release may
        // have left their files behind
        foreach (['view', 'stories', 'favorites'] as $tab) {
            $f = $this->dir . '/user/' . $tab . '/' . $profileSlug . '/index.html';
            if (is_file($f)) @unlink($f);
        }
    }

    /** The whole authors directory (index + every letter page). */
    public function purgeAuthors(): void
    {
        $dir = $this->dir . '/browse/authors';
        if (is_dir($dir)) exec('rm -rf ' . escapeshellarg($dir));
    }

    /** Phase 1 contract: the moment maintenance blocks the first request, the
     *  static layer must go dark once; the marker prevents per-request purges.
     *  Call with true on every blocked request, false on every normal one. */
    public function maintenancePurge(bool $maintenanceOn): void
    {
        $marker = $this->dir . '/' . self::MARKER;
        if ($maintenanceOn && !is_file($marker)) {
            $this->purgeAll();
            @mkdir($this->dir, 0775, true);
            touch($marker);
        } elseif (!$maintenanceOn && is_file($marker)) {
            @unlink($marker);
        }
    }
}
