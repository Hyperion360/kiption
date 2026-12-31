<?php // resources/otwarchive-export.php
/**
 * Exports a site running the OTW Archive software into a bundle that
 * `php bin/kip import:otwarchive` reads. Copy this one file to a machine that
 * can reach the MySQL database and run it from the command line:
 *
 *   OTW_DB_PASSWORD=... php otwarchive-export.php \
 *     --dsn='mysql:host=127.0.0.1;dbname=otwarchive_production' --user=readonly --out=./export
 *
 * It only reads. What it leaves out never reaches the new site: IP addresses,
 * user agents, tokens, guest commenter emails, password salts, admin-hidden
 * bookmarks, spam works, withheld comments, unapproved creatorships, and any
 * link between an anonymous work and its creators.
 *
 * Add --peppered if the site sets a Devise pepper: its password hashes cannot
 * be checked anywhere else, so none are exported.
 */
final class OtwArchiveExporter
{
    private const FILE = 'otwarchive-export.tar.gz';

    /** @var array<string, array{source: int, exported: int}> */
    private array $counts = [];
    /** @var resource */
    private $archive;
    private string $stage;

    private function __construct(private \PDO $db) {}

    /** @return array the manifest */
    public static function export(\PDO $db, string $outDir, bool $peppered = false): array
    {
        return (new self($db))->run($outDir, $peppered);
    }

