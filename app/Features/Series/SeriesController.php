<?php // app/Features/Series/SeriesController.php
namespace App\Features\Series;
use Kip\{App, Database, Http\Request, Http\Response, Session, View};
use Kip\Routing\{Auth as AuthAttr, Post};
use App\Repositories\SeriesRepository;

final class SeriesController
{
    /** The story cover's throttle numbers (the profile_save shape). */
    private const COVER_MAX_PER_MEMBER = 10;
    private const COVER_MAX_PER_IP = 30;

    public function __construct(
        private View $view,
        private Request $request,
        private Session $session,
        private App $app,
        private Database $db,
        private SeriesRepository $series,
        private \Kip\Storage $storage,
    ) {}

    /** The /series index (comp nav surface). Series has no feature flag; the
     *  owner's series_on setting (on by default) is its only switch, and every
     *  action answers 404 while it is off. Otherwise the page renders
     *  200 for every viewer. Guest-rendered and paged like
     *  /browse/recent: the ?page param coerces by the max(1,(int)) rule and a
     *  page past the end is an empty list, still 200. */
    public function index(): Response|string
    {
        if (!\App\Settings::on('series_on')) return new Response(\App\Lang::t('error.not_found'), 404);
        $page = max(1, (int) ($this->request->get['page'] ?? 1)); // the junk page-param coercion
        $perPage = max(1, (int) $this->app->config('items_per_page', 20));
        // Overflow guard: a hostile page=99999999999999999999 must not make
        // the offset a float (the BrowseController::paginate rule).
        $page = min($page, intdiv(PHP_INT_MAX, $perPage));
        // App\Viewer::id keeps the cookieless cacheable path session-free and
        // reads a session revoked by a password change as a guest.
        $me = \App\Viewer::id($this->request, $this->session, $this->db);
        // One extra row decides "older" exactly: a total that is a multiple
        // of the page size no longer links to an empty page.
        $seriesRows = $this->series->indexPage($perPage + 1, ($page - 1) * $perPage, $me);
        $hasOlder = count($seriesRows) > $perPage;
        $seriesRows = array_slice($seriesRows, 0, $perPage);
        return $this->view->render('series/index', [
            'title' => \App\Lang::t('series.index_heading'),
            'head' => $this->head()->withTitle(\App\Lang::t('series.index_heading'))->withCanonical($this->request->path),
            'theme' => \App\Theme::current($this->request),
            'request' => $this->request,
            'loggedIn' => $me !== 0,
            'navFile' => (string) $this->app->config('nav_file', ''),
            'baseUrl' => '/series',
            'series' => $seriesRows,
            'hasOlder' => $hasOlder,
            'page' => $page,
        ]);
    }

    public function view(string $slug): Response|string
    {
        if (!\App\Settings::on('series_on')) return new Response(\App\Lang::t('error.not_found'), 404);
        // viewer resolves the item-visibility gates; a revoked session is a guest
        $me = \App\Viewer::id($this->request, $this->session, $this->db);
        // The mute gate (finding 9): the item branch filters only while the
        // flag is on; $me itself keeps driving the visibility gates.
        $page = $this->series->seriesPage($slug, $me, \App\Features::on('mute') ? $me : 0);
        if ($page === null) return new Response(\App\Lang::t('error.not_found'), 404);
        $s = $page['series'];
        $isOwner = $me !== 0 && $me === $s['owner_id'];   // folded into the one query
        $isAdmin = $s['is_admin'] === 1;                  // (plan review findings 9+12: no
        $items = $page['items'];                          // Adminness call, no second query)
        $head = $this->head()->withTitle($s['title'])
            ->withDescription($s['summary'] !== '' ? $s['summary'] : \App\Lang::t('series.meta_by', ['name' => $s['owner_penname']]))
            ->withCanonical('/series/view/' . $slug);
        $jsonLd = [];
        foreach ($items as $i => $it) {
            // absolute urls: Head.php's own rule for JSON-LD, the bookJsonLd precedent
            if ($it['confirmed'] === 1) $jsonLd[] = ['@type' => 'ListItem', 'position' => $i + 1, 'url' => $head->url('/story/view/' . $it['slug']), 'name' => $it['title']];
        }
        $head = $head->withJsonLd(['@context' => 'https://schema.org', '@type' => 'CollectionPage', 'name' => $s['title'],
            'itemListElement' => $jsonLd]);
        return $this->view->render('series/view', [
            'title' => $s['title'],
            'head' => $head,
            'theme' => \App\Theme::current($this->request),
            'request' => $this->request,
            'navFile' => (string) $this->app->config('nav_file', ''),
            'series' => $s, 'items' => $items,
            'isOwner' => $isOwner, 'isAdmin' => $isAdmin, 'me' => $me,
            'csrf' => $me !== 0 ? $this->session->csrfToken() : '',
            'loggedIn' => $me !== 0,
        ]);
    }

