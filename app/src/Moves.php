<?php // app/src/Moves.php
namespace App;

use Kip\Database;
use Kip\Http\{Request, Response};

/**
 * Stories and authors that moved to another site. The local rows stay (nothing
 * is deleted or unpublished, so listings and members' records keep working);
 * every address of a moved one redirects, its writes are refused, and the
 * sitemap, the static build and the scheduled release skip it.
 *
 * A move changes pages that may already be cached, so callers clear caches
 * afterwards (CachePurge::run), as `kip move:add` does.
 */
final class Moves
{
    /** Writes on a story address that are refused once it has moved. Bookmarks,
     *  favorites and lists are a member's own records and stay editable. */
    private const STORY_WRITES = 'story|chapter|coauthor|adminstories|review|kudos|recommend';

    public static function story(Database $db, string $slug, string $site, ?string $newSlug = null): void
    {
        if ($db->one('SELECT 1 AS x FROM stories WHERE slug = ? AND deleted_at IS NULL', [$slug]) === null) {
            throw new \InvalidArgumentException("No story \"{$slug}\"");
        }
        self::put($db, 'story', $slug, rtrim(self::url($site, false), '/'), self::slug($newSlug ?? $slug));
    }

    public static function author(Database $db, string $slug, string $site, ?string $newSlug = null): void
    {
        if ($db->one('SELECT 1 AS x FROM users WHERE profile_slug = ?', [$slug]) === null) {
            throw new \InvalidArgumentException("No author \"{$slug}\"");
        }
        self::put($db, 'author', $slug, rtrim(self::url($site, false), '/'), self::slug($newSlug ?? $slug));
    }

    public static function path(Database $db, string $from, string $to): void
    {
        if ($from === '/' || preg_match(\Kip\Routing\Router::PATH, $from) !== 1) {
            throw new \InvalidArgumentException("Not a local path: {$from}");
        }
        self::put($db, 'path', $from, self::url($to, true), '');
    }

    /** True when there was a move to take back. */
    public static function remove(Database $db, string $kind, string $source): bool
    {
        return $db->query('DELETE FROM moved_addresses WHERE kind = ? AND source = ?', [$kind, $source])->rowCount() > 0;
    }

    /** @return list<array<string, mixed>> */
    public static function all(Database $db): array
    {
        return $db->all('SELECT kind, source, target, slug, moved_at FROM moved_addresses ORDER BY kind, source');
    }

    /** What to look up for a request path, as [path, kind, slug]. The kind is
     *  '' when the path names no story or author.
     *  @return array{0: string, 1: string, 2: string} */
    public static function keys(string $path): array
    {
        $parts = self::parts($path);
        return [$path, $parts['kind'] ?? '', $parts['slug'] ?? ''];
    }

    /** @return array{kind: string, head: string, slug: string, rest: string}|null */
    private static function parts(string $path): ?array
    {
        if (preg_match('#^(/(?:' . self::STORY_WRITES . ')/[a-z0-9_-]+/)([a-z0-9-]+)(/[a-z0-9_/-]*)?$#D', $path, $m) === 1) {
            return ['kind' => 'story', 'head' => $m[1], 'slug' => $m[2], 'rest' => $m[3] ?? ''];
        }
        if (preg_match('#^(/(?:user/(?:view|stories|favorites|contact)|feed/author)/)([a-z0-9_-]+)$#D', $path, $m) === 1) {
            return ['kind' => 'author', 'head' => $m[1], 'slug' => $m[2], 'rest' => ''];
        }
        return null;
    }

    /** The answer for a request on a moved address, or null to carry on.
     *  @param array{kind: string, target: string, slug: string}|null $move */
    public static function response(Request $request, ?array $move): ?Response
    {
        if ($move === null) return null;
        $private = ['Cache-Control' => 'private, no-store'];
        if (!in_array($request->method, ['GET', 'HEAD'], true)) {
            return new Response(Lang::t('error.moved'), 409, $private);
        }
        $to = $move['target'];
        if ($move['kind'] !== 'path') {
            $parts = self::parts($request->path);
            $to .= $parts['head'] . $move['slug'] . $parts['rest'];
        }
        if ($request->get !== []) $to .= '?' . http_build_query($request->get);
        return new Response('', 301, ['Location' => $to] + $private);
    }

    private static function put(Database $db, string $kind, string $source, string $target, string $slug): void
    {
        $db->query('INSERT INTO moved_addresses (kind, source, target, slug) VALUES (?, ?, ?, ?)
            ON CONFLICT (kind, source) DO UPDATE SET target = excluded.target, slug = excluded.slug', [$kind, $source, $target, $slug]);
    }

    /** An absolute http or https URL safe to send in a Location header. A site
     *  base takes no query or fragment, since paths are appended to it. */
    private static function url(string $url, bool $allowQuery): string
    {
        $p = preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1 ? false : parse_url($url);
        if ($p === false || !in_array($p['scheme'] ?? '', ['http', 'https'], true) || ($p['host'] ?? '') === ''
            || isset($p['user']) || (!$allowQuery && (str_contains($url, '?') || str_contains($url, '#')))) {
            throw new \InvalidArgumentException("Not a usable address: {$url}");
        }
        return $url;
    }

    private static function slug(string $slug): string
    {
        if (preg_match('/^[a-z0-9_-]+$/D', $slug) !== 1) throw new \InvalidArgumentException("Not a slug: {$slug}");
        return $slug;
    }
}
