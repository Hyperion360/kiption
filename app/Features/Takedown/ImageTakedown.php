<?php // app/Features/Takedown/ImageTakedown.php
namespace App\Features\Takedown;
use Kip\Database;

/** Suspend, restore and uphold a takedown of one image hosted here.
 *
 *  Uploads are plain files the web server hands out from the uploads folder,
 *  so "never served" means the file leaves that folder: suspension moves it
 *  into a private folder next to the databases. Every column that put the
 *  image on a page (avatar, story cover, series cover) is cleared in the same
 *  transaction, and restore puts each one back. Author library images keep
 *  their row; the open request is what marks them suspended. */
final class ImageTakedown
{
    public const NAME = '/^[A-Za-z0-9][A-Za-z0-9_-]*\.(?:png|jpe?g|gif|webp)$/D';

    public function __construct(private Database $db, private string $uploadsDir, private string $quarantineDir) {}

    /** The one construction both the form and the queue use: the configured
     *  uploads folder, and a private sibling of the databases (data_dir, which
     *  survives a release swap and is never under the web root). */
    public static function forApp(Database $db, \Kip\App $app): self
    {
        $uploads = rtrim((string) (((array) $app->config('uploads'))['dir'] ?? dirname(__DIR__, 3) . '/public/uploads'), '/');
        $data = rtrim((string) ($app->config('data_dir') ?? $app->config('app_dir') ?? dirname(__DIR__, 3) . '/app'), '/');
        return new self($db, $uploads, $data . '/suspended-uploads');
    }