    #[AuthAttr]
    public function new(): Response|string
    {
        if (!\App\Settings::on('series_on')) return new Response(\App\Lang::t('error.not_found'), 404);
        return $this->form(null);
    }

    #[AuthAttr] #[Post]
    public function create(): Response|string
    {
        if (!\App\Settings::on('series_on')) return new Response(\App\Lang::t('error.not_found'), 404);
        [$title, $summary, $membership, $error] = $this->seriesInput();
        if ($error !== null) return new Response($this->form(null, $error), 422);
        $me = (int) $this->session->get('user_id');
        $slug = $this->series->create($me, $title, $summary, $membership);
        $this->assignPseud($slug, $me);
        \App\ActivityLog::by($this->db, $this->session, 'series.create', $slug);
        $this->staticCache()->purgeSeries($slug); // its row joins the cached index
        return Response::redirect('/series/view/' . $slug);
    }

    #[AuthAttr]
    public function edit(string $slug): Response|string
    {
        if (!\App\Settings::on('series_on')) return new Response(\App\Lang::t('error.not_found'), 404);
        try { $row = $this->series->forEdit($slug, (int) $this->session->get('user_id')); }
        catch (\RuntimeException) { return new Response(\App\Lang::t('error.not_found'), 404); }
        return $this->form($row);
    }

    #[AuthAttr] #[Post]
    public function update(string $slug): Response|string
    {
        if (!\App\Settings::on('series_on')) return new Response(\App\Lang::t('error.not_found'), 404);
        $me = (int) $this->session->get('user_id');
        [$title, $summary, $membership, $error] = $this->seriesInput();
        if ($error !== null) return new Response($this->form(null, $error), 422);
        try { $this->series->update($slug, $title, $summary, $membership, $me, $this->isAdmin($me)); }
        catch (\RuntimeException) { return new Response(\App\Lang::t('error.not_found'), 404); }
        $this->assignPseud($slug, $me);
        \App\ActivityLog::by($this->db, $this->session, 'series.update', $slug);
        $this->staticCache()->purgeSeries($slug);
        // a public reading list can name this series by its title
        foreach ((new \App\Repositories\ListsRepository($this->db))->publicListSlugsForSeries($slug) as $list) {
            $this->staticCache()->purgeList($list);
        }
        return Response::redirect('/series/view/' . $slug);
    }

    /** The StoryController::cover mirror: owner-or-admin only (forEdit's
     *  stranger-404), the Storage chain whole (size twice, extension
     *  allowlist, finfo MIME; hex server names), one UPDATE, the series
     *  purge. A separate multipart form because the main form POSTs
     *  urlencoded. Replace-by-reupload only; no remove action (the recorded
     *  story-cover UX). */
    #[AuthAttr] #[Post]
    public function cover(string $slug): Response
    {
        if (!\App\Settings::on('series_on')) return new Response(\App\Lang::t('error.not_found'), 404);
        try { $this->series->forEdit($slug, (int) $this->session->get('user_id')); }
        catch (\RuntimeException) { return new Response(\App\Lang::t('error.not_found'), 404); }
        // The story cover's throttle (the profile_save numbers), staff included.
        $me = (int) $this->session->get('user_id');
        if (!(new \App\AttemptLimiter($this->db))->claim('cover_save', (string) $me, $this->request->ip, self::COVER_MAX_PER_MEMBER, self::COVER_MAX_PER_IP)) {
            return new Response(\App\Lang::t('account.too_many_changes'), 429);
        }
        $file = $this->request->file('cover');
        if ($file === null) {
            return new Response(\App\Lang::t('common.cover_rejected'), 422);
        }
        $quota = \App\StorageQuota::forApp($this->app);
        try {
            $path = $quota->putUnderCap($file, $this->isAdmin($me), $this->storage);
        } catch (\Kip\UploadException) {
            return new Response(\App\Lang::t('common.cover_rejected'), 422);
        }
        if ($path === null) return new Response(\App\Lang::t('images.storage_full'), 422);
        $old = (string) ($this->db->one('SELECT cover_path FROM series WHERE slug = ?', [$slug])['cover_path'] ?? '');
        $this->db->query('UPDATE series SET cover_path = ? WHERE slug = ?', [$path, $slug]);
        \App\ActivityLog::by($this->db, $this->session, 'series.cover', $slug);
        $this->staticCache()->purgeSeries($slug);
        // The purge first, then the retire (the story-cover order): the
        // reference check keeps a file another avatar or cover still uses.
        if ($old !== '') $quota->removeFile(basename($old));
        return Response::redirect('/series/edit/' . $slug);
    }

