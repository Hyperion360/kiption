<?php // app/Features/Adminmembers/AdminmembersController.php
namespace App\Features\Adminmembers;
use Kip\{App, Database, Http\Request, Http\Response, Session, View};
use Kip\Routing\{Auth as AuthAttr, Post};
use App\Adminness;

/** Admin-only member roster with role-select forms. Roles are admin-only by
 *  design (moderators must not mint admins, finding 11), which is exactly why
 *  this surface is gated by Adminness::requireAdmin instead of
 *  Adminness::requireModerator: the moderator tier keeps the queues, never the
 *  role enum. Every write goes
 *  through Adminness::setRole exclusively (the iff invariant); the framework's
 *  generic /admin panel edits the users table raw, which is why operators are
 *  pointed here for roles.
 *
 *  The class name is deliberately Adminmembers (no inner capital): the router
 *  resolves /adminmembers to the studly name AdminmembersController, and the
 *  PSR-4 autoloader maps that LITERALLY to a file name. A camelCase class for
 *  a one-word URL segment only resolves through a case-INSENSITIVE filesystem
 *  (the QA 10a finding: it 404s whole on Linux and pcov cannot attribute its
 *  coverage). AdminToolsTest pins the contract case-exactly for every
 *  controller. */
final class AdminmembersController
{
    public function __construct(
        private View $view, private Request $request, private Database $db,
        private Session $session, private App $app,
    ) {}

