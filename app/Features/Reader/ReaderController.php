<?php // app/Features/Reader/ReaderController.php
namespace App\Features\Reader;
use Kip\{Database, Session};
use Kip\Http\{Request, Response};
use Kip\Routing\{Auth as AuthAttr, Post};

final class ReaderController
{
    /** Bookmark notes cap; README/DBMAP document it as 500 characters. */
    private const NOTE_MAX = 500;

    public function __construct(
        private Request $request,
        private Database $db,
        private Session $session,
    ) {}

    #[Post]
    public function settings(): Response
    {
        // Reset (the D1 desktop panel's link): everything back to defaults in
        // one post; the default-equal path below then clears both cookies.
        $reset = $this->request->postStr('reset') === '1';
        $theme = $reset ? 'auto' : $this->request->postStr('theme');
        $theme = in_array($theme, \App\Theme::VALUES, true) ? $theme : 'auto';
        // A post with no typography field at all is the header's theme-only
        // control: keep what this device already chose instead of resetting it.
        $typed = array_intersect(['size', 'typeface', 'spacing', 'paragraphs', 'width', 'mode'], array_keys($this->request->post)) !== [];
        $prefs = $reset ? new Prefs() : (!$typed ? Prefs::current($this->request) : Prefs::fromParts(...array_map(
            fn (string $k): string => $this->request->postStr($k),
            ['size', 'typeface', 'spacing', 'paragraphs', 'width', 'mode'])));
        $to = \App\Redirects::safeReturn($this->request->postStr('return_to'));

        // Write-through for members (phase 12d): the user_prefs row re-syncs
        // the cookie at the next login (AuthController::redirectWithPrefCookies). Guests stay cookie-only.
        // Auto stores NULL (029): the login sync then sets no theme cookie, so
        // the member's devices follow their own OS setting.
        $me = \App\Viewer::id($this->request, $this->session, $this->db); // a revoked session writes no member row
        if ($me !== 0 && \App\Features::on('perusertheme')) {
            $this->db->query(
                'INSERT INTO user_prefs (user_id, theme) VALUES (?, ?) ON CONFLICT(user_id) DO UPDATE SET theme = excluded.theme',
                [$me, $theme === 'auto' ? null : $theme]);
        }

        // Cache-bypass economy (codex finding): a cookie-bearing request never
        // hits the static cache, so cookies are only set when they carry real
        // information. theme=auto and all-default typography CLEAR their
        // cookies - a visitor who saves defaults keeps full cache hits.
        // Cookie::pref (no HttpOnly): the enhancement layer rewrites both on
        // every control move, and browsers refuse to overwrite an HttpOnly
        // cookie from document.cookie.
        if ($me !== 0) \App\ActivityLog::record($this->db, $me, 'reader.settings', $reset ? 'reset' : '');
        $r = Response::redirect($to);
        $r = $r->withAddedHeader('Set-Cookie', \App\Cookie::pref(\App\Theme::COOKIE, $theme === 'auto' ? '' : $theme));
        $isDefault = $prefs->cookieValue() === (new Prefs())->cookieValue();
        return $r->withAddedHeader('Set-Cookie', \App\Cookie::pref(Prefs::COOKIE, $isDefault ? '' : $prefs->cookieValue()));
    }

    /** The pass-gate unlock: verify against the row's hash, mark the
     *  session, back to where the reader came from. Failures redirect with
     *  gate=wrong; a query-bearing return_to is never cached, and the
     *  /reader rate bucket throttles guessing. */
    #[Post]
    public function unlock(): Response
    {
        $to = \App\Redirects::safeReturn($this->request->postStr('return_to'));
        $table = $this->request->postStr('table');
        $id = (int) $this->request->postStr('id');
        $password = $this->request->postStr('password');
        if (!in_array($table, ['story', 'chapter'], true) || $id < 1 || $password === '') {
            return Response::redirect($to);
        }
        $hash = ($table === 'story'
            ? $this->db->one('SELECT access_hash FROM stories WHERE id = ?', [$id])['access_hash'] ?? null
            : $this->db->one('SELECT access_hash FROM chapters WHERE id = ?', [$id])['access_hash'] ?? null);
        if (is_string($hash) && $hash !== '' && password_verify($password, $hash)) {
            \App\Access::unlock($this->session, $table, $id, $hash);
            \App\ActivityLog::by($this->db, $this->session, 'reader.unlock', $table . ' ' . $id);
            return Response::redirect($to);
        }
        return Response::redirect($to . (str_contains($to, '?') ? '&' : '?') . 'gate=wrong');
    }

