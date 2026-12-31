<?php // app/Features/Favorites/FavoritesController.php
namespace App\Features\Favorites;
use Kip\{App, Database, Http\Request, Http\Response, Session, View};
use Kip\Routing\{Auth as AuthAttr, Post};
use App\Notifications;
use App\Repositories\EngagementRepository;
use App\Repositories\UserRepository;

final class FavoritesController
{
    public function __construct(
        private View $view, private Database $db, private Request $request,
        private Session $session, private App $app,
    ) {}

    #[AuthAttr]
    public function index(): string
    {
        return $this->shelf();
    }

    /** The note shows beside the favorite on the member's public profile. */
    #[AuthAttr] #[Post]
    public function note(string $id): Response
    {
        $userId = (int) $this->session->get('user_id');
        $note = mb_substr(trim($this->request->postStr('note')), 0, 5000);
        if (($blocked = \App\Features\Wordfilter\WordFilter::refusal($this->db, $note)) !== null) {
            return new Response($this->shelf($blocked), 422);
        }
        if (!(new EngagementRepository($this->db))->setFavoriteNote((int) $id, $userId, $note)) {
            return new Response(\App\Lang::t('error.not_found'), 404);
        }
        \App\ActivityLog::by($this->db, $this->session, 'favorites.note', $id);
        $member = $this->db->one('SELECT profile_slug FROM users WHERE id = ?', [$userId]);
        if ($member !== null) \App\StaticCache\Cache::configured($this->app)->purgeUser((string) $member['profile_slug']);
        return Response::redirect('/favorites');
    }

    private function shelf(?string $error = null): string
    {
        $rows = (new EngagementRepository($this->db))->favoritesRows((int) $this->session->get('user_id'));
        return $this->view->render('favorites/index', [
            'title' => \App\Lang::t('favorites.heading'),
            'head' => $this->head()->withTitle(\App\Lang::t('favorites.heading'))->withCanonical('/favorites')->withNoindex(),
            'theme' => \App\Theme::current($this->request),
            'request' => $this->request,
            'navFile' => (string) $this->app->config('nav_file', ''),
            'path' => $this->request->path,
            'rows' => $rows,
            'error' => $error,
            'csrf' => $this->session->csrfToken(),
            'loggedIn' => true,
        ]);
    }

    #[AuthAttr] #[Post]
    public function toggle(string $slug): Response
    {
        $userId = (int) $this->session->get('user_id');
        [$added, $authorId, $title] = (new EngagementRepository($this->db))->toggleFavorite($slug, $userId);
        if ($authorId === 0) return new Response(\App\Lang::t('error.not_found'), 404);
        \App\ActivityLog::by($this->db, $this->session, $added ? 'favorites.add' : 'favorites.remove', $slug);
        if ($added) {
            $storyId = (int) $this->db->one('SELECT id FROM stories WHERE slug = ?', [$slug])['id'];
            $notifications = new Notifications($this->db);
            foreach ((new UserRepository($this->db))->notifyRecipients($storyId, 'notify_favorites', $userId) as $recipientId) {
                $notifications->create($recipientId, 'favorite', $storyId, $userId, $title);
            }
        }
        // the anonymous page shows the favorite count: refresh it on either direction;
        // the favoriter's public shelf tab changed too
        $cache = \App\StaticCache\Cache::configured($this->app);
        $cache->purgeStory($slug, []);
        $favoriter = $this->db->one('SELECT profile_slug FROM users WHERE id = ?', [$userId]);
        if ($favoriter !== null) $cache->purgeUser((string) $favoriter['profile_slug']);
        return Response::redirect('/story/view/' . $slug);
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