    #[AuthAttr]
    public function index(): Response|string
    {
        $refused = Adminness::adminFromSession($this->db, $this->session);
        if ($refused !== null) return $refused;
        [$perPage, $offset] = $this->paginate();
        $q = trim((string) ($this->request->get['q'] ?? ''));
        $filter = (string) ($this->request->get['filter'] ?? '');
        if (!isset(self::FILTERS[$filter])) $filter = 'all';
        // A prefix on the pen name or the email. COALESCE keeps penname-less
        // accounts on the unfiltered roster (an operator must see every
        // account). Wildcards in the prefix are escaped (the SearchRepository idiom).
        $pattern = ($q === '' ? '' : str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $q)) . '%';
        $where = "(COALESCE(penname, '') LIKE ? ESCAPE '\\' OR email LIKE ? ESCAPE '\\'
                     OR EXISTS (SELECT 1 FROM pseuds p WHERE p.user_id = users.id AND p.name LIKE ? ESCAPE '\\')) AND " . self::FILTERS[$filter];
        // One statement: the counts row (k = 'c') comes first, then the page of
        // members (k = 'm'). The counts row reuses the member columns: id is the
        // total for this search and filter, then penname, email, role,
        // is_locked, approved_at, email_verified_at and profile_slug carry the
        // counts for all, trusted authors, moderators, admins, locked, waiting
        // and email unverified; stories carries the number of staff-only profile
        // fields, which decides whether the row menu links to them.
        $all = $this->db->all(
            "SELECT 'c' AS k, (SELECT COUNT(*) FROM users WHERE {$where}) AS id, (SELECT COUNT(*) FROM users) AS penname,
                    (SELECT COUNT(*) FROM users WHERE " . self::FILTERS['validated_author'] . ") AS email,
                    (SELECT COUNT(*) FROM users WHERE " . self::FILTERS['moderator'] . ") AS role,
                    (SELECT COUNT(*) FROM users WHERE " . self::FILTERS['admin'] . ") AS is_locked,
                    (SELECT COUNT(*) FROM users WHERE " . self::FILTERS['locked'] . ") AS approved_at,
                    (SELECT COUNT(*) FROM users WHERE " . self::FILTERS['waiting'] . ") AS email_verified_at,
                    (SELECT COUNT(*) FROM users WHERE " . self::FILTERS['unverified'] . ") AS profile_slug,
                    (SELECT COUNT(*) FROM profile_fields WHERE staff_only = 1) AS stories, NULL AS open_reports, NULL AS last_signin, NULL AS pseuds
             UNION ALL
             SELECT * FROM (SELECT 'm', id, penname, email, role, is_locked, approved_at, email_verified_at, profile_slug,
                    (SELECT COUNT(*) FROM stories s WHERE s.author_id = users.id AND s.deleted_at IS NULL),
                    (SELECT COUNT(*) FROM reports r JOIN stories s ON s.id = r.story_id WHERE s.author_id = users.id AND r.resolved_at IS NULL),
                    (SELECT MAX(a.created_at) FROM activity_log a WHERE a.actor_id = users.id AND a.action IN ('auth.signin', 'auth.link_used')),
                    (SELECT GROUP_CONCAT(p.name, ', ') FROM pseuds p WHERE p.user_id = users.id)
             FROM users WHERE {$where} ORDER BY penname COLLATE NOCASE, id LIMIT ? OFFSET ?)",
            [$pattern, $pattern, $pattern, $pattern, $pattern, $pattern, $perPage, $offset]);
        $counts = array_shift($all);
        $rows = $all;
        $total = (int) $counts['id'];
        return $this->view->render('adminmembers/index', [
            'title' => \App\Lang::t('adminmembers.heading'),
            'head' => $this->head()->withTitle(\App\Lang::t('adminmembers.heading'))->withCanonical('/adminmembers')->withNoindex(),
            'theme' => \App\Theme::current($this->request),
            'request' => $this->request,
            'navFile' => (string) $this->app->config('nav_file', ''),
            'path' => $this->request->path,
            'rows' => $rows,
            'total' => $total,
            'perPage' => $perPage,
            'filter' => $filter,
            'filters' => [
                'all' => (int) $counts['penname'], 'admin' => (int) $counts['is_locked'], 'moderator' => (int) $counts['role'],
                'validated_author' => (int) $counts['email'], 'waiting' => (int) $counts['email_verified_at'],
                'locked' => (int) $counts['approved_at'], 'unverified' => (int) $counts['profile_slug'],
            ],
            'from' => $total === 0 ? 0 : $offset + 1,
            'to' => $offset + count($rows),
            'hasMore' => $offset + count($rows) < $total,
            'roles' => Adminness::ROLES,
            'staffFields' => (int) $counts['stories'] > 0,
            'q' => $q,
            'page' => $this->page(),
            'me' => (int) ($this->session->get('user_id') ?? 0),
            'csrf' => $this->session->csrfToken(),
            'loggedIn' => true,
            'isAdmin' => true, // the gate above already proved it
        ]);
    }

    /** The roster's filters: the SQL each one adds, and the counts the tabs
     *  show. Fixed text, never built from the request. */
    private const FILTERS = [
        'all' => '1 = 1',
        'member' => "role = 'member'", // no chip, but old links to it keep working
        'validated_author' => "role = 'validated_author'",
        'moderator' => "role = 'moderator'",
        'admin' => "role = 'admin'",
        'locked' => 'is_locked = 1',
        'waiting' => 'approved_at IS NULL AND email_verified_at IS NOT NULL AND is_locked = 0',
        'unverified' => 'email_verified_at IS NULL AND is_locked = 0',
    ];

    /** The role select's form: the same write as the per-role links, with the
     *  role read from the form. One path (role) does every check. */
    #[AuthAttr] #[Post]
    public function setrole(string $id): Response
    {
        return $this->role($id, $this->request->postStr('role'));
    }

    /** The ONLY role write path: validate against the enum BEFORE dispatch so
     *  a junk role answers 422, never setRole's InvalidArgumentException 500. */
    #[AuthAttr] #[Post]
    public function role(string $id, string $role): Response
    {
        $gate = Adminness::requireAdmin($this->db, $this->session);
        if ($gate instanceof Response) return $gate;
        if (!in_array($role, Adminness::ROLES, true)) return new Response(\App\Lang::t('admin.err_role'), 422);
        $target = $this->target($id);
        if ($target === null) return new Response(\App\Lang::t('error.not_found'), 404);
        if ($this->isDeleted($target)) return new Response(\App\Lang::t('adminmembers.err_deleted'), 422);
        // Demoting the last admin who can sign in would lock everyone out of the admin pages.
        if ($role !== 'admin' && $this->isLastAdmin($target)) {
            return new Response(\App\Lang::t('adminmembers.err_last_admin'), 422);
        }
        Adminness::setRole($this->db, (int) $id, $role); // the iff invariant lives there
        \App\ActivityLog::record($this->db, (int) $gate['id'], 'members.role', 'member ' . (int) $id . ' is now ' . $role);
        return \App\Saved::to('/adminmembers');
    }

    /** Lock a member out: sign-in answers with a plain "locked" message and
     *  the member leaves the public author directory. Never yourself, never
     *  the last admin who can still sign in. */
    #[AuthAttr] #[Post]
    public function lock(string $id): Response
    {
        $gate = Adminness::requireAdmin($this->db, $this->session);
        if ($gate instanceof Response) return $gate;
        $target = $this->target($id);
        if ($target === null) return new Response(\App\Lang::t('error.not_found'), 404);
        if (\App\Saved::staleUndo($this->request, (int) $target['is_locked'] === 1 ? 'locked' : 'unlocked')) return \App\Saved::to('/adminmembers', 'changed_since');
        if ((int) $target['id'] === (int) $gate['id']) return new Response(\App\Lang::t('adminmembers.err_self_lock'), 422);
        if ($this->isLastAdmin($target)) return new Response(\App\Lang::t('adminmembers.err_last_admin'), 422);
        if ((int) $target['is_locked'] === 1) return \App\Saved::to('/adminmembers', 'locked'); // nothing changed, so nothing to undo
        $this->db->begin();
        try {
            $this->db->query('UPDATE users SET is_locked = 1 WHERE id = ?', [(int) $target['id']]);
            $this->db->query('DELETE FROM email_changes WHERE user_id = ?', [(int) $target['id']]);
            $this->db->query('DELETE FROM login_links WHERE user_id = ?', [(int) $target['id']]);
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
        $this->purgeMember($target);
        \App\ActivityLog::record($this->db, (int) $gate['id'], 'members.lock', 'member ' . (int) $target['id']);
        return \App\Saved::withUndo('/adminmembers', 'locked', '/adminmembers/unlock/' . (int) $target['id'] . '?from=locked', $this->session->csrfToken());
    }

    #[AuthAttr] #[Post]
    public function unlock(string $id): Response
    {
        $gate = Adminness::requireAdmin($this->db, $this->session);
        if ($gate instanceof Response) return $gate;
        $target = $this->target($id);
        if ($target === null) return new Response(\App\Lang::t('error.not_found'), 404);
        if (\App\Saved::staleUndo($this->request, (int) $target['is_locked'] === 1 ? 'locked' : 'unlocked')) return \App\Saved::to('/adminmembers', 'changed_since');
        if ($this->isDeleted($target)) return new Response(\App\Lang::t('adminmembers.err_deleted'), 422);
        if ((int) $target['is_locked'] === 0) return \App\Saved::to('/adminmembers', 'unlocked');
        $this->db->query('UPDATE users SET is_locked = 0 WHERE id = ?', [(int) $target['id']]);
        $this->purgeMember($target);
        \App\ActivityLog::record($this->db, (int) $gate['id'], 'members.unlock', 'member ' . (int) $target['id']);
        return \App\Saved::withUndo('/adminmembers', 'unlocked', '/adminmembers/lock/' . (int) $target['id'] . '?from=unlocked', $this->session->csrfToken());
    }

    /** One member's staff-only profile fields, which their own settings form
     *  leaves out. */
    #[AuthAttr]
    public function fields(string $id): Response|string
    {
        $refused = Adminness::adminFromSession($this->db, $this->session);
        if ($refused !== null) return $refused;
        $rows = $this->staffRows($id);
        if ($rows === [] || $this->isDeleted($rows[0])) return new Response(\App\Lang::t('error.not_found'), 404);
        return $this->fieldsForm($rows, null);
    }

    #[AuthAttr] #[Post]
    public function setfields(string $id): Response|string
    {
        $gate = Adminness::requireAdmin($this->db, $this->session);
        if ($gate instanceof Response) return $gate;
        $target = $this->target($id);
        if ($target === null) return new Response(\App\Lang::t('error.not_found'), 404);
        if ($this->isDeleted($target)) return new Response(\App\Lang::t('adminmembers.err_deleted'), 422);
        $given = $this->request->post['field'] ?? [];
        $input = [];
        foreach (is_array($given) ? $given : [] as $fid => $v) if (is_scalar($v)) $input[(int) $fid] = (string) $v;
        $err = (new \App\ProfileFields($this->db))->saveStaff((int) $target['id'], $input);
        if ($err !== null) {
            $refusal = \App\Lang::t($err[0], ['label' => htmlspecialchars($err[1], ENT_QUOTES, 'UTF-8')]);
            return new Response($this->fieldsForm($this->staffRows($id), $refusal, $input), 422);
        }
        \App\ActivityLog::record($this->db, (int) $gate['id'], 'members.fields', 'member ' . (int) $target['id']);
        $this->purgeMember($target);
        return \App\Saved::to('/adminmembers', \App\CachePurge::savedCode($this->app));
    }

    /** The member with each staff-only field and its value, in one statement.
     *  A member with no such field still gets one row (field_id null). */
    private function staffRows(string $id): array
    {
        if (preg_match('#^[1-9][0-9]{0,9}$#', $id) !== 1) return [];
        return $this->db->all(
            'SELECT u.id, u.penname, u.email, f.id AS field_id, f.label, f.type, v.value
             FROM users u
             LEFT JOIN profile_fields f ON f.staff_only = 1
             LEFT JOIN profile_field_values v ON v.field_id = f.id AND v.user_id = u.id
             WHERE u.id = ? ORDER BY f.position, f.id', [(int) $id]);
    }

    /** $input, when given, is a refused submission: show what was typed. */
    private function fieldsForm(array $rows, ?string $error, ?array $input = null): string
    {
        $title = \App\Lang::t('adminmembers.fields_heading');
        $fields = [];
        foreach ($rows as $r) {
            if ($r['field_id'] === null) continue;
            $fid = (int) $r['field_id'];
            $fields[] = ['id' => $fid, 'label' => (string) $r['label'], 'type' => (string) $r['type'],
                'value' => $input === null ? (string) ($r['value'] ?? '') : ($input[$fid] ?? '')];
        }
        return $this->view->render('adminmembers/fields', [
            'title' => $title,
            'head' => $this->head()->withTitle($title)->withCanonical('/adminmembers/fields/' . (int) $rows[0]['id'])->withNoindex(),
            'theme' => \App\Theme::current($this->request),
            'request' => $this->request,
            'navFile' => (string) $this->app->config('nav_file', ''),
            'path' => $this->request->path,
            'member' => $rows[0],
            'fields' => $fields,
            'error' => $error,
            'csrf' => $this->session->csrfToken(),
            'loggedIn' => true,
            'isAdmin' => true,
        ]);
    }

    /** The confirm step before a delete: asks what happens to their stories. */
    #[AuthAttr]
    public function remove(string $id): Response|string
    {
        // The live-session check already read the viewer's role; the card is the one content query.
        $refused = Adminness::adminFromSession($this->db, $this->session);
        if ($refused !== null) return $refused;
        $card = $this->card($id);
        if ($card === null) return new Response(\App\Lang::t('error.not_found'), 404);
        return $this->removeForm($card, null);
    }

    /** The live "Found X" line under the pen name field on the delete card.
     *  One lookup on the pen name's unique index, with the same eligibility
     *  the delete itself applies, so the line never promises what the
     *  delete would refuse. Plain JSON; the page works without it. */
    #[AuthAttr]
    public function heir(): Response
    {
        $refused = Adminness::adminFromSession($this->db, $this->session);
        if ($refused !== null) return $refused;
        $name = trim((string) ($this->request->get['penname'] ?? ''));
        $state = 'none';
        $message = '';
        $row = $name === '' ? null : $this->db->one(
            'SELECT id, penname, role FROM users WHERE penname = ? COLLATE NOCASE AND approved_at IS NOT NULL AND email_verified_at IS NOT NULL AND is_locked = 0',
            [mb_substr($name, 0, 100)]);
        if ($row !== null && (int) $row['id'] === (int) ($this->request->get['for'] ?? 0)) {
            [$state, $message] = ['self', \App\Lang::t('adminmembers.heir_self')];
        } elseif ($row !== null) {
            [$state, $message] = ['found', \App\Lang::t('adminmembers.heir_found', ['name' => (string) $row['penname'], 'role' => \App\Lang::t('adminmembers.heir_role.' . $row['role'])])];
        } elseif ($name !== '') {
            $message = \App\Lang::t('adminmembers.heir_none');
        }
        return (new Response(json_encode(['state' => $state, 'message' => $message], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), 200))
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Cache-Control', 'private, no-store')->withHeader('X-Robots-Tag', 'noindex');
    }

    /** Delete a member. The account row is scrubbed and locked rather than
     *  dropped: the database would cascade-delete their stories, series and
     *  lists with the row, and a soft-deleted story should stay recoverable.
     *  Email, penname, bio and password are wiped, so the address is free to
     *  register again. Stories either move to another member or are
     *  soft-deleted. */
    #[AuthAttr] #[Post]
    public function destroy(string $id): Response|string
    {
        $gate = Adminness::requireAdmin($this->db, $this->session);
        if ($gate instanceof Response) return $gate;
        $target = $this->target($id);
        if ($target === null) return new Response(\App\Lang::t('error.not_found'), 404);
        $refuse = fn (string $key): Response => new Response($this->removeForm($target, \App\Lang::t($key)), 422);
        if ((int) $target['id'] === (int) $gate['id']) return $refuse('adminmembers.err_self_delete');
        if ($this->isDeleted($target)) return $refuse('adminmembers.err_deleted');
        if ($this->isLastAdmin($target)) return $refuse('adminmembers.err_last_admin');
        $choice = $this->request->postStr('stories');
        if (!in_array($choice, ['move', 'remove'], true)) return $refuse('adminmembers.err_choose');
        $heir = null;
        $findHeir = fn (): ?array => $this->db->one(
            'SELECT id FROM users WHERE penname = ? COLLATE NOCASE AND approved_at IS NOT NULL AND email_verified_at IS NOT NULL AND is_locked = 0 AND id != ?',
            [trim($this->request->postStr('penname')), (int) $target['id']]);
        if ($choice === 'move') {
            $heir = $findHeir();
            if ($heir === null) return $refuse('adminmembers.err_heir');
        }
        $uid = (int) $target['id'];
        $avatarFile = '';
        $retired = [];
        $this->db->begin();
        try {
            // The heir was checked before the transaction opened; a lock or delete
            // in between must not leave the stories on a locked account.
            if ($heir !== null && ($heir = $findHeir()) === null) {
                $this->db->rollBack();
                return $refuse('adminmembers.err_heir');
            }
            \App\Extension\Gate::beforeDelete($this->db, 'account', $uid);
            if ($heir !== null) {
                $heirId = (int) $heir['id'];
                $this->db->query('DELETE FROM coauthors WHERE user_id = ? AND story_id IN (SELECT id FROM stories WHERE author_id = ?)', [$heirId, $uid]);
                $this->db->query('UPDATE stories SET author_id = ? WHERE author_id = ?', [$heirId, $uid]);
                $this->db->query('UPDATE series SET owner_id = ? WHERE owner_id = ?', [$heirId, $uid]);
            } else {
                $this->db->query('UPDATE stories SET deleted_at = ? WHERE author_id = ? AND deleted_at IS NULL', [date('c'), $uid]);
            }
            $this->db->query('DELETE FROM coauthors WHERE user_id = ?', [$uid]);
            // The row is scrubbed, not dropped, so the cascade never retires
            // the editor's rows. Save keys die with the account. Uploaded
            // images follow the stories: to the heir, or out with them.
            $this->db->query('DELETE FROM chapter_save_requests WHERE user_id = ?', [$uid]);
            $this->db->query('DELETE FROM profile_field_values WHERE user_id = ?', [$uid]);
            if ($heir !== null) {
                $this->db->query('UPDATE author_images SET owner_id = ?, upload_key = NULL WHERE owner_id = ?', [(int) $heir['id'], $uid]);
            } else {
                foreach ($this->db->all('SELECT path FROM author_images WHERE owner_id = ?', [$uid]) as $img) $retired[] = basename((string) $img['path']);
                $this->db->query('DELETE FROM author_images WHERE owner_id = ?', [$uid]);
            }
            // The picture is scrubbed with the account, not left serving from
            // /uploads (the self-delete path unlinks it too). basename() keeps
            // the delete inside the configured uploads dir. The file goes only
            // after the commit, so a failed commit never leaves a row pointing
            // at a missing file.
            if ((string) ($target['avatar_path'] ?? '') !== '') {
                $dir = rtrim((string) ($this->app->config('uploads')['dir'] ?? dirname(__DIR__, 3) . '/public/uploads'), '/');
                $avatarFile = $dir . '/' . basename((string) $target['avatar_path']);
            }
            // Pending tokens die with the account; the email-keyed ones need
            // the address from before the scrub.
            $this->db->query('DELETE FROM email_changes WHERE user_id = ?', [$uid]);
            // no cascade reaches these: the row stays. Works fall back to whoever holds them now.
            $this->db->query('DELETE FROM pseuds WHERE user_id = ?', [$uid]);
            $this->db->query('DELETE FROM login_links WHERE user_id = ?', [$uid]);
            $this->db->query('DELETE FROM password_resets WHERE email = ?', [(string) $target['email']]);
            $this->db->query('DELETE FROM email_verifications WHERE email = ?', [(string) $target['email']]);
            $this->db->query(
                "UPDATE users SET email = ?, password_hash = ?, penname = NULL, profile_slug = NULL, bio = '', avatar_path = NULL,
                        support_url = NULL, legacy_md5 = NULL, legacy_bcrypt = NULL, role = 'member', is_admin = 0, is_locked = 1
                 WHERE id = ?",
                ['deleted-' . $uid . \App\AccountSecurity::DELETED_EMAIL_SUFFIX, password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), $uid]);
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
        \App\StorageQuota::forApp($this->app)->removeFiles($retired); // the rows are gone, so the in-use check lets them go
        if ($avatarFile !== '') {
            \App\StorageQuota::forApp($this->app)->release((int) @filesize($avatarFile)); // release before the unlink, the delete-path order
            @unlink($avatarFile);
        }
        \App\ActivityLog::record($this->db, (int) $gate['id'], 'members.delete', 'member ' . $uid . ($heir !== null ? ', stories moved' : ', stories removed'));
        // Stories, series and author pages all changed hands: clear the lot.
        \App\CachePurge::run($this->app, $this->db);
        return \App\Saved::to('/adminmembers', \App\CachePurge::savedCode($this->app));
    }

    private function target(string $id): ?array
    {
        if (preg_match('#^[1-9][0-9]{0,9}$#', $id) !== 1) return null;
        return $this->db->one('SELECT id, penname, email, role, is_locked, profile_slug, avatar_path FROM users WHERE id = ?', [(int) $id]);
    }

    /** The member and what deleting them would touch, in one statement. */
    private function card(string $id): ?array
    {
        if (preg_match('#^[1-9][0-9]{0,9}$#', $id) !== 1) return null;
        return $this->db->one(
            'SELECT u.id, u.penname, u.email, u.role, u.is_locked, u.profile_slug, u.avatar_path, u.created_at,
                    (SELECT COUNT(*) FROM stories s WHERE s.author_id = u.id AND s.deleted_at IS NULL) AS stories,
                    (SELECT COUNT(*) FROM chapters c JOIN stories s ON s.id = c.story_id WHERE s.author_id = u.id AND s.deleted_at IS NULL) AS chapters,
                    (SELECT COUNT(*) FROM reports r JOIN stories s ON s.id = r.story_id WHERE s.author_id = u.id AND r.resolved_at IS NULL) AS open_reports
             FROM users u WHERE u.id = ?', [(int) $id]);
    }

    private function isDeleted(array $target): bool
    {
        return \App\AccountSecurity::isDeletedEmail((string) $target['email']);
    }

    /** True when the target is an admin who can sign in and no other
     *  sign-in-capable admin exists. */
    private function isLastAdmin(array $target): bool
    {
        if ($target['role'] !== 'admin' || (int) $target['is_locked'] === 1) return false;
        return (int) $this->db->one("SELECT COUNT(*) c FROM users WHERE role = 'admin' AND is_locked = 0 AND id != ?", [(int) $target['id']])['c'] === 0;
    }

    private function purgeMember(array $target): void
    {
        $cache = \App\StaticCache\Cache::configured($this->app);
        if ((string) $target['profile_slug'] !== '') $cache->purgeUser((string) $target['profile_slug']);
        $cache->purgeAuthors();
        \App\CachePurge::run($this->app, $this->db); // the edge holds public pages for hours; lockouts must reach it too
    }

    /** The delete card; a target loaded by target() gets its counts here, the page's own card already has them. */
    private function removeForm(array $target, ?string $error): string
    {
        $title = \App\Lang::t('adminmembers.remove_heading');
        return $this->view->render('adminmembers/remove', [
            'title' => $title,
            'head' => $this->head()->withTitle($title)->withCanonical($this->request->path)->withNoindex(),
            'theme' => \App\Theme::current($this->request),
            'request' => $this->request,
            'navFile' => (string) $this->app->config('nav_file', ''),
            'path' => $this->request->path,
            'member' => isset($target['stories']) ? $target : ($this->card((string) $target['id']) ?? $target),
            'error' => $error,
            'csrf' => $this->session->csrfToken(),
            'loggedIn' => true,
            'isAdmin' => true,
        ]);
    }

    private function head(): \App\Seo\Head
    {
        return \App\Seo\Head::make(
            siteName: (string) $this->app->config('site_name', 'Kiption'),
            ogImage: (string) $this->app->config('og_image', ''),
            baseUrl: rtrim((string) $this->app->config('base_url', ''), '/'),
        );
    }

    /** Coerced page param: junk, zero and negatives become page 1. */
    private function page(): int
    {
        return max(1, (int) ($this->request->get['page'] ?? 1));
    }

    /** Overflow guard (the BrowseController idiom): a hostile page value must
     *  not push the offset past int range into a repository TypeError. */
    private function paginate(): array
    {
        $perPage = max(1, (int) $this->app->config('items_per_page', 20));
        $page = min($this->page(), intdiv(PHP_INT_MAX, $perPage));
        return [$perPage, ($page - 1) * $perPage];
    }
}