    /** The on-site path (/uploads/name.ext) an image URL points at, or null when
     *  it is not a plain URL on one of $hosts (or a root-relative path) naming
     *  one file in /uploads/. Nothing is fetched. Hosts compare whole, so
     *  archive.example.evil.test never matches archive.example. */
    public static function path(string $url, array $hosts): ?string
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 2000 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) return null;
        $p = parse_url($url);
        if ($p === false) return null;
        if (isset($p['scheme']) || isset($p['host'])) {
            if (!in_array(strtolower((string) ($p['scheme'] ?? '')), ['http', 'https'], true)) return null;
            if (!in_array(strtolower((string) ($p['host'] ?? '')), array_map('strtolower', $hosts), true)) return null;
        }
        $path = (string) ($p['path'] ?? '');
        if (preg_match('#^/uploads/([^/]+)$#D', $path, $m) !== 1 || preg_match(self::NAME, $m[1]) !== 1) return null;
        return '/uploads/' . $m[1];
    }

    /** True when the named file is really in the uploads folder. */
    public function hosted(string $path): bool
    {
        return is_file($this->uploadsDir . '/' . basename($path));
    }

    /** Every place a column shows this file, in ONE statement: [kind, id, owner user id].
     *  @return list<array{0: string, 1: int, 2: int}> */
    public function refs(string $path): array
    {
        $rows = $this->db->all(
            "SELECT 'avatar' AS k, id, id AS owner FROM users WHERE avatar_path = ?
             UNION ALL SELECT 'cover', id, author_id FROM stories WHERE cover_path = ?
             UNION ALL SELECT 'series_cover', id, owner_id FROM series WHERE cover_path = ?
             UNION ALL SELECT 'author_image', id, owner_id FROM author_images WHERE path = ?",
            [$path, $path, $path, $path]);
        return array_map(static fn(array $r): array => [(string) $r['k'], (int) $r['id'], (int) $r['owner']], $rows);
    }

    /** Insert the request, clear what shows the image, move the file: one
     *  transaction. Returns the request id; throws (everything undone) when
     *  the file cannot be moved. */
    public function suspend(string $path, string $url, string $name, string $email, string $signature, string $statement): int
    {
        $refs = $this->refs($path);
        $from = $this->uploadsDir . '/' . basename($path);
        $to = $this->quarantineDir . '/' . basename($path);
        if (!is_dir($this->quarantineDir) && !@mkdir($this->quarantineDir, 0750, true) && !is_dir($this->quarantineDir)) {
            throw new \RuntimeException('The private folder for suspended images cannot be created.');
        }
        $moved = false;
        $this->db->begin();
        try {
            $this->db->query("INSERT INTO takedown_requests (path, url, refs, complainant_name, email, signature, statement, status, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, 'suspended', ?)",
                [$path, $url, json_encode(array_map(static fn(array $r): array => [$r[0], $r[1]], $refs), JSON_THROW_ON_ERROR), $name, $email, $signature, $statement, date('c')]);
            $id = (int) $this->db->lastInsertId();
            $this->db->query('UPDATE users SET avatar_path = NULL WHERE avatar_path = ?', [$path]);
            $this->db->query('UPDATE stories SET cover_path = NULL WHERE cover_path = ?', [$path]);
            $this->db->query('UPDATE series SET cover_path = NULL WHERE cover_path = ?', [$path]);
            if (is_file($to) || !@rename($from, $to)) throw new \RuntimeException('The image file could not be moved out of public view.');
            $moved = true;
            $this->db->commit();
            return $id;
        } catch (\Throwable $e) {
            try { $this->db->rollBack(); } catch (\Throwable) {}
            if ($moved) @rename($to, $from);
            throw $e;
        }
    }

    /** The uploaders' emails for a file, deduplicated. Read BEFORE suspend(), which clears the columns this reads. @return list<string> */
    public function ownerEmails(string $path): array
    {
        $owners = array_values(array_unique(array_map(static fn(array $r): int => $r[2], $this->refs($path))));
        if ($owners === []) return [];
        return array_map(static fn(array $r): string => (string) $r['email'],
            $this->db->all('SELECT email FROM users WHERE id IN (SELECT value FROM json_each(?)) ORDER BY id', [json_encode($owners)]));
    }

    /** @return array{id: int, path: string, refs: list<array{0: string, 1: int}>}|null */
    public function waiting(int $id): ?array
    {
        $r = $this->db->one("SELECT id, path, refs FROM takedown_requests WHERE id = ? AND status = 'suspended'", [$id]);
        if ($r === null) return null;
        return ['id' => (int) $r['id'], 'path' => (string) $r['path'], 'refs' => (array) json_decode((string) $r['refs'], true)];
    }

    /** The private copy of a waiting request's file, or null. */
    public function quarantined(int $id): ?string
    {
        $r = $this->waiting($id);
        if ($r === null) return null;
        $file = $this->quarantineDir . '/' . basename($r['path']);
        return is_file($file) ? $file : null;
    }

    /** Put the file and every cleared column back. False when the request is no longer waiting. */
    public function restore(int $id, int $by): bool
    {
        $r = $this->waiting($id);
        if ($r === null) return false;
        $from = $this->quarantineDir . '/' . basename($r['path']);
        $to = $this->uploadsDir . '/' . basename($r['path']);
        $moved = false;
        $this->db->begin();
        try {
            if ($this->db->query("UPDATE takedown_requests SET status = 'restored', resolved_at = ?, resolved_by = ? WHERE id = ? AND status = 'suspended'", [date('c'), $by, $id])->rowCount() !== 1) {
                $this->db->rollBack();
                return false;
            }
            foreach ($r['refs'] as [$kind, $refId]) {
                // Only an empty column is refilled: a newer avatar or cover the owner chose since is theirs to keep.
                $sql = ['avatar' => 'UPDATE users SET avatar_path = ? WHERE id = ? AND avatar_path IS NULL',
                    'cover' => 'UPDATE stories SET cover_path = ? WHERE id = ? AND cover_path IS NULL',
                    'series_cover' => 'UPDATE series SET cover_path = ? WHERE id = ? AND cover_path IS NULL'][$kind] ?? null;
                if ($sql !== null) \App\Extension\Gate::writeAs($this->db, $by, fn () => $this->db->query($sql, [$r['path'], (int) $refId]));
            }
            if (is_file($from)) {
                if (is_file($to) || !@rename($from, $to)) throw new \RuntimeException('The image file could not be put back.');
                $moved = true;
            }
            $this->db->commit();
            return true;
        } catch (\Throwable $e) {
            try { $this->db->rollBack(); } catch (\Throwable) {}
            if ($moved) @rename($to, $from);
            throw $e;
        }
    }

    /** Delete the image for good. Returns the bytes freed, or null when the request is no longer waiting. */
    public function uphold(int $id, int $by): ?int
    {
        $r = $this->waiting($id);
        if ($r === null) return null;
        $file = $this->quarantineDir . '/' . basename($r['path']);
        $bytes = is_file($file) ? (int) @filesize($file) : 0;
        $this->db->begin();
        try {
            if ($this->db->query("UPDATE takedown_requests SET status = 'upheld', resolved_at = ?, resolved_by = ? WHERE id = ? AND status = 'suspended'", [date('c'), $by, $id])->rowCount() !== 1) {
                $this->db->rollBack();
                return null;
            }
            $this->db->query('DELETE FROM author_images WHERE path = ?', [$r['path']]);
            $this->db->commit();
        } catch (\Throwable $e) {
            try { $this->db->rollBack(); } catch (\Throwable) {}
            throw $e;
        }
        if (is_file($file)) @unlink($file);
        return $bytes;
    }
}
