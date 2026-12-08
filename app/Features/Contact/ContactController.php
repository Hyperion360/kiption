<?php // app/Features/Contact/ContactController.php
namespace App\Features\Contact;
use Kip\{App, Database, Http\Request, Http\Response, Session, View};
use Kip\Routing\Post;

/** The public contact form: a visitor writes to the archive owners. Behind the
 *  `contact` feature flag. Spam defenses are a hidden honeypot (answered with
 *  the normal thank-you so a bot learns nothing), a per-IP rate limit, and an
 *  optional Cloudflare Turnstile check (App\Turnstile, off until the owner
 *  saves its keys). The mail goes to every unlocked admin through the
 *  `site_contact` template. */
final class ContactController
{
    private const MAX_MESSAGE = 5000;
    private const PER_IP = 3;

    public function __construct(
        private View $view, private Request $request, private Database $db,
        private Session $session, private App $app,
    ) {}

    public function index(): Response|string
    {
        if (($off = \App\Features::guard('contact')) !== null) return $off;
        return $this->form(null, 200, [], !empty($this->request->get['sent']));
    }

    #[Post]
    public function send(): Response
    {
        if (($off = \App\Features::guard('contact')) !== null) return $off;
        $ip = $this->request->ip;
        // The hidden field is empty for people. A bot that fills it gets the
        // same thank-you page and nothing is sent; the probe still spends a
        // throttle slot so the cheap branch is not free spam.
        if ($this->request->postStr('website') !== '') {
            (new \App\AttemptLimiter($this->db))->claim('contact', $ip, $ip, self::PER_IP, self::PER_IP);
            return Response::redirect('/contact?sent=1');
        }
        $name = $this->oneLine($this->request->postStr('name'), 100);
        $email = $this->oneLine($this->request->postStr('email'), 254);
        $message = trim($this->request->postStr('message'));
        $old = ['name' => $name, 'email' => $email, 'message' => $message];
        if ($name === '' || $message === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->form('contact.err_fields', 422, $old);
        }
        if (mb_strlen($message) > self::MAX_MESSAGE) return $this->form('contact.err_long', 422, $old);
        if (\App\Features\Wordfilter\WordFilter::find($this->db, $name, $message) !== null) return $this->form('contact.err_blocked', 422, $old);
        // A missing token is refused before the throttle, for free; a present
        // one is checked only after a throttle slot is spent, so junk tokens
        // cannot buy unlimited outside calls.
        $turnstile = $this->turnstile();
        $token = $this->request->postStr(\App\Turnstile::FIELD);
        if ($turnstile->on() && !\App\Turnstile::plausible($token)) return $this->form('contact.err_check', 422, $old);
        if (!(new \App\AttemptLimiter($this->db))->claim('contact', $ip, $ip, self::PER_IP, self::PER_IP)) {
            return $this->form('contact.err_throttled', 429, $old);
        }
        if ($turnstile->on()) {
            $verdict = $turnstile->verify($token, $ip);
            // A bad secret or a host that cannot reach Cloudflare closes the
            // form to everyone without a sound, so the owner must see it, once
            // a quarter hour rather than once per visitor.
            if ($verdict === \App\Turnstile::MISCONFIGURED) {
                \App\ActivityLog::recordOnce($this->db, null, 'contact.turnstile', 'Cloudflare rejected the secret key');
            } elseif ($verdict === \App\Turnstile::UNREACHABLE) {
                \App\ActivityLog::recordOnce($this->db, null, 'contact.turnstile', 'Cloudflare could not be reached or gave no usable answer');
            }
            if ($verdict === \App\Turnstile::REJECTED) return $this->form('contact.err_check', 422, $old);
            if ($verdict !== \App\Turnstile::PASSED) return $this->form('contact.err_check_down', 503, $old);
        }
        $admins = $this->db->all("SELECT email FROM users WHERE role = 'admin' AND is_locked = 0 ORDER BY id");
        if ($admins === []) return $this->form('contact.err_nobody', 503, $old);
        [$subject, $body] = \App\Templates::get($this->db, 'site_contact', ...\App\Templates::pair('site_contact'));
        $text = strtr($body, ['{name}' => $name, '{email}' => $email, '{message}' => $message]);
        $mailer = $this->app->container->make(\App\MailGuard::class);
        $sent = 0;
        $refused = 0;
        foreach ($admins as $a) {
            try {
                if ($mailer->send((string) $a['email'], $subject, $text) === true) $sent++;
                else $refused++;
            } catch (\Throwable $e) {
                error_log("Contact form mail failed: {$e->getMessage()}");
            }
        }
        // The message content exists nowhere else, so a sending-limit refusal
        // must be visible to the owner: one null-actor row per refused
        // submission, the topic in the detail, never the address.
        if ($refused > 0) {
            \App\ActivityLog::record($this->db, null, 'contact.refused',
                "{$refused} of " . count($admins) . ' refused, sending limit reached; topic: contact form');
        }
        if ($sent === 0) return $this->form('contact.err_mail', 502, $old);
        \App\ActivityLog::record($this->db, null, 'contact.send', $sent . ' of ' . count($admins) . ' delivered');
        return Response::redirect('/contact?sent=1');
    }

    /** The owner's Turnstile keys; `turnstile_transport` in config swaps the HTTP call (tests). */
    private function turnstile(): \App\Turnstile
    {
        return \App\Turnstile::fromSettings($this->app->config('turnstile_transport'));
    }

    /** One line only: line breaks in a name or address are how mail headers get forged. */
    private function oneLine(string $v, int $max): string
    {
        return mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $v) ?? ''), 0, $max);
    }

    private function form(?string $error, int $status, array $old, bool $sent = false): Response
    {
        $title = \App\Lang::t('contact.heading');
        $turnstile = $this->turnstile();
        $html = $this->view->render('contact/form', ['title' => $title,
            'head' => \App\Seo\Head::make(
                siteName: (string) $this->app->config('site_name', 'Kiption'),
                ogImage: (string) $this->app->config('og_image', ''),
                baseUrl: rtrim((string) $this->app->config('base_url', ''), '/'),
            )->withTitle($title)->withCanonical('/contact'),
            'csrf' => $this->session->csrfToken(), 'error' => $error, 'old' => $old, 'sent' => $sent,
            'turnstileKey' => $turnstile->on() ? $turnstile->siteKey() : '',
            'navFile' => (string) $this->app->config('nav_file', ''),
            'loggedIn' => \App\Viewer::id($this->request, $this->session, $this->db) !== 0]);
        return new Response($html, $status);
    }
}
