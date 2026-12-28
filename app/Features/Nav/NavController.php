<?php // app/Features/Nav/NavController.php
namespace App\Features\Nav;
use App\Adminness;
use App\NavLinks;
use Kip\{App, Database, Http\Request, Http\Response, Session, View};
use Kip\Routing\{Auth as AuthAttr, Post};

/** Admin management of the dynamic nav. Every successful write rebuilds the
 *  JSON artifact the layout reads, so a link goes live (or drops out) on the
 *  next request; the artifact, never the table, is what pages render. Admin-
 *  only by Adminness::requireAdmin (epoch-checked): the nav is site-wide
 *  chrome, not moderator territory. */
final class NavController
{
    public function __construct(
        private View $view, private Request $request, private Database $db,
        private Session $session, private App $app,
    ) {}

    /** All links incl. hidden ones: hiding removes a link from the artifact,
     *  never from the operator's own list. */
    #[AuthAttr]
    public function index(): Response|string
    {
        $gate = Adminness::requireAdmin($this->db, $this->session);
        if ($gate instanceof Response) return $gate;
        return $this->form(null);
    }

    #[AuthAttr]
    public function new(): Response|string
    {
        $gate = Adminness::requireAdmin($this->db, $this->session);
        if ($gate instanceof Response) return $gate;
        return $this->form(null);
    }

    #[AuthAttr]
    public function edit(string $id): Response|string
    {
        $gate = Adminness::requireAdmin($this->db, $this->session);
        if ($gate instanceof Response) return $gate;
        $row = $this->find($id);
        if ($row === null) return new Response(\App\Lang::t('error.not_found'), 404);
        return $this->form($row);
    }

    #[AuthAttr] #[Post]
    public function create(): Response|string
    {
        $gate = Adminness::requireAdmin($this->db, $this->session);
        if ($gate instanceof Response) return $gate;
        [$label, $url, $error] = $this->input();
        if ($error !== null) return new Response($this->form(null, $error), 422);
        $this->db->query('INSERT INTO nav_links (label, url, position, is_hidden, show_in_header) VALUES (?,?,?,?,?)',
            [$label, $url, $this->position(), $this->hidden(), $this->header()]);
        \App\ActivityLog::by($this->db, $this->session, 'nav.create', $label);
        $this->rebuild();
        return \App\Saved::to('/nav', \App\CachePurge::savedCode($this->app, 'added'));
    }

    #[AuthAttr] #[Post]
    public function update(string $id): Response|string
    {
        $gate = Adminness::requireAdmin($this->db, $this->session);
        if ($gate instanceof Response) return $gate;
        $row = $this->find($id);
        if ($row === null) return new Response(\App\Lang::t('error.not_found'), 404);
        [$label, $url, $error] = $this->input();
        if ($error !== null) return new Response($this->form($row, $error), 422);
        $this->db->query('UPDATE nav_links SET label = ?, url = ?, position = ?, is_hidden = ?, show_in_header = ? WHERE id = ?',
            [$label, $url, $this->position(), $this->hidden(), $this->header(), (int) $id]);
        \App\ActivityLog::by($this->db, $this->session, 'nav.update', $label);
        $this->rebuild();
        return \App\Saved::to('/nav', \App\CachePurge::savedCode($this->app));
    }

    #[AuthAttr] #[Post]
    public function delete(string $id): Response
    {
        $gate = Adminness::requireAdmin($this->db, $this->session);
        if ($gate instanceof Response) return $gate;
        if ($this->find($id) === null) return new Response(\App\Lang::t('error.not_found'), 404);
        if (!\App\Confirm::given($this->request)) {
            return new Response(\App\Confirm::page($this->view, $this->request, $this->session, $this->app, 'navlinks.confirm_delete', 'common.delete', '/nav', true));
        }
        if ($this->db->query('DELETE FROM nav_links WHERE id = ?', [(int) $id])->rowCount() === 0) {
            return new Response(\App\Lang::t('error.not_found'), 404);
        }
        \App\ActivityLog::by($this->db, $this->session, 'nav.delete', 'link ' . (int) $id);
        $this->rebuild();
        return \App\Saved::to('/nav', \App\CachePurge::savedCode($this->app, 'removed'));
    }

    /** label 1-40, url internal-only (the router's own path shape: segments of
     *  [a-z0-9_-], single slashes): no javascript:, no external hosts, and no
     *  scheme-relative //host either (the QA 10a probe: //evil passed the old
     *  one-slash-free class and rendered as an external href). */
    private function input(): array
    {
        $label = trim($this->request->postStr('label'));
        $url = trim($this->request->postStr('url'));
        if ($label === '' || mb_strlen($label) > 40) {
            return [$label, $url, \App\Lang::t('nav.err_label')];
        }
        if (!NavLinks::validUrl($url)) {
            return [$label, $url, \App\Lang::t('nav.err_url')];
        }
        return [$label, $url, null];
    }

    private function position(): int
    {
        return (int) $this->request->postStr('position'); // junk coerces to 0, the page-param philosophy
    }

    private function hidden(): int
    {
        return $this->request->postStr('is_hidden') === '1' ? 1 : 0;
    }

    private function header(): int
    {
        return $this->request->postStr('show_in_header') === '1' ? 1 : 0;
    }

    private function find(string $id): ?array
    {
        if (!ctype_digit($id)) return null;
        $row = $this->db->one('SELECT id, label, url, position, is_hidden, show_in_header FROM nav_links WHERE id = ?', [(int) $id]);
        return $row === null ? null : [
            'id' => (int) $row['id'], 'label' => (string) $row['label'], 'url' => (string) $row['url'],
            'position' => (int) $row['position'], 'is_hidden' => (int) $row['is_hidden'],
            'show_in_header' => (int) $row['show_in_header'],
        ];
    }

    private function rebuild(): void
    {
        NavLinks::rebuild($this->db, (string) $this->app->config('nav_file', ''));
        // Chrome rides EVERY page, so a nav write invalidates the whole static
        // layer, the framework page cache and the CDN's copy, not just the
        // artifact: without this, pages cached before the write serve the old
        // menu indefinitely (the QA 10a live-smoke finding, and the edge copy
        // behind it). One shared purge set; the dirs come from config.
        \App\CachePurge::run($this->app, $this->db);
    }

    /** $row null renders the create form; the edit row prefills and targets
     *  update. The plan's nav surface is one management page: the listing
     *  rides the same view. */
    private function form(?array $row, ?string $error = null): string
    {
        $title = $row === null ? \App\Lang::t('navlinks.heading') : \App\Lang::t('navlinks.edit_title');
        return $this->view->render('nav/form', [
            'title' => $title,
            'head' => $this->head()->withTitle($title)->withCanonical($this->request->path)->withNoindex(),
            'theme' => \App\Theme::current($this->request),
            'request' => $this->request,
            'navFile' => (string) $this->app->config('nav_file', ''),
            'rows' => $this->db->all('SELECT id, label, url, position, is_hidden, show_in_header FROM nav_links ORDER BY position, id'),
            'row' => $row, 'error' => $error,
            'fields' => $error === null ? $row : [
                'label' => $this->request->postStr('label'), 'url' => $this->request->postStr('url'),
                'position' => $this->request->postStr('position'), 'is_hidden' => $this->hidden(),
                'show_in_header' => $this->header(),
            ],
            'csrf' => $this->session->csrfToken(), 'loggedIn' => true, 'isAdmin' => true,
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
}
