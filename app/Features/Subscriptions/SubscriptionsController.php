<?php // app/Features/Subscriptions/SubscriptionsController.php
namespace App\Features\Subscriptions;
use Kip\{App, Database, Http\Request, Http\Response, Session, View};
use Kip\Routing\{Auth as AuthAttr, Post};
use App\Repositories\SubscriptionRepository;

final class SubscriptionsController
{
    public function __construct(
        private View $view, private Database $db, private Request $request,
        private Session $session, private App $app,
    ) {}

    #[AuthAttr]
    public function index(): string
    {
        $title = \App\Lang::t('subscriptions.heading');
        return $this->view->render('subscriptions/index', [
            'title' => $title,
            'head' => \App\Seo\Head::make(
                siteName: (string) $this->app->config('site_name', 'Kiption'),
                ogImage: (string) $this->app->config('og_image', ''),
                baseUrl: rtrim((string) $this->app->config('base_url', ''), '/'),
            )->withTitle($title)->withCanonical('/subscriptions')->withNoindex(),
            'theme' => \App\Theme::current($this->request),
            'request' => $this->request,
            'navFile' => (string) $this->app->config('nav_file', ''),
            'rows' => $this->repo()->rows($this->uid()),
            'csrf' => $this->session->csrfToken(),
            'loggedIn' => true,
        ]);
    }

    #[AuthAttr] #[Post]
    public function story(string $slug): Response
    {
        $on = $this->repo()->toggleStory($slug, $this->uid());
        if ($on === null) return $this->missing();
        \App\ActivityLog::by($this->db, $this->session, $on ? 'subscriptions.add' : 'subscriptions.remove', $slug);
        return Response::redirect('/story/view/' . $slug);
    }

    #[AuthAttr] #[Post]
    public function series(string $slug): Response
    {
        if (!\App\Settings::on('series_on')) return $this->missing();
        $on = $this->repo()->toggleSeries($slug, $this->uid());
        if ($on === null) return $this->missing();
        \App\ActivityLog::by($this->db, $this->session, $on ? 'subscriptions.add' : 'subscriptions.remove', $slug);
        return Response::redirect('/series/view/' . $slug);
    }

    #[AuthAttr] #[Post]
    public function mode(string $id): Response
    {
        if (!$this->repo()->cycleMode((int) $id, $this->uid())) return $this->missing();
        \App\ActivityLog::by($this->db, $this->session, 'subscriptions.mode', $id);
        return Response::redirect('/subscriptions');
    }

    #[AuthAttr] #[Post]
    public function stop(string $id): Response
    {
        if (!$this->repo()->stop((int) $id, $this->uid())) return $this->missing();
        \App\ActivityLog::by($this->db, $this->session, 'subscriptions.remove', $id);
        return Response::redirect('/subscriptions');
    }

    private function repo(): SubscriptionRepository { return new SubscriptionRepository($this->db); }
    private function uid(): int { return (int) $this->session->get('user_id'); }
    private function missing(): Response { return new Response(\App\Lang::t('error.not_found'), 404); }
}
