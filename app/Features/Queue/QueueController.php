<?php // app/Features/Queue/QueueController.php
namespace App\Features\Queue;
use Kip\{App, Database, Http\Request, Http\Response, Session, View};
use Kip\Routing\{Auth as AuthAttr, Post};
use App\Adminness;
use App\Repositories\AuthoringRepository;

final class QueueController
{
    public function __construct(
        private View $view, private Request $request, private Database $db,
        private Session $session, private App $app, private \App\MailGuard $mailer,
    ) {}

    /** The ready-made reasons the in-place Remove offers. The page posts the
     *  key; the words come from the language file here, never from the form. */
    public const PRESETS = ['policy', 'content', 'spam', 'quality'];
    /** Ready-made reasons for turning down a sign-up. */
    public const MEMBER_PRESETS = ['rules', 'spam', 'verify'];

    #[AuthAttr]
    public function index(): Response|string
    {
        $rows = (new AuthoringRepository($this->db))->queueRows((int) $this->session->get('user_id'));
        $moderator = null;
        foreach ($rows as $r) {
            if ($r['k'] === '0gate') { $moderator = $r; break; }
        }
        if ($moderator === null) return new Response(\App\Lang::t('error.forbidden'), 403);
        // The admin sidebar and phone tab carry what this page already counted.
        \App\AdminNav::waiting(['/queue' => count($rows) - 1]);
        return $this->view->render('queue/index', [
            'title' => \App\Lang::t('queue.heading'),
            'head' => $this->head()->withTitle(\App\Lang::t('queue.heading'))->withCanonical('/queue')->withNoindex(),
            'theme' => \App\Theme::current($this->request),
            'request' => $this->request,
            'navFile' => (string) $this->app->config('nav_file', ''),
            'path' => $this->request->path,
            'rows' => $rows,
            'gateQueue' => \App\Extension\Gate::slot('queue', ['value' => $moderator['d'] ?? null]),
            'tab' => (string) ($this->request->get['tab'] ?? ''),
            'item' => (int) ($this->request->get['item'] ?? 0),
            'presets' => self::PRESETS, 'memberPresets' => self::MEMBER_PRESETS,
            'csrf' => $this->session->csrfToken(),
            'loggedIn' => true,
            // the gate row already carries the viewer's role (c): the layout's
            // operator block costs no extra query here (the Task 4 ruling)
            'isAdmin' => ($moderator['c'] ?? '') === 'admin',
            'staff' => true, // moderators get the saved line too
        ]);
    }