    /** title 1-120, summary <= 2000, membership in the enum; junk membership 422s
     *  like the story form's enum fields. */
    private function seriesInput(): array
    {
        $title = trim($this->request->postStr('title'));
        $summary = substr(trim($this->request->postStr('summary')), 0, 2000);
        $membership = $this->request->postStr('membership');
        if ($title === '' || mb_strlen($title) > 120) {
            return [$title, $summary, $membership, \App\Lang::t('form.err_title_120')];
        }
        if (!in_array($membership, ['open', 'moderated', 'closed'], true)) {
            return [$title, $summary, $membership, \App\Lang::t('form.err_membership')];
        }
        return [$title, $summary, $membership, null];
    }

    /** $row null renders the create form; the edit row prefills and targets update. */
    private function form(?array $row, ?string $error = null): string
    {
        $title = $row === null ? \App\Lang::t('series.new') : \App\Lang::t('series.edit');
        return $this->view->render('series/form', [
            'title' => $title, 'head' => $this->head()->withTitle($title)->withCanonical($this->request->path)->withNoindex(),
            'theme' => \App\Theme::current($this->request),
            'request' => $this->request,
            'navFile' => (string) $this->app->config('nav_file', ''),
            'row' => $row, 'pseuds' => $this->pseudChoices($row), 'error' => $error, 'csrf' => $this->session->csrfToken(), 'loggedIn' => true,
        ]);
    }

    /** Write the form's "Post As" choice; assignSeries only touches the actor's own series. */
    private function assignPseud(string $slug, int $me): void
    {
        $pseud = \App\StoryInput::postAs($this->request->post);
        if ($pseud === null) return;
        $id = (int) ($this->db->one('SELECT id FROM series WHERE slug = ?', [$slug])['id'] ?? 0);
        (new \App\Repositories\PseudRepository($this->db))->assignSeries($id, $me, $pseud);
    }

    /** @return array<int, string> the owner's pseuds; the edit row carries them already */
    private function pseudChoices(?array $row): array
    {
        $json = $row !== null ? ($row['pseuds'] ?? null) : ($this->db->one(
            'SELECT json_group_array(json_array(id, name)) AS pseuds FROM pseuds WHERE user_id = ?',
            [(int) $this->session->get('user_id')])['pseuds'] ?? null);
        $out = [];
        foreach (json_decode((string) $json, true) ?: [] as [$id, $name]) $out[(int) $id] = (string) $name;
        natcasesort($out);
        return $out;
    }

    #[AuthAttr] #[Post]
    public function add(string $slug): Response
    {
        if (!\App\Settings::on('series_on')) return new Response(\App\Lang::t('error.not_found'), 404);
        $me = (int) $this->session->get('user_id');
        $storySlug = trim($this->request->postStr('story_slug'));
        try {
            $result = $this->series->addItem($slug, $storySlug, $me, $this->isAdmin($me));
        } catch (\RuntimeException $e) {
            return new Response($e->getMessage() === 'not found' ? 'Page not found' : $e->getMessage(), $e->getMessage() === 'not found' ? 404 : 422);
        }
        \App\ActivityLog::by($this->db, $this->session, 'series.add', $slug . ' + ' . $storySlug);
        if ($result === 'pending') $this->notifyOwner($slug, $me, $storySlug);
        if ($result === 'added' || $result === 'confirmed') $this->fanout()->joinedSeries($storySlug, $slug, $me);
        if ($result === 'confirmed') {
            // same series_confirm notification to the story author as the confirm
            // action (coordinator ruling: the owner/admin re-add upgrade IS one)
            $story = $this->storyForNotify($storySlug);
            if ($story !== null && (int) $story['author_id'] !== $me) {
                (new \App\Notifications($this->db))->create((int) $story['author_id'], 'series_confirm', (int) $story['id'], $me, (string) $story['title']);
            }
        }
        $cache = $this->staticCache();
        $cache->purgeSeries($slug);
        $cache->purgeStory($storySlug, [], $this->series->seriesSlugsForStory($this->storyId($storySlug)), '');
        return Response::redirect('/series/view/' . $slug);
    }

    #[AuthAttr] #[Post]
    public function remove(string $slug, string $storySlug): Response
    {
        if (!\App\Settings::on('series_on')) return new Response(\App\Lang::t('error.not_found'), 404);
        $me = (int) $this->session->get('user_id');
        if (!$this->series->removeItem($slug, $storySlug, $me, $this->isAdmin($me))) {
            return new Response(\App\Lang::t('error.not_found'), 404);
        }
        \App\ActivityLog::by($this->db, $this->session, 'series.remove', $slug . ' - ' . $storySlug);
        $cache = $this->staticCache();
        $cache->purgeSeries($slug);
        $cache->purgeStory($storySlug, [], $this->series->seriesSlugsForStory($this->storyId($storySlug)), '');
        return Response::redirect('/series/view/' . $slug);
    }

