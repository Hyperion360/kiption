<?php // app/src/Repositories/UserRepository.php
namespace App\Repositories;

use Kip\Database;

final class UserRepository
{
    private const INVALID_EMAIL = 'That email address is not valid.';

    /** The author's slug for a story card, or NULL when their profile page
     *  would 404 (the same gate findByProfileSlug applies), so the card shows
     *  a plain name instead of a dead link. Expects `users` aliased as `u`. */
    public const CARD_PROFILE_SLUG = 'CASE WHEN u.is_locked = 0 AND u.penname IS NOT NULL THEN u.profile_slug END AS profile_slug';

    public function __construct(private Database $db) {}

    public function findByEmail(string $email): ?array
    {
        return $this->db->one('SELECT * FROM users WHERE lower(email) = lower(?)', [$email]);
    }

    /** The pen name as it is stored: NFC-normalised when the intl extension
     *  is there, untouched otherwise. False when the bytes are not valid UTF-8. */
    public static function normalizePenname(string $penname): string|false
    {
        if (!class_exists('Normalizer')) return preg_match('//u', $penname) === 1 ? $penname : false;
        return \Normalizer::normalize($penname, \Normalizer::FORM_C);
    }

    /** The one pen-name rule, shared by sign-up and rename. Null when the
     *  name is usable; otherwise the Lang key of the reason. $exceptId lets a
     *  member keep (or re-case) their own current name. */
    public function pennameError(string $penname, int $exceptId = 0): ?string
    {
        $normalized = self::normalizePenname($penname);
        if ($normalized === false) return 'auth.err_penname_format';
        $penname = $normalized;
        $own = $exceptId > 0 ? $this->db->one('SELECT penname FROM users WHERE id = ?', [$exceptId]) : null;
        $isOwnName = $own !== null && mb_strtolower($penname) === mb_strtolower((string) $own['penname']);
        if (!$isOwnName) {
            $word = '[\p{L}\p{M}0-9_.\'-]+';
            $ok = preg_match('/^' . $word . '(?: ' . $word . ')*$/u', $penname);
            $len = mb_strlen($penname);
            if ($ok !== 1 || $len < 2 || $len > 40 || preg_match('/\p{M}{3,}/u', $penname) !== 0) {
                return 'auth.err_penname_format'; // false (invalid UTF-8) lands here too
            }
            if (preg_match('/\p{Latin}/u', $penname) === 1 && preg_match('/[\p{Cyrillic}\p{Greek}]/u', $penname) === 1) {
                return 'account.penname_mixed_scripts';
            }
        }
        if ($this->db->one('SELECT id FROM users WHERE penname = ? COLLATE NOCASE AND id != ?', [$penname, $exceptId]) !== null) {
            return 'auth.err_penname_taken';
        }
        // A name that would take a slug another member already holds (or its
        // numbered form) reads as that member in a URL. Names with no Latin
        // letters all slug to "member" and are not refused for it.
        $base = \App\Slug::make($penname, 'member');
        if ($base !== 'member'
            && $this->db->one('SELECT 1 AS x FROM users WHERE id <> ? AND (profile_slug = ? OR profile_slug GLOB ?)', [$exceptId, $base, $base . '-[0-9]*']) !== null) {
            return 'auth.err_penname_taken';
        }
        return null;
    }

    /** @return string raw verify token (hex), stored hashed */
    public function createVerification(string $email, ?string $destination = null): string
    {
        $raw = bin2hex(random_bytes(32));
        $this->db->query('DELETE FROM email_verifications WHERE email = ?', [$email]);
        $this->db->query('INSERT INTO email_verifications (email, token_hash, expires_at, destination) VALUES (?, ?, ?, ?)',
            [$email, hash('sha256', $raw), date('c', time() + 86400), $destination]);
        return $raw;
    }