    private function run(string $outDir, bool $peppered): array
    {
        $mask = umask(0077); // the bundle holds emails and password hashes
        try {
            $this->stage = $outDir . '/stage-' . bin2hex(random_bytes(4));
            if (!mkdir($this->stage . '/stories', 0700, true)) throw new \RuntimeException("cannot write to {$outDir}");
            $this->db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            if ($this->db->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql') {
                $this->db->exec('SET NAMES utf8mb4');
                $this->db->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                $this->db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
            }
            $this->archive = gzopen($this->stage . '/archive.jsonl.gz', 'wb9');
            $this->users($peppered);
            $this->tags();
            $this->works();
            $this->chapters();
            $this->creators();
            $this->series();
            $this->comments();
            $this->kudos();
            $this->favorites();
            $this->gifts();
            $this->collections();
            $this->subscriptions();
            $this->adminPosts();
            gzclose($this->archive);
            $manifest = [
                'source' => 'otwarchive', 'format' => 1, 'exported_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'peppered' => $peppered, 'counts' => $this->counts, 'not_carried' => $this->notCarried(),
            ];
            file_put_contents($this->stage . '/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT));
            $this->pack($outDir);
            return $manifest;
        } finally {
            exec('rm -rf ' . escapeshellarg($this->stage));
            umask($mask);
        }
    }

    private function pack(string $outDir): void
    {
        $tarPath = $outDir . '/' . basename(self::FILE, '.gz');
        @unlink($tarPath);
        $tar = new \PharData($tarPath);
        $tar->buildFromDirectory($this->stage);
        unset($tar);
        // gzip by hand, in chunks: PharData::compress() leaves a corrupt entry
        // cache behind, and a whole archive does not belong in memory
        $in = fopen($tarPath, 'rb');
        $out = gzopen($outDir . '/' . self::FILE, 'wb6');
        while (!feof($in)) gzwrite($out, (string) fread($in, 1 << 20));
        fclose($in);
        gzclose($out);
        unlink($tarPath);
    }

    /** @return \Generator<int, array<string, mixed>> */
    private function each(string $sql): \Generator
    {
        $st = $this->db->query($sql);
        while (($row = $st->fetch(\PDO::FETCH_ASSOC)) !== false) yield $row;
        $st->closeCursor();
    }

    private function total(string $sql): int
    {
        $st = $this->db->query($sql);
        $n = (int) $st->fetchColumn();
        $st->closeCursor();
        return $n;
    }

    private function emit(string $table, array $row): void
    {
        gzwrite($this->archive, json_encode(['_table' => $table] + $row,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n");
    }

    /** Counts one source table and how many of its rows went into the bundle. */
    private function count(string $name, string $totalSql, int $exported): void
    {
        $this->counts[$name] = ['source' => $this->total($totalSql), 'exported' => $exported];
    }

    private function users(bool $peppered): void
    {
        $pseuds = [];
        foreach ($this->each('SELECT `user_id`, `name`, `is_default`, `description` FROM `pseuds` ORDER BY `user_id`, `id`') as $p) {
            $pseuds[(int) $p['user_id']][] = [(string) $p['name'], (int) $p['is_default'], (string) $p['description']];
        }
        $about = [];
        foreach ($this->each("SELECT `user_id`, `about_me` FROM `profiles` WHERE `about_me` IS NOT NULL AND `about_me` <> ''") as $p) {
            $about[(int) $p['user_id']] = (string) $p['about_me'];
        }
        $now = gmdate('Y-m-d H:i:s');
        $n = 0;
        foreach ($this->each('SELECT `id`, `login`, `email`, `confirmed_at`, `created_at`, `encrypted_password`,
                `password_salt`, `suspended`, `banned`, `suspended_until` FROM `users` ORDER BY `id`') as $u) {
            $banned = (int) $u['banned'] === 1 || (int) $u['suspended'] === 1
                || ($u['suspended_until'] !== null && $u['suspended_until'] > $now);
            $hash = (string) $u['encrypted_password'];
            // a salt on a bcrypt hash means the password may have been set
            // before the move to Devise and then only matches with the salt
            // appended; the salt stays here, so such an account may need a reset
            $usable = !$peppered && preg_match('/^\$2[aby]\$/', $hash) === 1;
            $state = !$usable ? 'reset' : ((string) $u['password_salt'] === '' ? 'carried' : 'maybe');
            $penname = (string) $u['login'];
            $names = $descriptions = [];
            foreach ($pseuds[(int) $u['id']] ?? [] as [$name, $default, $description]) {
                if ($default === 1) $penname = $name;
                $names[] = $name;
                if ($description !== '') $descriptions[$name] = $description;
            }
            $this->emit('user', [
                'id' => (int) $u['id'], 'login' => (string) $u['login'], 'email' => (string) $u['email'],
                'penname' => $penname, 'pseuds' => $names, 'pseud_about' => $descriptions, 'about' => $about[(int) $u['id']] ?? '',
                'created_at' => $u['created_at'], 'confirmed_at' => $u['confirmed_at'],
                'banned' => $banned, 'bcrypt' => !$banned && $usable ? $hash : null,
                'password_state' => $banned ? 'reset' : $state,
            ]);
            $n++;
        }
        $this->count('users', 'SELECT COUNT(*) FROM `users`', $n);
    }

    /** Only the tags an exported work uses, their canonical forms, and the
     *  fandoms those characters belong to. */
    private function tags(): void
    {
        $all = [];
        foreach ($this->each('SELECT `id`, `name`, `type`, `merger_id` FROM `tags`') as $t) {
            $all[(int) $t['id']] = ['name' => (string) $t['name'], 'type' => (string) $t['type'],
                'merger_id' => $t['merger_id'] === null ? null : (int) $t['merger_id']];
        }
        $need = [];
        $n = 0;
        foreach ($this->each("SELECT g.`taggable_id` AS work_id, g.`tagger_id` AS tag_id FROM `taggings` g
                JOIN `works` w ON w.`id` = g.`taggable_id`
                WHERE g.`taggable_type` = 'Work' AND g.`tagger_type` = 'Tag' AND w.`spam` = 0 ORDER BY g.`id`") as $g) {
            $this->emit('tagging', ['work_id' => (int) $g['work_id'], 'tag_id' => (int) $g['tag_id']]);
            $need[(int) $g['tag_id']] = true;
            $n++;
        }
        $follow = static function (array $ids) use ($all, &$need): void {
            foreach ($ids as $id) {
                $seen = [];
                while (($m = $all[$id]['merger_id'] ?? null) !== null && !isset($seen[$m])) {
                    $seen[$m] = true;
                    $need[$id = $m] = true;
                }
            }
        };
        $follow(array_keys($need));
        foreach ($this->each("SELECT `common_tag_id`, `filterable_id` FROM `common_taggings` WHERE `filterable_type` = 'Tag' ORDER BY `id`") as $c) {
            // a character or relationship is the "common tag"; its fandom is the filterable
            $child = (int) $c['common_tag_id'];
            $parent = (int) $c['filterable_id'];
            if (!isset($need[$child]) || ($all[$parent]['type'] ?? '') !== 'Fandom') continue;
            $this->emit('tag_fandom', ['tag_id' => $child, 'fandom_id' => $parent]);
            $need[$parent] = true;
        }
        $follow(array_keys($need));
        foreach (array_keys($need) as $id) {
            if (isset($all[$id])) $this->emit('tag', ['id' => $id] + $all[$id]);
        }
        $this->count('taggings', "SELECT COUNT(*) FROM `taggings` WHERE `taggable_type` = 'Work' AND `tagger_type` = 'Tag'", $n);
    }

    private function works(): void
    {
        $n = 0;
        foreach ($this->each('SELECT w.`id`, w.`title`, w.`summary`, w.`notes`, w.`endnotes`, l.`short` AS language,
                w.`created_at`, w.`revised_at`, w.`posted`, w.`hidden_by_admin`, w.`restricted`, w.`complete`,
                w.`in_anon_collection` AS anon, w.`in_unrevealed_collection` AS unrevealed
                FROM `works` w LEFT JOIN `languages` l ON l.`id` = w.`language_id` WHERE w.`spam` = 0 ORDER BY w.`id`') as $w) {
            $this->emit('work', $w);
            $n++;
        }
        $this->count('works', 'SELECT COUNT(*) FROM `works`', $n);
    }

    private function chapters(): void
    {
        $n = 0;
        foreach ($this->each('SELECT c.`id`, c.`work_id`, c.`position`, c.`title`, c.`summary`, c.`notes`, c.`endnotes`,
                c.`posted`, c.`hidden_by_admin`, c.`created_at`, c.`content`
                FROM `chapters` c JOIN `works` w ON w.`id` = c.`work_id` WHERE w.`spam` = 0 ORDER BY c.`work_id`, c.`position`, c.`id`') as $c) {
            // chapter text goes to its own file: an archive row is capped at 1 MiB
            $dir = $this->stage . '/stories/' . (int) $c['work_id'];
            if (!is_dir($dir)) mkdir($dir, 0700);
            file_put_contents($dir . '/' . (int) $c['id'] . '.txt', (string) $c['content']);
            unset($c['content']);
            $this->emit('chapter', $c);
            $n++;
        }
        $this->count('chapters', 'SELECT COUNT(*) FROM `chapters`', $n);
    }

    /** Approved creatorships only, and none at all for an anonymous work. A
     *  series holding an anonymous work names no creator either. */
    private function creators(): void
    {
        $n = 0;
        foreach ($this->each("SELECT c.`creation_type`, c.`creation_id`, p.`user_id`, p.`name` AS pseud
                FROM `creatorships` c JOIN `pseuds` p ON p.`id` = c.`pseud_id`
                WHERE c.`approved` = 1 AND (
                    (c.`creation_type` = 'Work' AND EXISTS (SELECT 1 FROM `works` w
                        WHERE w.`id` = c.`creation_id` AND w.`spam` = 0 AND w.`in_anon_collection` = 0))
                    OR (c.`creation_type` = 'Series' AND NOT EXISTS (SELECT 1 FROM `serial_works` s
                        JOIN `works` w ON w.`id` = s.`work_id` WHERE s.`series_id` = c.`creation_id` AND w.`in_anon_collection` = 1)))
                ORDER BY c.`id`") as $c) {
            $this->emit('creator', ['creation_type' => $c['creation_type'], 'creation_id' => (int) $c['creation_id'], 'user_id' => (int) $c['user_id'], 'pseud' => (string) $c['pseud']]);
            $n++;
        }
        $this->count('creatorships', "SELECT COUNT(*) FROM `creatorships` WHERE `creation_type` IN ('Work', 'Series')", $n);
    }

    private function series(): void
    {
        $n = 0;
        foreach ($this->each('SELECT s.`id`, s.`title`, s.`summary`, s.`series_notes` AS notes, s.`hidden_by_admin`, s.`created_at`,
                EXISTS (SELECT 1 FROM `serial_works` m JOIN `works` w ON w.`id` = m.`work_id`
                        WHERE m.`series_id` = s.`id` AND w.`in_anon_collection` = 1) AS has_anon
                FROM `series` s ORDER BY s.`id`') as $s) {
            $this->emit('series', $s);
            $n++;
        }
        $this->count('series', 'SELECT COUNT(*) FROM `series`', $n);
        $n = 0;
        foreach ($this->each('SELECT m.`series_id`, m.`work_id`, m.`position` FROM `serial_works` m
                JOIN `works` w ON w.`id` = m.`work_id` WHERE w.`spam` = 0 AND w.`in_anon_collection` = 0
                ORDER BY m.`series_id`, m.`position`, m.`id`') as $m) {
            $this->emit('serial_work', $m);
            $n++;
        }
        $this->count('serial_works', 'SELECT COUNT(*) FROM `serial_works`', $n);
    }

    /** Who made each anonymous work, under any pseud, approved or not. Used
     *  only to strip them out; never written to the bundle.
     *  @return array<int, array<int, true>> work id => user ids */
    private function anonymousCreators(): array
    {
        $out = [];
        foreach ($this->each("SELECT w.`id` AS work_id, p.`user_id` FROM `works` w
                JOIN `creatorships` c ON c.`creation_type` = 'Work' AND c.`creation_id` = w.`id`
                JOIN `pseuds` p ON p.`id` = c.`pseud_id` WHERE w.`in_anon_collection` = 1
                UNION SELECT w.`id`, p.`user_id` FROM `works` w
                JOIN `chapters` h ON h.`work_id` = w.`id`
                JOIN `creatorships` c ON c.`creation_type` = 'Chapter' AND c.`creation_id` = h.`id`
                JOIN `pseuds` p ON p.`id` = c.`pseud_id` WHERE w.`in_anon_collection` = 1") as $r) {
            $out[(int) $r['work_id']][(int) $r['user_id']] = true;
        }
        return $out;
    }

    private function comments(): void
    {
        $anon = $this->anonymousCreators();
        $n = 0;
        foreach ($this->each("SELECT c.`id`, c.`commentable_type`, c.`commentable_id`, c.`thread`, h.`id` AS chapter_id,
                h.`work_id`, c.`pseud_id`, p.`user_id`, c.`name`, c.`comment_content` AS content, c.`created_at`
                FROM `comments` c
                JOIN `chapters` h ON h.`id` = c.`parent_id`
                JOIN `works` w ON w.`id` = h.`work_id`
                LEFT JOIN `pseuds` p ON p.`id` = c.`pseud_id`
                WHERE c.`parent_type` = 'Chapter' AND w.`spam` = 0 AND c.`is_deleted` = 0 AND c.`unreviewed` = 0
                    AND c.`spam` = 0 AND c.`approved` = 1 AND c.`hidden_by_admin` = 0
                ORDER BY c.`id`") as $c) {
            $own = $c['user_id'] !== null && isset($anon[(int) $c['work_id']][(int) $c['user_id']]);
            $this->emit('comment', [
                'id' => (int) $c['id'],
                'reply_to' => $c['commentable_type'] === 'Comment' ? (int) $c['commentable_id'] : null,
                'thread' => $c['thread'] === null ? null : (int) $c['thread'],
                'work_id' => (int) $c['work_id'], 'chapter_id' => (int) $c['chapter_id'],
                'user_id' => $own || $c['user_id'] === null ? null : (int) $c['user_id'],
                'name' => $own || $c['pseud_id'] !== null ? null : $c['name'],
                'anon_creator' => $own, 'content' => $c['content'], 'created_at' => $c['created_at'],
            ]);
            $n++;
        }
        $this->count('comments', 'SELECT COUNT(*) FROM `comments`', $n);
    }

    private function kudos(): void
    {
        $anon = $this->anonymousCreators();
        $n = 0;
        foreach ($this->each("SELECT k.`id`, k.`commentable_id` AS work_id, k.`user_id`, k.`created_at` FROM `kudos` k
                JOIN `works` w ON w.`id` = k.`commentable_id`
                WHERE k.`commentable_type` = 'Work' AND w.`spam` = 0 ORDER BY k.`id`") as $k) {
            if ($k['user_id'] !== null && isset($anon[(int) $k['work_id']][(int) $k['user_id']])) continue;
            $this->emit('kudo', $k);
            $n++;
        }
        $this->count('kudos', 'SELECT COUNT(*) FROM `kudos`', $n);
    }

    private function favorites(): void
    {
        $anon = $this->anonymousCreators();
        $anonSeries = [];
        foreach ($this->each('SELECT m.`series_id`, m.`work_id` FROM `serial_works` m
                JOIN `works` w ON w.`id` = m.`work_id` WHERE w.`in_anon_collection` = 1') as $m) {
            $anonSeries[(int) $m['series_id']] = ($anonSeries[(int) $m['series_id']] ?? []) + ($anon[(int) $m['work_id']] ?? []);
        }
        $n = 0;
        $private = 0;
        foreach ($this->each("SELECT p.`user_id`, b.`bookmarkable_type` AS type, b.`bookmarkable_id` AS target_id, b.`created_at`,
                b.`bookmarker_notes` AS notes, b.`private`, b.`rec`
                FROM `bookmarks` b JOIN `pseuds` p ON p.`id` = b.`pseud_id`
                WHERE b.`hidden_by_admin` = 0 AND b.`bookmarkable_type` IN ('Work', 'Series')
                ORDER BY b.`id`") as $b) {
            $mine = $b['type'] === 'Work' ? $anon[(int) $b['target_id']] ?? [] : $anonSeries[(int) $b['target_id']] ?? [];
            if (isset($mine[(int) $b['user_id']])) continue;
            // favorites are public on the new site, so a private one travels apart
            if ((int) $b['private'] === 1) {
                unset($b['private']);
                $this->emit('private_bookmark', $b);
                $private++;
                continue;
            }
            unset($b['private']);
            $this->emit('favorite', $b);
            $n++;
        }
        $this->count('bookmarks', 'SELECT COUNT(*) FROM `bookmarks`', $n);
        $this->count('private_bookmarks', 'SELECT COUNT(*) FROM `bookmarks` WHERE `private` = 1', $private);
    }

    private function gifts(): void
    {
        $anon = $this->anonymousCreators();
        $n = 0;
        foreach ($this->each('SELECT g.`work_id`, p.`user_id`, COALESCE(p.`name`, g.`recipient_name`) AS name FROM `gifts` g
                JOIN `works` w ON w.`id` = g.`work_id` LEFT JOIN `pseuds` p ON p.`id` = g.`pseud_id`
                WHERE g.`rejected` = 0 AND w.`spam` = 0 ORDER BY g.`id`') as $g) {
            // a gift to a creator of an anonymous work would name them
            if (isset($anon[(int) $g['work_id']][(int) $g['user_id']])) continue;
            unset($g['user_id']);
            $this->emit('gift', $g);
            $n++;
        }
        $this->count('gifts', 'SELECT COUNT(*) FROM `gifts`', $n);
    }

    /** Works that both the creator and the collection approved. */
    private function collections(): void
    {
        foreach ($this->each("SELECT c.`id`, c.`name`, c.`title`, c.`description`, c.`created_at`,
                (SELECT MIN(p.`user_id`) FROM `collection_participants` m JOIN `pseuds` p ON p.`id` = m.`pseud_id`
                  WHERE m.`collection_id` = c.`id` AND m.`participant_role` = 'Owner') AS owner_id
                FROM `collections` c ORDER BY c.`id`") as $c) {
            $this->emit('collection', $c);
        }
        $n = 0;
        foreach ($this->each("SELECT i.`collection_id`, i.`item_id` AS work_id FROM `collection_items` i
                JOIN `works` w ON w.`id` = i.`item_id`
                WHERE i.`item_type` = 'Work' AND i.`user_approval_status` = 1 AND i.`collection_approval_status` = 1 AND w.`spam` = 0
                ORDER BY i.`collection_id`, i.`id`") as $i) {
            $this->emit('collection_item', $i);
            $n++;
        }
        $this->count('collection_items', 'SELECT COUNT(*) FROM `collection_items`', $n);
    }

    /** Subscriptions to a member become follows; work and series ones stay
     *  subscriptions. */
    private function subscriptions(): void
    {
        $anon = $this->anonymousCreators();
        $n = 0;
        foreach ($this->each("SELECT `id`, `user_id`, `subscribable_type` AS type, `subscribable_id` AS target_id, `created_at`
                FROM `subscriptions` WHERE `subscribable_type` IN ('User', 'Work', 'Series') ORDER BY `id`") as $s) {
            if ($s['type'] === 'User') {
                $s = ['id' => $s['id'], 'user_id' => $s['user_id'], 'author_id' => $s['target_id'], 'created_at' => $s['created_at']];
            } elseif ($s['type'] === 'Work' && isset($anon[(int) $s['target_id']][(int) $s['user_id']])) {
                // a creator watching their own anonymous work would name them
                continue;
            }
            $this->emit('subscription', $s);
            $n++;
        }
        $this->count('subscriptions', 'SELECT COUNT(*) FROM `subscriptions`', $n);
    }

    private function adminPosts(): void
    {
        $n = 0;
        foreach ($this->each('SELECT `id`, `title`, `content`, `created_at` FROM `admin_posts` WHERE `translated_post_id` IS NULL ORDER BY `id`') as $p) {
            $this->emit('admin_post', $p);
            $n++;
        }
        $this->count('admin_posts', 'SELECT COUNT(*) FROM `admin_posts`', $n);
    }

    /** Row counts for what the new site has no place for.
     *  @return array<string, int> */
    private function notCarried(): array
    {
        $out = [];
        foreach (['gift exchange sign-ups and matching' => 'gift_exchanges', 'skins' => 'skins'] as $label => $table) {
            try { $out[$label] = $this->total("SELECT COUNT(*) FROM `{$table}`"); } catch (\PDOException) {}
        }
        $out['subscriptions to other things'] = $this->total("SELECT COUNT(*) FROM `subscriptions` WHERE `subscribable_type` NOT IN ('User', 'Work', 'Series')");
        $out['icons'] = 0;
        foreach (['pseuds', 'collections', 'skins'] as $table) {
            $out['icons'] += $this->total("SELECT COUNT(*) FROM `{$table}` WHERE `icon_file_name` IS NOT NULL AND `icon_file_name` <> ''");
        }
        $out['admin-hidden bookmarks'] = $this->total('SELECT COUNT(*) FROM `bookmarks` WHERE `hidden_by_admin` = 1');
        $out['spam works'] = $this->total('SELECT COUNT(*) FROM `works` WHERE `spam` = 1');
        return $out;
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['argv'][0] ?? '') === __FILE__) {
    $opts = getopt('', ['dsn:', 'user:', 'out:', 'peppered']);
    if (!isset($opts['dsn'], $opts['out'])) {
        fwrite(STDERR, "usage: php otwarchive-export.php --dsn=mysql:host=...;dbname=... --user=NAME --out=DIR [--peppered]\n"
            . "The database password is read from the OTW_DB_PASSWORD environment variable.\n");
        exit(1);
    }
    ini_set('memory_limit', '1024M');
    try {
        $db = new \PDO($opts['dsn'], $opts['user'] ?? null, getenv('OTW_DB_PASSWORD') ?: null);
        if ($db->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql') {
            // stream: a large archive's chapters do not fit in memory
            $db->setAttribute(defined('Pdo\Mysql::ATTR_USE_BUFFERED_QUERY') ? constant('Pdo\Mysql::ATTR_USE_BUFFERED_QUERY') : \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        }
        $manifest = OtwArchiveExporter::export($db, rtrim($opts['out'], '/'), isset($opts['peppered']));
        foreach ($manifest['counts'] as $table => $c) printf("%-14s %d of %d\n", $table, $c['exported'], $c['source']);
        echo "Wrote {$opts['out']}/otwarchive-export.tar.gz. It holds emails and password hashes: move it privately and delete it when done.\n";
    } catch (\Throwable $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
}