    /** (story, chapter) by slug + validated position in ONE query, behind
     *  StoryController::read()'s exact restricted gate (CAST is load-bearing:
     *  a bare ? != 0 would compare across storage classes and fail the gate
     *  open for guests). Members bookmark what they may read; null (the
     *  caller's 404) otherwise. The acting member comes from the session;
     *  the $me === 0 refusal is defense in depth, since the kernel's Auth
     *  gate already rejects logged-out callers and user ids start at 1.
     *  @return array{me: int, sid: int, cid: int}|null */
    private function bookmarkTarget(string $slug, string $position): ?array
    {
        $me = (int) ($this->session->get('user_id') ?? 0);
        if ($me === 0) return null;
        $row = $this->db->one(
            'SELECT s.id AS sid, c.id AS cid, r.is_adult' . \App\Extension\Gate::column('chapter', 'c', 'gate') . ' FROM stories s
             JOIN chapters c ON c.story_id = s.id AND c.position = ? AND c.validated = 1
             JOIN ratings r ON r.id = s.rating_id
             WHERE s.slug = ? AND s.validated = 1 AND s.deleted_at IS NULL
               AND (s.is_restricted = 0 OR CAST(? AS INTEGER) != 0)',
            [(int) $position, $slug, $me]);
        if ($row === null) return null;
        // The adult gate read() enforces (review): members bookmark what they
        // may read, so an unacknowledged adult story refuses the bookmark.
        if (\App\AgeGate::blocks($row, $this->request)) return null;
        return ['me' => $me, 'sid' => (int) $row['sid'], 'cid' => (int) $row['cid'], 'gated' => isset($row['gate'])];
    }

    private static function backToChapter(string $slug, string $position): Response
    {
        return Response::redirect('/story/read/' . $slug . '/' . (int) $position);
    }

    #[AuthAttr] #[Post]
    public function bookmarkAdd(string $slug, string $position): Response
    {
        $row = $this->bookmarkTarget($slug, $position);
        if ($row === null) { return new Response(\App\Lang::t('error.not_found'), 404); }
        $note = mb_substr(trim($this->request->postStr('note')), 0, self::NOTE_MAX);
        // SQLite's json_object returns NULL for invalid UTF-8, which would
        // blank the member's whole bookmarks blob (the sheet renders "none
        // yet" while rows exist). Scrub garbage bytes to U+FFFD.
        $note = mb_scrub($note, 'UTF-8');
        // Only the note form sends the field. The ribbon button does not, so a
        // repeat bookmark (double click, resubmit, stale tab) keeps the note.
        $hasNote = array_key_exists('note', $this->request->post);
        // One statement re-checks the chapter at write time: deleted or
        // unpublished since bookmarkTarget read it, the insert writes no row
        // (never a foreign-key 500 from migration 030's cascade keys).
        $this->write(fn () => $this->db->query(
            'INSERT INTO bookmarks (user_id, story_id, chapter_id, note)
             SELECT ?, ?, ?, ? WHERE EXISTS (SELECT 1 FROM chapters WHERE id = ? AND validated = 1)
             ON CONFLICT(user_id, story_id, chapter_id) DO UPDATE SET note = '
             . ($hasNote ? 'excluded.note' : 'bookmarks.note'),
            [$row['me'], $row['sid'], $row['cid'], $note, $row['cid']]));
        \App\ActivityLog::record($this->db, $row['me'], 'bookmarks.add', $slug . ' ch ' . (int) $position);
        return self::backToChapter($slug, $position);
    }

    /** The infinite module's progress write: an appended chapter has become
     *  the one on screen (the fragment GET never records, since it is often
     *  a prefetch). The bookmark gates apply, recordProgress never moves
     *  the marker backwards, and the answer is an empty 204. */
    #[AuthAttr] #[Post]
    public function progress(string $slug, string $position): Response
    {
        $row = $this->bookmarkTarget($slug, $position);
        if ($row === null) { return new Response(\App\Lang::t('error.not_found'), 404); }
        if ($row['gated']) return new Response('', 204); // a teaser is not the chapter: nothing to record
        $this->write(fn () => (new \App\Repositories\EngagementRepository($this->db))->recordProgress($row['me'], $row['sid'], (int) $position));
        return new Response('', 204);
    }

    #[AuthAttr] #[Post]
    public function bookmarkRemove(string $slug, string $position): Response
    {
        $row = $this->bookmarkTarget($slug, $position);
        if ($row === null) { return new Response(\App\Lang::t('error.not_found'), 404); }
        $this->write(fn () => $this->db->query(
            'DELETE FROM bookmarks WHERE user_id = ? AND story_id = ? AND chapter_id = ?',
            [$row['me'], $row['sid'], $row['cid']]));
        \App\ActivityLog::record($this->db, $row['me'], 'bookmarks.remove', $slug . ' ch ' . (int) $position);
        return self::backToChapter($slug, $position);
    }

    /** One transaction per action, rolled back if the write throws (busy,
     *  constraint), so a long-lived worker never inherits an open one. */
    private function write(callable $fn): void
    {
        $this->db->begin();
        try {
            $fn();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