    /** Whose confirmation link this is, without using it. Null once the account
     *  is verified by any route, so an old link can never sign anyone in. */
    public function verification(string $rawToken): ?array
    {
        return $this->db->one('SELECT u.id, u.penname, u.password_hash, v.expires_at FROM email_verifications v
            JOIN users u ON u.email = v.email AND u.email_verified_at IS NULL WHERE v.token_hash = ?',
            [hash('sha256', $rawToken)]);
    }

    /** The unconfirmed account that still has a confirmation outstanding. */
    public function pendingSignup(int $userId): ?array
    {
        return $this->db->one('SELECT u.email, v.destination FROM users u
            JOIN email_verifications v ON v.email = u.email WHERE u.id = ? AND u.email_verified_at IS NULL', [$userId]);
    }

    /** Use a confirmation link. Returns the newly verified user row with the
     *  link's `destination`, else null. $newHash replaces the password in the
     *  same write that verifies.
     *  An EXPIRED token deletes the never-activated account so the email can re-register. */
    public function consumeVerification(string $rawToken, ?string $newHash = null): ?array
    {
        $hash = hash('sha256', $rawToken);
        $row = $this->db->one('SELECT * FROM email_verifications WHERE token_hash = ?', [$hash]);
        if ($row === null) return null;
        $this->db->begin();
        try {
            if (strtotime((string) $row['expires_at']) < time()) {
                $this->db->query('DELETE FROM users WHERE email = ? AND email_verified_at IS NULL', [$row['email']]);
                $this->db->query('DELETE FROM email_verifications WHERE email = ?', [$row['email']]);
                $this->db->commit();
                return null;
            }
            // The row counts are the single-use proof: of two parallel submits
            // only one signs in.
            $burned = $this->db->query('DELETE FROM email_verifications WHERE token_hash = ?', [$hash])->rowCount();
            $verified = $burned === 1 ? $this->db->query('UPDATE users SET email_verified_at = ?, password_hash = COALESCE(?, password_hash) WHERE email = ? AND email_verified_at IS NULL',
                [date('c'), $newHash, $row['email']])->rowCount() : 0;
            $user = $verified === 1 ? $this->findByEmail((string) $row['email']) : null;
            $this->db->commit();
            return $user === null ? null : $user + ['destination' => $row['destination']];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Why a pending account cannot move to $email, or null when it can. */
    public function readdressRefusal(int $userId, string $email): ?string
    {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || \App\AccountSecurity::isReservedEmail($email)) {
            return self::INVALID_EMAIL;
        }
        $taken = $this->db->one('SELECT 1 AS x FROM users WHERE LOWER(email) = LOWER(?) AND id != ?', [$email, $userId]);
        return $taken === null ? null : \App\Lang::t('auth.check.err_taken');
    }

    /** Move an unconfirmed account to a new address and retire every link
     *  mailed to the old one. False when the address was taken meanwhile. */
    public function readdress(int $userId, string $old, string $new): bool
    {
        $this->db->begin();
        try {
            $moved = $this->db->query('UPDATE users SET email = ? WHERE id = ? AND email = ? AND email_verified_at IS NULL',
                [$new, $userId, $old])->rowCount();
            if ($moved === 1) {
                $this->db->query('DELETE FROM email_verifications WHERE email = ?', [$old]);
                $this->db->query('DELETE FROM password_resets WHERE email = ?', [$old]);
                $this->db->query('DELETE FROM login_links WHERE user_id = ?', [$userId]);
            }
            $this->db->commit();
            return $moved === 1;
        } catch (\PDOException $e) {
            $this->db->rollBack();
            if ((int) ($e->errorInfo[1] ?? 0) === 19) return false; // UNIQUE: someone else got there
            throw $e;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Register under a mode. Returns [ok, error]. */
    public function register(string $mode, string $penname, string $email, string $password, string $inviteCode): array
    {
        if (($reason = $this->pennameError($penname)) !== null) {
            return [false, \App\Lang::t($reason)];
        }
        $penname = (string) self::normalizePenname($penname);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || \App\AccountSecurity::isReservedEmail($email)) {
            return [false, self::INVALID_EMAIL];
        }
        if (strlen($password) < 8) {
            return [false, \App\Lang::t('auth.err_short')];
        }
        if ($this->findByEmail($email) !== null) {
            return [false, 'Email is already registered.'];
        }
        $invite = null;
        if ($mode === 'invite') {
            $invite = $this->db->one('SELECT * FROM invites WHERE code = ? AND used_by IS NULL', [$inviteCode]);
            if ($invite === null) return [false, 'Invalid invite code.'];
        }
        $now = date('c');
        $verified = $mode === 'verify' ? null : $now;
        $approved = $mode === 'approval' ? null : $now;
        $this->db->begin();
        try {
            $this->db->query(
                'INSERT INTO users (email, password_hash, penname, role, email_verified_at, approved_at) VALUES (?, ?, ?, \'member\', ?, ?)',
                [$email, password_hash($password, PASSWORD_DEFAULT), $penname, $verified, $approved]);
            $userId = (int) $this->db->lastInsertId();
            $this->backfillProfileSlug($userId);
            $this->db->query('INSERT INTO user_prefs (user_id) VALUES (?)', [$userId]);
            if ($invite !== null) {
                $this->db->query('UPDATE invites SET used_by = ?, used_at = ? WHERE id = ? AND used_by IS NULL',
                    [$userId, $now, $invite['id']]);
                $check = $this->db->one('SELECT used_by FROM invites WHERE id = ?', [$invite['id']]);
                if ($check === null || (int) $check['used_by'] !== $userId) {
                    throw new \RuntimeException('invite consumed concurrently');
                }
            }
            $this->db->commit();
            return [true, ''];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Deterministic URL key for a penname; suffixed on collision. Safe for the
     *  router and cache whitelists ([a-z0-9_-]+): pennames themselves are not
     *  (the seeder ships 'Demo Author', imports can be exotic). */
    public function backfillProfileSlug(int $userId, bool $skipMoved = true): string
    {
        $row = $this->db->one('SELECT penname FROM users WHERE id = ?', [$userId]);
        $base = \App\Slug::make((string) ($row['penname'] ?? ''), 'member');
        $slug = \App\Slug::unique(
            // A moved author's address redirects away, so it is nobody else's to take.
            fn (string $s): bool => $this->db->one('SELECT 1 AS x FROM users WHERE profile_slug = ?', [$s]) !== null
                || ($skipMoved && $this->db->one("SELECT 1 AS x FROM moved_addresses WHERE kind = 'author' AND source = ?", [$s]) !== null),
            $base
        );
        $this->db->query('UPDATE users SET profile_slug = ? WHERE id = ?', [$slug, $userId]);
        return $slug;
    }

    /** Rename a member and move their profile URL to match. Returns the old
     *  [penname, profile_slug] so the caller can log, or null when the name
     *  could not be taken: slug de-duplication gave up (the "collision storm"
     *  RuntimeException from Slug::unique), or a concurrent rename won the
     *  penname or slug uniqueness race between pennameError() and the write.
     *  Either way the caller shows the taken-name error, never a 500.
     *  The caller validates with pennameError() first. */
    public function rename(int $userId, string $penname): ?array
    {
        $penname = (string) self::normalizePenname($penname);
        $old = $this->db->one('SELECT penname, profile_slug FROM users WHERE id = ?', [$userId]) ?? [];
        $oldSlug = (string) ($old['profile_slug'] ?? '');
        $this->db->begin();
        try {
            $this->db->query('UPDATE users SET penname = ?, profile_slug = NULL WHERE id = ?', [$penname, $userId]);
            $newSlug = $this->backfillProfileSlug($userId);
            if ($oldSlug !== '' && $oldSlug !== $newSlug) { // a re-case writes no history
                $this->db->query('INSERT INTO profile_slug_history (old_slug, user_id, changed_at) VALUES (?, ?, ?)
                                  ON CONFLICT(old_slug) DO UPDATE SET user_id = excluded.user_id, changed_at = excluded.changed_at',
                    [$oldSlug, $userId, time()]);
            }
            $this->db->commit();
        } catch (\RuntimeException $e) {
            $this->db->rollBack();
            if ($e->getMessage() === 'slug collision storm') return null;
            // PDOException extends RuntimeException: a concurrent rename that
            // won the UNIQUE race on penname or profile_slug (after
            // pennameError() already said yes) reads as a taken name too.
            if ($e instanceof \PDOException) {
                $sqliteCode = (int) ($e->errorInfo[1] ?? 0);
                if ($e->getCode() === '23000' || $sqliteCode === 19) return null; // constraint: name is taken
            }
            throw $e;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return [(string) ($old['penname'] ?? ''), $oldSlug];
    }

    /** The current profile slug of whoever last left $slug behind, or null.
     *  Used only after no live profile matched. */
    public function movedProfileSlug(string $slug): ?string
    {
        if (!preg_match('#^[a-z0-9_-]+$#', $slug)) return null;
        $row = $this->db->one('SELECT u.profile_slug FROM profile_slug_history h JOIN users u ON u.id = h.user_id WHERE h.old_slug = ?', [$slug]);
        $to = (string) ($row['profile_slug'] ?? '');
        return $to === '' ? null : $to;
    }

    /** The profile card alone (contact, messages, mute); profileSql has the gates. */
    public function findByProfileSlug(string $slug): ?array
    {
        if (!preg_match('#^[a-z0-9_-]+$#', $slug)) return null;
        return $this->db->one($this->profileSql(''), [$slug]);
    }

    /** The whole author page in ONE statement: the profile card above, plus
     *  the first page of the member's stories and of their favorites shelf,
     *  each a correlated json_group_array subselect over a paged derived table
     *  (the field_list shape: the inner ORDER BY carries the order into the
     *  aggregate). Both lists use the tab gates (validated, not deleted, not
     *  restricted; stories include coauthored works) and fetch perPage + 1 rows
     *  so the view knows whether to link the listing's second page. $sort is
     *  'recent' or 'alpha', whitelisted by the controller; anything else is
     *  'recent'. Decode with decodeShelf(). */
    public function profilePage(string $slug, string $sort, int $perPage): ?array
    {
        if (!preg_match('#^[a-z0-9_-]+$#', $slug)) return null;
        $order = $sort === 'alpha' ? 's.title COLLATE NOCASE ASC, s.id DESC' : 's.updated_at DESC, s.id DESC';
        $card = "json_object('slug', s.slug, 'title', s.title, 'summary', s.summary, 'completed', s.completed,
                             'word_count', s.word_count, 'updated_at', s.updated_at, 'penname', " . \App\Pseud::byline('u2', 's.pseud_id') . ", 'rating_label', r.label,
                             'comic_view', s.comic_view)";
        $limit = max(1, $perPage) + 1;
        $favCard = substr($card, 0, -1) . ", 'note', f.note)";
        $extra = ",
                    (SELECT json_group_array(json_object('name', p.name, 'description', p.description)) FROM (
                       SELECT name, description FROM pseuds WHERE user_id = u.id ORDER BY name COLLATE NOCASE) p) AS pseud_list,
                    (SELECT json_group_array(json(x.card)) FROM (
                       SELECT {$card} AS card FROM stories s
                       JOIN users u2 ON u2.id = s.author_id JOIN ratings r ON r.id = s.rating_id
                       WHERE s.deleted_at IS NULL AND s.validated = 1 AND s.is_restricted = 0
                         AND s.id IN (" . self::WRITTEN_BY_U . ")
                       ORDER BY {$order} LIMIT {$limit}) x) AS story_list,
                    (SELECT json_group_array(json(x.card)) FROM (
                       SELECT {$favCard} AS card FROM favorites f
                       JOIN stories s ON s.id = f.story_id
                       JOIN users u2 ON u2.id = s.author_id JOIN ratings r ON r.id = s.rating_id
                       WHERE f.user_id = u.id AND f.story_id IS NOT NULL
                         AND s.deleted_at IS NULL AND s.validated = 1 AND s.is_restricted = 0
                       ORDER BY f.created_at DESC, f.story_id DESC LIMIT {$limit}) x) AS favorite_list"
            . \App\Extension\Gate::column('profile', 'u', 'gate_profile');
        return $this->db->one($this->profileSql($extra), [$slug]);
    }

    /** One folded list from profilePage, as story cards for browse/_story_cards
     *  plus whether a second page exists.
     *  @return array{0: list<array<string,mixed>>, 1: bool} */
    public static function decodeShelf(?string $json, int $perPage): array
    {
        $rows = [];
        foreach ((array) json_decode((string) ($json ?? '[]'), true) as $c) {
            if (!\is_array($c) || !isset($c['slug'], $c['title'])) continue;
            $rows[] = ['slug' => (string) $c['slug'], 'title' => (string) $c['title'], 'summary' => (string) ($c['summary'] ?? ''),
                'completed' => (int) ($c['completed'] ?? 0), 'word_count' => (int) ($c['word_count'] ?? 0),
                'updated_at' => (string) ($c['updated_at'] ?? ''), 'penname' => (string) ($c['penname'] ?? ''),
                'rating_label' => $c['rating_label'] ?? null, 'comic_view' => $c['comic_view'] ?? null, 'fav_note' => (string) ($c['note'] ?? '')];
        }
        $perPage = max(1, $perPage);
        return [array_slice($rows, 0, $perPage), count($rows) > $perPage];
    }

    /** Ids of the stories profile member u wrote or cowrote. An id list,
     *  not "author_id = u.id OR EXISTS coauthor": the OR made SQLite walk
     *  every validated story (20ms at 50,000 stories); the list reads the
     *  author index (0.04ms). */
    private const WRITTEN_BY_U = 'SELECT a.id FROM stories a WHERE a.author_id = u.id
                                  UNION ALL SELECT ca.story_id FROM coauthors ca WHERE ca.user_id = u.id';

    /** The profile card statement both lookups share; $extra appends more
     *  correlated columns (profilePage's shelves). The member's
     *  recommendations ride as a correlated SCALAR subquery (never a second
     *  LEFT JOIN: a second one-to-many join onto an already-aggregating query
     *  fans out rows and cross-corrupts the existing pivots), a JSON array
     *  decoded by UserController::view, under the same visibility gates as the
     *  other shelves. Any unlocked
     *  member with a penname is linkable by direct URL; the directory lists
     *  only approved+verified members (plan review finding 17). */
    private function profileSql(string $extra): string
    {
        return 'SELECT u.id, u.penname, u.bio, u.avatar_path, u.support_url, u.is_beta, u.role, u.created_at, u.email,
                    (SELECT COUNT(*) FROM stories st WHERE st.deleted_at IS NULL AND st.validated = 1
                       AND st.id IN (' . self::WRITTEN_BY_U . ')) story_count,
                    (SELECT COUNT(*) FROM series ser WHERE ser.owner_id = u.id) series_count,
                    (SELECT json_group_array(json_object(\'id\', s.id, \'title\', s.title, \'slug\', s.slug, \'note\', r.note))
                     FROM recommendations r JOIN stories s ON s.id = r.story_id
                     WHERE r.user_id = u.id AND s.deleted_at IS NULL AND s.validated = 1 AND s.is_restricted = 0) AS rec_list,
                    (SELECT json_group_array(json_object(\'label\', x.label, \'type\', x.type, \'value\', x.value, \'staff\', x.staff_only))
                     FROM (SELECT f.label, f.type, f.staff_only AND v.staff_set AS staff_only, v.value FROM profile_field_values v JOIN profile_fields f ON f.id = v.field_id
                           WHERE v.user_id = u.id AND v.value != \'\' ORDER BY f.position, f.id) x) AS field_list' . $extra . '
             FROM users u WHERE u.profile_slug = ? AND u.is_locked = 0 AND u.penname IS NOT NULL';
    }

    /** The per-author Atom feed as ONE anchor-row query: the member row is the
     *  anchor and the LEFT JOIN carries their visible stories. Zero rows means
     *  the slug is unknown (or the member locked/penname-less): the controller
     *  404s, exactly when the profile page would. A row with NULL story columns
     *  is a zero-story member: a valid EMPTY feed titled with the penname.
     *  The story gates mirror the listing surfaces (validated, not deleted, not
     *  restricted, no external canonical) and the author-or-coauthor fold is
     *  storiesTab's. In full-text mode the first validated chapter rides along
     *  as a param-free subselect so both variants stay ONE statement (the
     *  one-query law; adult-by-rating works stay included, the /feed pins).
     *  @return list<array<string,mixed>>|null null on a junk slug */
    public function authorFeed(string $slug, int $perPage, int $offset, bool $fullText = false): ?array
    {
        if (!preg_match('#^[a-z0-9_-]+$#', $slug)) return null;
        // The first_chapter subselect reads the outer alias's own hash: a
        // story- or chapter-locked work stays listed, its prose withheld
        // (feedStories's post-password shape).
        $chapter = $fullText ? ',
                    (SELECT c.content FROM chapters c WHERE c.story_id = s.id AND c.validated = 1
                       AND c.access_hash IS NULL AND s.access_hash IS NULL ORDER BY c.position LIMIT 1) AS first_chapter' : '';
        return $this->db->all(
            "SELECT u.penname AS feed_title, s.slug, s.title, s.summary, s.updated_at, s.created_at,
                    (SELECT " . \App\Pseud::byline('su', 's.pseud_id') . " FROM users su WHERE su.id = s.author_id) AS penname{$chapter}
             FROM users u
             LEFT JOIN stories s ON s.deleted_at IS NULL AND s.validated = 1 AND s.is_restricted = 0
                   AND s.canonical_url IS NULL
                   AND (s.author_id = u.id OR EXISTS (SELECT 1 FROM coauthors ca WHERE ca.story_id = s.id AND ca.user_id = u.id))
             WHERE u.profile_slug = ? AND u.is_locked = 0 AND u.penname IS NOT NULL
             ORDER BY s.updated_at DESC, s.id DESC
             LIMIT ? OFFSET ?",
            [$slug, $perPage, $offset]
        );
    }

    /** The member directory page: approved+verified unlocked members with a
     *  penname, authored works only (the directory's count excludes coauthored
     *  works by design, plan review finding 17). $letter: null = all members,
     *  a single [a-z] char = exact first-char bucket, '0' = the non-letter
     *  bucket (digits/underscore, i.e. NOT GLOB '[a-z]*'). Placeholder count:
     *  the dynamic letter WHERE adds ONE ? only in the single-letter branch,
     *  and LIMIT ? OFFSET ? always add two, so params grow in lockstep with
     *  the branches that append them (max three: letter, perPage, offset).
     *  u.id rides along unrendered: the directory row's mute button skips the
     *  viewer's own row with it (view data, not display data). */
    public function authorsDirectory(?string $letter, bool $betaOnly, int $perPage, int $offset): array
    {
        $sql = 'SELECT u.id, u.profile_slug, u.penname, u.is_beta, u.created_at,
                       (SELECT COUNT(*) FROM stories st WHERE st.author_id = u.id AND st.validated = 1 AND st.deleted_at IS NULL) story_count
                FROM users u
                WHERE u.penname IS NOT NULL AND u.is_locked = 0 AND u.approved_at IS NOT NULL AND u.email_verified_at IS NOT NULL';
        $params = [];
        if ($letter !== null) {
            if ($letter === '0') { $sql .= " AND u.profile_slug NOT GLOB '[a-z]*'"; }
            else { $sql .= ' AND substr(u.profile_slug, 1, 1) = ?'; $params[] = $letter; }
        }
        if ($betaOnly) $sql .= ' AND u.is_beta = 1';
        $sql .= ' ORDER BY u.penname COLLATE NOCASE LIMIT ? OFFSET ?';
        $params[] = $perPage; $params[] = $offset;
        return $this->db->all($sql, $params);
    }

    /** Author + coauthors, deduped, with the recipient's notify pref resolved
     *  and the acting member excluded (a coauthor kudo-ing their own story
     *  must not notify themselves, plan review finding 10; the solo-author call
     *  sites already suppress self-notification today).
     *  $prefColumn is one of notify_review|notify_response|notify_favorites
     *  (whitelisted here, never interpolated unvalidated) or null for no gate.
     *  A missing prefs row means ON (fail-safe for senders). */
    public function notifyRecipients(int $storyId, ?string $prefColumn, int $exceptActorId = 0): array
    {
        if ($prefColumn !== null && !in_array($prefColumn, ['notify_review', 'notify_response', 'notify_favorites'], true)) {
            throw new \InvalidArgumentException('pref');
        }
        $gate = $prefColumn === null ? '' : ' AND COALESCE(p.' . $prefColumn . ', 1) = 1';
        $rows = $this->db->all(
            "SELECT u.id FROM stories s JOIN users u ON u.id = s.author_id
               LEFT JOIN user_prefs p ON p.user_id = u.id WHERE s.id = ? AND u.id != ? {$gate}
             UNION
             SELECT u.id FROM coauthors ca JOIN users u ON u.id = ca.user_id
               LEFT JOIN user_prefs p ON p.user_id = u.id WHERE ca.story_id = ? AND u.id != ? {$gate}",
            [$storyId, $exceptActorId, $storyId, $exceptActorId]
        );
        return array_map(fn (array $r): int => (int) $r['id'], $rows);
    }

    /** The stories tab as ONE compound query (plan review finding 6): k='0' is
     *  the profile row, k='1' the validated stories (own + coauthored), paged
     *  inside a parenthesized subselect WITH its ORDER BY (paging without one
     *  is nondeterministic) and id tiebreakers (the 6a same-ms lesson).
     *  j numbers the story rows so the compound can ORDER BY k, j (bare output
     *  aliases only). browse/recent.php renders penname and rating_label per
     *  row (finding 8), so both are selected. Like recentStories, this is a
     *  guest listing surface: restricted works never appear (the 6b fix; the
     *  vestigial is_restricted output column keeps the fold's column count).
     *  Null when the slug is unknown or the member is locked. */
    public function storiesTab(string $slug, string $sort, int $perPage, int $offset): ?array
    {
        if (!preg_match('#^[a-z0-9_-]+$#', $slug)) return null;
        $inner = $sort === 'alpha' ? 's.title COLLATE NOCASE ASC, s.id DESC' : 's.updated_at DESC, s.id DESC';
        $outer = str_replace('s.', 'st.', $inner);
        $rows = $this->db->all(
            "SELECT '0' k, CAST(u.id AS TEXT) a, u.penname b, u.bio c, CAST(u.is_beta AS TEXT) d,
                    u.support_url e, u.avatar_path f, u.created_at g, NULL h, NULL i, 0 j, NULL m
             FROM users u WHERE u.profile_slug = ? AND u.is_locked = 0 AND u.penname IS NOT NULL
             UNION ALL
             SELECT '1' k, st.slug a, st.title b, st.summary c, CAST(st.completed AS TEXT) d,
                    CAST(st.word_count AS TEXT) e, st.updated_at f, " . \App\Pseud::byline('u2', 'st.pseud_id') . " g, r.label h,
                    CAST(st.is_restricted AS TEXT) i, ROW_NUMBER() OVER (ORDER BY {$outer}) j, st.comic_view m
             FROM (SELECT s.* FROM stories s
                   WHERE s.deleted_at IS NULL AND s.validated = 1 AND s.is_restricted = 0
                     AND s.id IN (SELECT a.id FROM stories a WHERE a.author_id = (SELECT id FROM users WHERE profile_slug = ?)
                                  UNION ALL SELECT ca.story_id FROM coauthors ca
                                  WHERE ca.user_id = (SELECT id FROM users WHERE profile_slug = ?))
                   ORDER BY {$inner} LIMIT ? OFFSET ?) st
             JOIN users u2 ON u2.id = st.author_id
             JOIN ratings r ON r.id = st.rating_id
             ORDER BY k, j",
            // FIVE binds, in order of appearance: profile slug (k='0' branch),
            // the two profile-slug subselects in the paged story WHERE, then
            // LIMIT (perPage + 1 fetch, sliced by partitionTab) and OFFSET.
            [$slug, $slug, $slug, $perPage + 1, $offset]
        );
        return $this->partitionTab($rows, $perPage);
    }

    /** The favorites tab, same one-query shape (k='0' profile, k='1' shelf).
     *  The shelf gates (deleted/validated/restricted) sit INSIDE the paged
     *  subselect so page windows are computed after filtering, never before
     *  (a post-JOIN gate would page over rows it then drops). */
    public function favoritesTab(string $slug, int $perPage, int $offset): ?array
    {
        if (!preg_match('#^[a-z0-9_-]+$#', $slug)) return null;
        $rows = $this->db->all(
            "SELECT '0' k, CAST(u.id AS TEXT) a, u.penname b, u.bio c, CAST(u.is_beta AS TEXT) d,
                    u.support_url e, u.avatar_path f, u.created_at g, NULL h, NULL i, 0 j, NULL m, NULL l
             FROM users u WHERE u.profile_slug = ? AND u.is_locked = 0 AND u.penname IS NOT NULL
             UNION ALL
             SELECT '1' k, s.slug a, s.title b, s.summary c, CAST(s.completed AS TEXT) d,
                    CAST(s.word_count AS TEXT) e, s.updated_at f, " . \App\Pseud::byline('u2', 's.pseud_id') . " g, r.label h,
                    CAST(s.is_restricted AS TEXT) i, ROW_NUMBER() OVER (ORDER BY page.created_at DESC, page.story_id DESC) j, s.comic_view m, page.note l
             FROM (SELECT f2.story_id, f2.created_at, f2.note FROM favorites f2
                   JOIN stories s0 ON s0.id = f2.story_id
                   WHERE f2.user_id = (SELECT id FROM users WHERE profile_slug = ?) AND f2.story_id IS NOT NULL
                     AND s0.deleted_at IS NULL AND s0.validated = 1 AND s0.is_restricted = 0
                   ORDER BY f2.created_at DESC, f2.story_id DESC LIMIT ? OFFSET ?) page
             JOIN stories s ON s.id = page.story_id
             JOIN users u2 ON u2.id = s.author_id
             JOIN ratings r ON r.id = s.rating_id
             ORDER BY k, j",
            // FOUR binds: profile slug (k='0' branch), the favorites subselect
            // user lookup, then LIMIT (perPage + 1) and OFFSET.
            [$slug, $slug, $perPage + 1, $offset]
        );
        return $this->partitionTab($rows, $perPage);
    }

    /** Shared partition for the tab folds. The repo fetches perPage + 1 story
     *  rows so callers get hasMore without a COUNT query; the slice trims the
     *  look-ahead row back to the page size. */
    private function partitionTab(array $rows, int $perPage): ?array
    {
        $profile = null;
        $stories = [];
        foreach ($rows as $r) {
            if ($r['k'] === '0') {
                $profile = ['id' => (int) $r['a'], 'penname' => $r['b'], 'bio' => $r['c'],
                    'is_beta' => (int) $r['d'], 'support_url' => $r['e'], 'avatar_path' => $r['f'],
                    'created_at' => $r['g']];
            } else {
                $stories[] = ['slug' => $r['a'], 'title' => $r['b'], 'summary' => $r['c'],
                    'completed' => (int) $r['d'], 'word_count' => (int) $r['e'], 'updated_at' => $r['f'],
                    'penname' => $r['g'], 'rating_label' => $r['h'], 'is_restricted' => (int) $r['i'], 'comic_view' => $r['m'],
                    'fav_note' => (string) ($r['l'] ?? '')];
            }
        }
        if ($profile === null) return null;
        $hasMore = count($stories) > $perPage;
        return ['profile' => $profile, 'stories' => array_slice($stories, 0, $perPage), 'hasMore' => $hasMore];
    }
}