    /** A waiting story read in full. The public page stays closed until approval. */
    #[AuthAttr]
    public function preview(string $id): Response|string
    {
        if (!$this->moderator()) return new Response(\App\Lang::t('error.forbidden'), 403);
        $rows = $this->db->all(
            'SELECT s.title, s.summary, s.notes, ' . \App\Pseud::byline('au', 's.pseud_id') . ' AS penname, ch.position, ch.title AS ch_title, ch.notes_before, ch.content, ch.notes_after
             FROM stories s JOIN users au ON au.id = s.author_id
             LEFT JOIN chapters ch ON ch.story_id = s.id AND ch.is_draft = 0
             WHERE s.id = ? AND s.validated = 0 AND s.is_draft = 0 AND s.deleted_at IS NULL
             ORDER BY ch.position', [(int) $id]);
        if ($rows === []) return new Response(\App\Lang::t('error.not_found'), 404);
        return $this->view->render('queue/preview', [
            'title' => $rows[0]['title'],
            'head' => $this->head()->withTitle((string) $rows[0]['title'])->withNoindex(),
            'theme' => \App\Theme::current($this->request),
            'request' => $this->request,
            'navFile' => (string) $this->app->config('nav_file', ''),
            'path' => $this->request->path,
            'rows' => $rows,
            'csrf' => $this->session->csrfToken(),
            'loggedIn' => true,
            'staff' => true,
        ]);
    }

    #[AuthAttr] #[Post]
    public function story(string $id, string $op): Response
    {
        if (!$this->moderator()) return new Response(\App\Lang::t('error.forbidden'), 403);
        if ($op !== 'approve' && $op !== 'remove') return new Response(\App\Lang::t('error.not_found'), 404);
        if ($op === 'remove' && !\App\Confirm::given($this->request)) return $this->ask('queue.confirm_remove', 'common.remove');
        $repo = new AuthoringRepository($this->db);
        if ($op === 'approve' && ($to = $repo->reviewElsewhere('story', (int) $id)) !== null) return Response::redirect($to);
        $info = $this->db->one(
            'SELECT s.title, u.email, u.penname FROM stories s JOIN users u ON u.id = s.author_id
             WHERE s.id = ? AND s.validated = 0 AND s.deleted_at IS NULL', [(int) $id]);
        $coords = $op === 'approve' ? $repo->approveStory((int) $id) : $repo->removeStory((int) $id);
        if ($coords !== null) {
            $this->purge($coords[0], $coords[1], $coords[2], $coords[3], $coords[4]);
            (\App\StaticCache\Cache::configured($this->app))->purgeAuthors(); // story counts changed
            \App\CachePurge::run($this->app, $this->db); // the edge holds public pages for hours; removals must leave it too
            if ($op === 'approve') $this->notifyPublish($coords[0]);
            \App\ActivityLog::by($this->db, $this->session, 'queue.story_' . $op, (string) ($info['title'] ?? $coords[0]));
            if ($info !== null) {
                $base = rtrim((string) $this->app->config('base_url', 'http://localhost:8080'), '/');
                $this->mailApplicant($op === 'approve' ? 'story_accepted' : 'story_rejected', (string) $info['email'], [
                    '{title}' => (string) $info['title'],
                    '{url}' => $base . '/story/view/' . $coords[0],
                    '{reason}' => $this->reason('queue.default_story_reason'),
                ]);
            }
        }
        return \App\Saved::to('/queue', $op === 'approve' ? 'approved' : 'removed');
    }

    #[AuthAttr] #[Post]
    public function chapter(string $id, string $op): Response
    {
        if (!$this->moderator()) return new Response(\App\Lang::t('error.forbidden'), 403);
        if ($op !== 'approve' && $op !== 'remove') return new Response(\App\Lang::t('error.not_found'), 404);
        if ($op === 'remove' && !\App\Confirm::given($this->request)) return $this->ask('queue.confirm_remove', 'common.remove');
        $repo = new AuthoringRepository($this->db);
        if ($op === 'approve' && ($to = $repo->reviewElsewhere('chapter', (int) $id)) !== null) return Response::redirect($to);
        $coords = $op === 'approve' ? $repo->approveChapter((int) $id) : $repo->removeChapter((int) $id);
        if ($coords !== null) {
            $this->purge($coords[0], $coords[1], $coords[2], $coords[3], $coords[4]);
            \App\CachePurge::run($this->app, $this->db); // the edge holds public pages for hours; removals must leave it too
            if ($op === 'approve' && empty($coords[5])) $this->notifyPublish($coords[0]); // a later release announces itself
            \App\ActivityLog::by($this->db, $this->session, 'queue.chapter_' . $op, 'chapter ' . (int) $id . ' of ' . $coords[0]);
        }
        return \App\Saved::to('/queue', $op === 'approve' ? 'approved' : 'removed');
    }

    #[AuthAttr] #[Post]
    public function member(string $id, string $op): Response
    {
        if (!$this->moderator()) return new Response(\App\Lang::t('error.forbidden'), 403);
        if ($op === 'reject' && !\App\Confirm::given($this->request)) return $this->ask('queue.confirm_reject', 'queue.reject');
        if ($op === 'approve') {
            $done = $this->db->query('UPDATE users SET approved_at = ? WHERE id = ? AND approved_at IS NULL', [date('c'), (int) $id])->rowCount();
            if ($done === 1) \App\ActivityLog::by($this->db, $this->session, 'queue.member_approve', 'member ' . (int) $id);
        } elseif ($op === 'reject') {
            $who = $this->db->one('SELECT email, penname FROM users WHERE id = ? AND approved_at IS NULL AND is_locked = 0 AND role = \'member\'', [(int) $id]);
            $locked = $this->db->query("UPDATE users SET is_locked = 1 WHERE id = ? AND approved_at IS NULL AND role = 'member'", [(int) $id])->rowCount();
            if ($locked === 1) \App\ActivityLog::by($this->db, $this->session, 'queue.member_reject', 'member ' . (int) $id);
            if ($who !== null && $locked === 1) {
                $this->mailApplicant('member_rejected', (string) $who['email'], [
                    '{penname}' => (string) ($who['penname'] ?? ''),
                    '{reason}' => $this->reason('queue.default_member_reason', true),
                ]);
            }
        }
        // Both ops change directory membership: approve completes an
        // approval-mode member, reject locks them out of the listing.
        (\App\StaticCache\Cache::configured($this->app))->purgeAuthors();
        \App\CachePurge::run($this->app, $this->db); // the edge holds public pages for hours; lockouts must reach it too
        // Approving from the members list goes back to that list, same filter and page.
        $back = $this->request->postStr('back');
        $to = preg_match('#^/adminmembers(\?[A-Za-z0-9_=&%.+-]*)?$#D', $back) === 1 ? $back : '/queue';
        return \App\Saved::to($to, $op === 'approve' ? 'approved' : 'rejected');
    }

    /** Decide a takedown request: restore the suspended image, or uphold the
     *  request and delete the image for good. Both are logged. A request that
     *  is no longer waiting is ignored, so a double click changes nothing. */
    #[AuthAttr] #[Post]
    public function takedown(string $id, string $op): Response
    {
        if (!$this->moderator()) return new Response(\App\Lang::t('error.forbidden'), 403);
        if ($op !== 'restore' && $op !== 'uphold') return new Response(\App\Lang::t('error.not_found'), 404);
        if ($op === 'uphold' && !\App\Confirm::given($this->request)) return $this->ask('queue.confirm_uphold', 'queue.takedown_uphold');
        $by = (int) $this->session->get('user_id');
        $take = \App\Features\Takedown\ImageTakedown::forApp($this->db, $this->app);
        $name = basename((string) ($take->waiting((int) $id)['path'] ?? ''));
        if ($op === 'restore') {
            $done = $take->restore((int) $id, $by);
        } else {
            $bytes = $take->uphold((int) $id, $by);
            $done = $bytes !== null;
            if ($done) \App\StorageQuota::forApp($this->app)->release($bytes);
        }
        if ($done) {
            (\App\StaticCache\Cache::configured($this->app))->purgeAll(); // a restored avatar or cover shows again
            \App\CachePurge::run($this->app, $this->db);
            \App\ActivityLog::by($this->db, $this->session, 'takedown.' . $op, 'request ' . (int) $id . ': ' . $name);
        }
        return \App\Saved::to('/queue?tab=takedowns', $op === 'restore' ? 'restored' : 'removed');
    }

    /** The suspended image itself, for the moderator deciding on it. It lives
     *  outside the public uploads folder, so this is the only way to see it. */
    #[AuthAttr]
    public function image(string $id): Response
    {
        if (!$this->moderator()) return new Response(\App\Lang::t('error.forbidden'), 403);
        $file = \App\Features\Takedown\ImageTakedown::forApp($this->db, $this->app)->quarantined((int) $id);
        if ($file === null) return new Response(\App\Lang::t('error.not_found'), 404);
        $type = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp'][strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? null;
        if ($type === null) return new Response(\App\Lang::t('error.not_found'), 404);
        return new Response((string) file_get_contents($file), 200, [
            'Content-Type' => $type, 'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store', 'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    /** The moderator's typed reason, or a polite default when left empty. */
    private function reason(string $defaultKey, bool $member = false): string
    {
        $reason = trim($this->request->postStr('reason'));
        if ($reason === '') {
            $preset = $this->request->postStr('reason_preset');
            if (in_array($preset, $member ? self::MEMBER_PRESETS : self::PRESETS, true)) {
                $reason = \App\Lang::t(($member ? 'queue.mpreset_' : 'queue.preset_') . $preset);
            }
        }
        return $reason !== '' ? $reason : \App\Lang::t($defaultKey);
    }

    /** Send a decision mail through the editable template. A failed send
     *  never undoes the decision. */
    private function mailApplicant(string $template, string $to, array $pairs): void
    {
        if ($to === '' || \App\AccountSecurity::isReservedEmail($to)) return;
        [$subject, $body] = \App\Templates::get($this->db, $template, ...\App\Templates::pair($template));
        try {
            $this->mailer->send($to, strtr($subject, $pairs), strtr($body, $pairs));
        } catch (\Throwable $e) {
            error_log("{$template} mail failed: " . $e->getMessage());
        }
    }

    /** The question page before a removal or a rejection (scripting off, or a
     *  post that did not confirm). Only reached after the moderator gate. */
    private function ask(string $question, string $yes): Response
    {
        $isAdmin = !(Adminness::requireAdmin($this->db, $this->session) instanceof Response);
        return new Response(\App\Confirm::page($this->view, $this->request, $this->session, $this->app, $question, $yes, '/queue', $isAdmin,
            ['reason' => mb_substr(trim($this->request->postStr('reason')), 0, 1000),
             'reason_preset' => in_array($this->request->postStr('reason_preset'), array_merge(self::PRESETS, self::MEMBER_PRESETS), true) ? $this->request->postStr('reason_preset') : '']));
    }

    private function moderator(): bool
    {
        return !(Adminness::requireModerator($this->db, $this->session) instanceof Response);
    }

    private function purge(string $slug, array $cats, array $seriesSlugs = [], string|array $authorSlug = '', array $challengeSlugs = []): void
    {
        // The list rider (finding 4): approve flips validated (a story joins
        // every public list's guest render), remove soft-deletes (it leaves).
        // The challenge rider (F1) rides the same flips: item chapter counts
        // and story visibility shift. Caller-side lookup: Cache stays DB-free.
        $storyId = (int) ($this->db->one('SELECT id FROM stories WHERE slug = ?', [$slug])['id'] ?? 0);
        $listSlugs = (new \App\Repositories\ListsRepository($this->db))->publicListSlugsForStory($storyId);
        (\App\StaticCache\Cache::configured($this->app))
            ->purgeStory($slug, $cats, $seriesSlugs, $authorSlug, $listSlugs, $challengeSlugs);
    }

    private function notifyPublish(string $slug): void
    {
        (new \App\PublishFanout($this->db, $this->mailer,
            rtrim((string) $this->app->config('base_url', 'http://localhost:8080'), '/')))->publish($slug);
    }

    private function head(): \App\Seo\Head
    {
        return \App\Seo\Head::make(
            siteName: (string) $this->app->config('site_name', 'Kiption'),
            ogImage: (string) $this->app->config('og_image', ''),
            baseUrl: rtrim((string) $this->app->config('base_url', ''), '/'),
        );
    }
}