    #[AuthAttr] #[Post]
    public function move(string $slug, string $itemId, string $dir): Response
    {
        if (!\App\Settings::on('series_on')) return new Response(\App\Lang::t('error.not_found'), 404);
        $me = (int) $this->session->get('user_id');
        $dir = $dir === 'down' ? 'down' : 'up'; // junk coerces, the browse page-param philosophy
        try {
            $this->series->move($slug, (int) $itemId, $dir, $me, $this->isAdmin($me));
        } catch (\RuntimeException) {
            return new Response(\App\Lang::t('error.not_found'), 404);
        }
        \App\ActivityLog::by($this->db, $this->session, 'series.move', $slug);
        $this->staticCache()->purgeSeries($slug); // positions live on the series page only
        return Response::redirect('/series/view/' . $slug);
    }

    #[AuthAttr] #[Post]
    public function confirm(string $slug, string $itemId): Response
    {
        if (!\App\Settings::on('series_on')) return new Response(\App\Lang::t('error.not_found'), 404);
        $me = (int) $this->session->get('user_id');
        try {
            $info = $this->series->confirm($slug, (int) $itemId, $me, $this->isAdmin($me));
        } catch (\RuntimeException) {
            return new Response(\App\Lang::t('error.not_found'), 404);
        }
        if ($info !== null) {
            [$authorId, $title, $storySlug] = $info;
            \App\ActivityLog::by($this->db, $this->session, 'series.confirm', $slug . ' + ' . $storySlug);
            if ($authorId !== $me) { // no self-congratulation (the KudosController idiom)
                (new \App\Notifications($this->db))->create($authorId, 'series_confirm', $this->storyId($storySlug), $me, $title);
            }
            $this->fanout()->joinedSeries($storySlug, $slug, $me);
            $cache = $this->staticCache();
            $cache->purgeSeries($slug);
            $cache->purgeStory($storySlug, [], $this->series->seriesSlugsForStory($this->storyId($storySlug)), '');
        }
        return Response::redirect('/series/view/' . $slug);
    }

    /** The series owner gets one series_submit per pending submission; a pending
     *  result implies a non-owner actor, so no self-guard is needed here. */
    private function notifyOwner(string $slug, int $me, string $storySlug): void
    {
        $owner = $this->db->one('SELECT owner_id FROM series WHERE slug = ?', [$slug]);
        if ($owner === null) return;
        $story = $this->storyForNotify($storySlug, (int) $owner['owner_id']);
        if ($story === null) return;
        (new \App\Notifications($this->db))->create((int) $owner['owner_id'], 'series_submit', (int) $story['id'], $me, (string) $story['title']);
    }

    /** $recipient is someone other than the author: null back when they may
     *  not see the story's title. */
    private function storyForNotify(string $storySlug, ?int $recipient = null): ?array
    {
        if (!preg_match('/^[a-z0-9-]+$/', $storySlug)) return null;
        $gate = $recipient === null ? '' : ' AND ' . \App\Repositories\StoryGate::visible('s');
        return $this->db->one('SELECT s.id, s.author_id, s.title FROM stories s WHERE s.slug = ? AND s.deleted_at IS NULL' . $gate,
            $recipient === null ? [$storySlug] : [$storySlug, $recipient]);
    }

    private function storyId(string $storySlug): int
    {
        return (int) ($this->db->one('SELECT id FROM stories WHERE slug = ?', [$storySlug])['id'] ?? 0);
    }

    private function isAdmin(int $me): bool
    {
        return $this->series->viewerIsAdmin($me);
    }

    /** The configured static cache (KIP_STATIC_CACHE_DIR), as StoryController
     *  resolves it, so series purges hit the directory pages are served from. */
    private function staticCache(): \App\StaticCache\Cache
    {
        return \App\StaticCache\Cache::configured($this->app);
    }

    private function head(): \App\Seo\Head
    {
        return \App\Seo\Head::make(
            siteName: (string) $this->app->config('site_name', 'Kiption'),
            ogImage: (string) $this->app->config('og_image', ''),
            baseUrl: rtrim((string) $this->app->config('base_url', ''), '/'),
        );
    }

    private function fanout(): \App\PublishFanout
    {
        return new \App\PublishFanout($this->db, $this->app->container->make(\App\MailGuard::class),
            rtrim((string) $this->app->config('base_url', 'http://localhost:8080'), '/'));
    }
}
