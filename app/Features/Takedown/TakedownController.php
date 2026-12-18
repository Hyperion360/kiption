<?php // app/Features/Takedown/TakedownController.php
namespace App\Features\Takedown;
use Kip\{App, Database, Http\Request, Http\Response, Session, View};
use Kip\Routing\{Get, Post};

/** The public takedown form for images hosted here. A complainant gives the
 *  URL of the image, a name, an email, a typed signature and two statements;
 *  a valid request suspends the image on the spot (App\Features\Takedown\
 *  ImageTakedown) and lands in the moderation queue, so no person has to act
 *  to meet a deadline. Spam defenses are the contact form's: a per-IP rate
 *  limit and the optional Cloudflare Turnstile check. Images only: stories
 *  stay on the DMCA page's email route. */
final class TakedownController
{
    private const PER_IP = 5;

    public function __construct(
        private View $view, private Request $request, private Database $db,
        private Session $session, private App $app,
    ) {}

    #[Get] #[Post]
    public function index(): Response
    {
        return $this->request->method === 'POST' ? $this->submit() : $this->form(null, 200, []);
    }

    private function submit(): Response
    {
        $ip = $this->request->ip;
        $url = trim($this->request->postStr('url'));
        $name = $this->oneLine($this->request->postStr('name'), 100);
        $email = $this->oneLine($this->request->postStr('email'), 254);
        $signature = $this->oneLine($this->request->postStr('signature'), 150);
        $old = ['url' => $url, 'name' => $name, 'email' => $email, 'signature' => $signature];
        $goodFaith = $this->request->postStr('good_faith') !== '';
        $penalty = $this->request->postStr('penalty') !== '';
        if ($url === '' || $name === '' || $signature === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->form('takedown.err_fields', 422, $old);
        }
        if (!$goodFaith || !$penalty) return $this->form('takedown.err_statements', 422, $old);
        $take = ImageTakedown::forApp($this->db, $this->app);
        $path = ImageTakedown::path($url, $this->hosts());
        if ($path === null) return $this->form('takedown.err_url', 422, $old);
        if (!$take->hosted($path)) return $this->form('takedown.err_notfound', 422, $old);
        // The contact form's order: a missing token is refused for free, a
        // present one is checked only after a throttle slot is spent.
        $turnstile = $this->turnstile();
        $token = $this->request->postStr(\App\Turnstile::FIELD);
        if ($turnstile->on() && !\App\Turnstile::plausible($token)) return $this->form('takedown.err_check', 422, $old);
        if (!(new \App\AttemptLimiter($this->db))->claim('takedown', $ip, $ip, self::PER_IP, self::PER_IP)) {
            return $this->form('takedown.err_throttled', 429, $old);
        }
        if ($turnstile->on()) {
            $verdict = $turnstile->verify($token, $ip);
            $why = [\App\Turnstile::MISCONFIGURED => 'Cloudflare rejected the secret key',
                \App\Turnstile::UNREACHABLE => 'Cloudflare could not be reached or gave no usable answer'][$verdict] ?? null;
            if ($why !== null) \App\ActivityLog::recordOnce($this->db, null, 'takedown.turnstile', $why);
            if ($verdict === \App\Turnstile::REJECTED) return $this->form('takedown.err_check', 422, $old);
            if ($verdict !== \App\Turnstile::PASSED) return $this->form('takedown.err_check_down', 503, $old);
        }
        $owners = $take->ownerEmails($path);
        try {
            $id = $take->suspend($path, $url, $name, $email, $signature,
                \App\Lang::t('takedown.statement_good_faith') . "\n" . \App\Lang::t('takedown.statement_penalty'));
        } catch (\Throwable $e) {
            error_log('Takedown suspend failed: ' . $e->getMessage());
            return $this->form('takedown.err_failed', 503, $old);
        }
        // The pages that showed it, in the static cache and at the edge.
        (\App\StaticCache\Cache::configured($this->app))->purgeAll();
        \App\CachePurge::run($this->app, $this->db);
        \App\ActivityLog::record($this->db, null, 'takedown.suspend', 'request ' . $id . ': ' . basename($path));
        $this->tellUploaders($owners);
        $title = \App\Lang::t('takedown.received_heading');
        $html = $this->view->render('takedown/received', ['title' => $title,
            'head' => $this->head()->withTitle($title)->withNoindex(),
            'id' => $id, 'when' => date('Y-m-d H:i') . ' UTC',
            'navFile' => (string) $this->app->config('nav_file', ''),
            'loggedIn' => \App\Viewer::id($this->request, $this->session, $this->db) !== 0]);
        return new Response($html, 200);
    }

    /** Tell each uploader their image is hidden while a moderator reviews it.
     *  Never names the complainant. A failed send never undoes the suspension. */
    private function tellUploaders(array $emails): void
    {
        [$subject, $body] = \App\Templates::get($this->db, 'image_suspended', ...\App\Templates::pair('image_suspended'));
        $text = strtr($body, ['{url}' => rtrim((string) $this->app->config('base_url', ''), '/') . '/dmca']);
        $mailer = $this->app->container->make(\App\MailGuard::class);
        foreach ($emails as $to) {
            try {
                $mailer->send($to, $subject, $text);
            } catch (\Throwable $e) {
                error_log('Takedown notice mail failed: ' . $e->getMessage());
            }
        }
    }

    /** The hosts a complainant's URL may name: the configured one and the one this request came in on. @return list<string> */
    private function hosts(): array
    {
        $hosts = [];
        $base = parse_url((string) $this->app->config('base_url', ''), PHP_URL_HOST);
        if (is_string($base) && $base !== '') $hosts[] = $base;
        $h = parse_url('//' . (string) $this->request->header('Host'), PHP_URL_HOST);
        if (is_string($h) && $h !== '') $hosts[] = $h;
        return $hosts;
    }

    /** One line only: line breaks in a name or address are how mail headers get forged. */
    private function oneLine(string $v, int $max): string
    {
        return mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $v) ?? ''), 0, $max);
    }

    private function form(?string $error, int $status, array $old): Response
    {
        $title = \App\Lang::t('takedown.heading');
        $turnstile = $this->turnstile();
        $html = $this->view->render('takedown/form', ['title' => $title,
            'head' => $this->head()->withTitle($title)->withCanonical('/takedown'),
            'csrf' => $this->session->csrfToken(), 'error' => $error, 'old' => $old,
            'turnstileKey' => $turnstile->on() ? $turnstile->siteKey() : '',
            'navFile' => (string) $this->app->config('nav_file', ''),
            'loggedIn' => \App\Viewer::id($this->request, $this->session, $this->db) !== 0]);
        return new Response($html, $status);
    }

    private function turnstile(): \App\Turnstile
    {
        return \App\Turnstile::fromSettings($this->app->config('turnstile_transport'));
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
