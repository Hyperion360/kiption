<?php // app/Features/Auth/AuthController.php
namespace App\Features\Auth;
use App\Repositories\UserRepository;
use Kip\{App, Auth, Database, Http\Request, Http\Response, Session, View};
use Kip\Routing\{Auth as AuthAttr, Post};

final class AuthController
{
    /** The per-address mail limit for the public forms that trigger
     *  verification mail (registration, forgot password, sign-in link): one
     *  address is mailed at most this many times per AttemptLimiter's
     *  15-minute window, thirty per IP, counted whether or not an account
     *  exists, so the limit adds no account-existence oracle. What it caps
     *  is the MAIL COUNT per address across IPs, the thing that burns a
     *  site administrator's provider quota. */
    private const MAIL_ADDR_MAX_PER_ADDRESS = 3;
    private const MAIL_ADDR_MAX_PER_IP = 30;
    private const READDRESS_MAX_PER_SIGNUP = 5;

    public function __construct(
        private Auth $auth,
        private View $view,
        private Session $session,
        private Request $request,
        private \App\MailGuard $mailer,
        private App $app,
        private UserRepository $users,
        private Database $db,
    ) {}

    private function head(): \App\Seo\Head
    {
        return \App\Seo\Head::make(
            siteName: (string) $this->app->config('site_name', 'Kiption'),
            ogImage: (string) $this->app->config('og_image', ''),
            baseUrl: rtrim((string) $this->app->config('base_url', ''), '/'),
        );
    }

    /** Every auth page carries the nav artifact, so links the operator hid stay hidden here too. */
    private function render(string $template, array $data): string
    {
        return $this->view->render($template, $data + ['navFile' => (string) $this->app->config('nav_file', '')]);
    }

    public function login(): string
    {
        return $this->render('auth/login', ['title' => \App\Lang::t('auth.login.heading'), 'head' => $this->head()->withTitle(\App\Lang::t('auth.login.heading'))->withCanonical('/auth/login')->withNoindex(),
            'csrf' => $this->session->csrfToken(), 'error' => isset($this->request->get['locked']) ? \App\Lang::t('auth.err_locked') : null,
            'to' => $this->to(), 'registration' => (string) $this->app->config('registration_mode', 'verify')]);
    }

    private function destinations(): \App\SignupDestination
    {
        return \App\SignupDestination::fromConfig($this->app->config('signup_destinations', []));
    }

    /** Where this visitor is heading (?to= or the hidden field): a listed key,
     *  or null. A guest who tapped "Post a story" arrives with ?to=post. */
    private function to(): ?string
    {
        $destinations = $this->destinations();
        return $destinations->key($this->request->get['to'] ?? null)
            ?? $destinations->key($this->request->postStr('to'));
    }

    private static function toQuery(?string $to): string
    {
        return $to === null ? '' : '?to=' . $to;
    }

    #[Post]
    public function attempt(): Response|string
    {
        $email = $this->request->postStr('email');
        $password = $this->request->postStr('password');
        if ($this->auth->throttled($email, $this->request->ip)) {
            \App\ActivityLog::recordOnce($this->db, null, 'auth.signin_throttled', 'too many attempts');
            return new Response(
                $this->render('auth/login', ['title' => \App\Lang::t('auth.login.heading'), 'csrf' => $this->session->csrfToken(),
                    'to' => $this->to(), 'registration' => (string) $this->app->config('registration_mode', 'verify'),
                    'error' => \App\Lang::t('auth.err_throttle')]),
                429
            );
        }
        $ok = $this->auth->attempt($email, $password, $this->request->ip)
            || ($this->tryLegacyUpgrade($email, $password) && $this->auth->attempt($email, $password, $this->request->ip));
        if ($ok) {
            $user = $this->users->findByEmail($email);
            if ($user !== null) {
                if ((int) $user['is_locked'] === 1) {
                    $this->auth->logout();
                    \App\ActivityLog::record($this->db, null, 'auth.signin_failed', 'account locked');
                    return $this->render('auth/login', ['title' => \App\Lang::t('auth.login.heading'), 'csrf' => $this->session->csrfToken(),
                        'to' => $this->to(), 'registration' => (string) $this->app->config('registration_mode', 'verify'),
                        'error' => \App\Lang::t('auth.err_locked')]);
                }
                if ($user['email_verified_at'] === null) {
                    $this->auth->logout();
                    \App\ActivityLog::record($this->db, null, 'auth.signin_failed', 'email not confirmed');
                    // Only while a confirmation is pending: issuing one for any other
                    // unconfirmed account would let its expiry delete that account.
                    $pending = \App\ReadOnlyMode::on() ? null : $this->users->pendingSignup((int) $user['id']);
                    if ($pending !== null) {
                        $this->rememberPending($user);
                        return $this->checkView($pending['email'], $this->to() ?? $pending['destination'], 200,
                            ['error' => \App\Lang::t('auth.err_unverified')]);
                    }
                    return $this->render('auth/login', ['title' => \App\Lang::t('auth.login.heading'), 'csrf' => $this->session->csrfToken(),
                        'to' => $this->to(), 'registration' => (string) $this->app->config('registration_mode', 'verify'),
                        'error' => \App\Lang::t('auth.err_unverified')]);
                }
                if ($user['approved_at'] === null) {
                    $this->auth->logout();
                    \App\ActivityLog::record($this->db, null, 'auth.signin_failed', 'not approved yet');
                    return $this->render('auth/login', ['title' => \App\Lang::t('auth.login.heading'), 'csrf' => $this->session->csrfToken(),
                        'to' => $this->to(), 'registration' => (string) $this->app->config('registration_mode', 'verify'),
                        'error' => \App\Lang::t('auth.err_unapproved')]);
                }
            }
            \App\ActivityLog::record($this->db, (int) ($user['id'] ?? 0) ?: null, 'auth.signin');
            return $this->redirectWithPrefCookies((int) ($user['id'] ?? 0), $this->to());
        }
        // No actor and no typed address: a failed attempt may be a stranger, and the
        // address could be someone else's. (Throttled attempts return above, so a
        // flood cannot grow this log without bound.)
        \App\ActivityLog::record($this->db, null, 'auth.signin_failed', 'wrong email or password');
        return $this->render('auth/login', ['title' => \App\Lang::t('auth.login.heading'), 'csrf' => $this->session->csrfToken(), 'to' => $this->to(), 'registration' => (string) $this->app->config('registration_mode', 'verify'), 'error' => \App\Lang::t('auth.err_wrong')]);
    }

    /** The cookie-sync seam (phase 12d ruling 1): the prefs row is the source
     *  of truth, the 'lang' and 'theme' cookies are the runtime cache the
     *  render path reads (zero queries per page). The one SELECT rides this
     *  write path (budget-exempt); a member with no prefs row, or empty prefs,
     *  gets the plain redirect with no cookie directives. Each directive is
     *  one withAddedHeader leaf on the redirect: Response::send() emits list
     *  leaves with append semantics, so the session cookie the login just
     *  regenerated survives beside them. Flag-off skips the writes (the 12d
     *  off semantics): the stored pref goes inert instead of landing in the
     *  browser's runtime cache. */
    private function redirectWithPrefCookies(int $userId, ?string $to): Response
    {
        // The destination the request or the emailed link carried comes first.
        // Otherwise a guest sent here from "Post a story" gets the form once,
        // then the note is gone. Only listed paths are ever honoured.
        $after = $this->session->get('after_signin');
        $this->session->forget('after_signin');
        $this->session->forget('pending_signup');
        $this->session->forget('pending_epoch');
        $redirect = Response::redirect($this->destinations()->path($to) ?? ($after === '/story/new' ? '/story/new' : '/'));
        if ($userId === 0) return $redirect;
        $prefs = $this->db->one('SELECT lang, theme FROM user_prefs WHERE user_id = ?', [$userId]);
        $cookies = [];
        $lang = (string) ($prefs['lang'] ?? '');
        if (\App\Features::on('peruserlang') && \App\Lang::validCode($lang)) {
            $cookies[] = \App\Cookie::long('lang', $lang);
        }
        $theme = (string) ($prefs['theme'] ?? '');
        // The post-026 value set: a member's stored sepia/night/paper row
        // re-syncs its cookie on a new device. auto never reaches a row (the
        // write points store paper for it), and it is skipped here too.
        if (\App\Features::on('perusertheme') && \in_array($theme, \App\Theme::VALUES, true) && $theme !== 'auto') {
            $cookies[] = \App\Cookie::pref(\App\Theme::COOKIE, $theme);
        } elseif (($own = \App\Theme::current($this->request)) !== null) {
            // Auto stored: this browser keeps its own theme (D4), re-issued
            // script-writable. An older login minted it HttpOnly, which the
            // toggle cannot overwrite; legacy light/dark land as paper/night.
            $cookies[] = \App\Cookie::pref(\App\Theme::COOKIE, $own);
        }
        foreach ($cookies as $cookie) {
            $redirect = $redirect->withAddedHeader('Set-Cookie', $cookie);
        }
        return $redirect;
    }

    /** eFiction imports carry unsalted md5 or legacy bcrypt hashes: on the
     *  first successful legacy verify, rehash to the modern algorithm, clear
     *  BOTH legacy columns, and send the we-moved note. Runs after the
     *  throttle gate, so guessing burns login_attempts rows exactly like a
     *  normal login failure. md5 is checked first and bcrypt only as an
     *  else, so a corrupt double-legacy row has exactly one comparison path
     *  (and one login_attempts burn per wrong try).
     *  Returns whether an upgrade happened; the retry only runs then, so a
     *  wrong password still costs exactly one login_attempts row. */
    private function tryLegacyUpgrade(string $email, string $password): bool
    {
        $row = $this->db->one('SELECT id, legacy_md5, legacy_bcrypt FROM users WHERE email = ? AND (legacy_md5 IS NOT NULL OR legacy_bcrypt IS NOT NULL)', [$email]);
        if ($row === null) return false;
        $verified = $row['legacy_md5'] !== null && hash_equals((string) $row['legacy_md5'], md5($password));
        if (!$verified && $row['legacy_bcrypt'] !== null) $verified = password_verify($password, (string) $row['legacy_bcrypt']);
        if (!$verified) return false;
        $this->db->query('UPDATE users SET password_hash = ?, legacy_md5 = NULL, legacy_bcrypt = NULL WHERE id = ?',
            [password_hash($password, PASSWORD_DEFAULT), $row['id']]);
        // we_moved carries no placeholders: the pair resolves straight from the row.
        [$subject, $body] = \App\Templates::get($this->db, 'we_moved', 'The archive moved',
            "The archive you were a member of has moved.\n\nGood news: the password you just used still works, "
            . "and it is now stored with modern hashing. No action needed; this is just a heads up.");
        try {
            $this->mailer->send($email, $subject, $body);
        } catch (\Throwable $e) {
            error_log("Legacy-upgrade mail failed: {$e->getMessage()}");
        }
        return true;
    }

    public function register(): string
    {
        return $this->render('auth/register', [
            'title' => \App\Lang::t('auth.register.title'),
            'head' => $this->head()->withTitle(\App\Lang::t('auth.register.title'))->withCanonical('/auth/register')->withNoindex(),
            'csrf' => $this->session->csrfToken(),
            'error' => null,
            'to' => $this->to(),
            'mode' => (string) $this->app->config('registration_mode', 'verify'),
            'terms_url' => \App\Notices::termsUrl((string) $this->app->config('signup_terms_url', '')),
        ] + $this->checkFields());
    }

    private function signupCheck(): \App\SignupCheck
    {
        return new \App\SignupCheck($this->db, $this->session, (int) $this->app->config('signup_min_seconds', 3));
    }

    /** The view variables for the signup spam checks: the signed fill-time
     *  stamp and the owner's question, when there is one. */
    private function checkFields(): array
    {
        $check = $this->signupCheck();
        return ['stamp' => $check->stamp(), 'question' => $check->question()['question'] ?? null];
    }

    #[Post]
    public function store(): Response|string
    {
        $mode = (string) $this->app->config('registration_mode', 'verify');
        $penname = $this->request->postStr('penname');
        $email = $this->request->postStr('email');
        $password = $this->request->postStr('password');
        $refusal = $this->signupCheck()->verify([
            \App\SignupCheck::HONEYPOT => $this->request->postStr(\App\SignupCheck::HONEYPOT),
            \App\SignupCheck::STAMP => $this->request->postStr(\App\SignupCheck::STAMP),
            \App\SignupCheck::ANSWER => $this->request->postStr(\App\SignupCheck::ANSWER),
        ]);
        if ($refusal !== null) return $this->registerError($mode, \App\Lang::t($refusal), $penname, $email);
        if (($blocked = \App\Features\Wordfilter\WordFilter::refusal($this->db, $penname)) !== null) return $this->registerError($mode, $blocked, $penname, $email);
        if ($mode === 'verify') {
            // Both gates run BEFORE the account exists, so no account is ever
            // created that its verification mail cannot reach: the per-address
            // mail limit, and the critical bucket's advisory preflight (the
            // send's own statement still decides at send time).
            $limit = new \App\AttemptLimiter($this->db);
            if (!$limit->claim('mail_addr', mb_strtolower($email), $this->request->ip, self::MAIL_ADDR_MAX_PER_ADDRESS, self::MAIL_ADDR_MAX_PER_IP)
                || !$this->mailer->criticalFits()) {
                return $this->registerError($mode, \App\Lang::t('auth.err_mail_busy'), $penname, $email);
            }
        }
        [$ok, $error] = $this->users->register($mode, $penname, $email, $password, $this->request->postStr('invite'));
        if (!$ok) {
            return $this->registerError($mode, $error, $penname, $email);
        }
        // Invite mode lands in the member directory immediately (verified +
        // approved at insert); verify/approval modes complete later, where those
        // paths purge too. A purge with no directory change is a no-op.
        (\App\StaticCache\Cache::configured($this->app))->purgeAuthors();
        $this->logFor($email, 'auth.register', $mode);
        $to = $this->to();
        if ($mode !== 'verify') return Response::redirect('/auth/login' . self::toQuery($to));
        $user = $this->users->findByEmail($email);
        $this->rememberPending($user ?? []);
        if (!$this->sendVerification($email, $to)) {
            // The narrow race: the bucket filled between the preflight and the
            // send, so the account exists but its mail went nowhere. The page
            // says so, offers Resend, and points at Forgot Password, whose
            // reset link also verifies the address.
            return $this->checkView($email, $to, 200, ['mailIssue' => true]);
        }
        return Response::redirect('/auth/check' . self::toQuery($to));
    }

    /** A fresh session id first, so a planted one cannot act for the new account. */
    private function rememberPending(array $user): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
        $this->session->set('pending_signup', (int) ($user['id'] ?? 0));
        $this->session->set('pending_epoch', substr((string) ($user['password_hash'] ?? ''), 0, Auth::EPOCH_LEN));
    }

    /** Whether this browser started the signup with the password the account
     *  still has. Anyone can register someone else's address, so a browser
     *  that cannot show this sets a new password before confirming. */
    private function registeredHere(array $account): bool
    {
        return (int) $this->session->get('pending_signup', 0) === (int) $account['id']
            && hash_equals(substr((string) $account['password_hash'], 0, Auth::EPOCH_LEN), (string) $this->session->get('pending_epoch', ''));
    }

    /** Mint a confirmation link (retiring the last one) and mail it. */
    private function sendVerification(string $email, ?string $to): bool
    {
        $raw = $this->users->createVerification($email, $to);
        $url = rtrim((string) $this->app->config('base_url', 'http://localhost:8080'), '/') . '/auth/verify?t=' . $raw;
        [$subject, $body] = \App\Templates::get($this->db, 'member_verify', 'Verify your account',
            "Welcome to the archive. Confirm your address:\n\n{url}\n\nThe link is valid for 24 hours.");
        try {
            return $this->mailer->send($email, $subject, strtr($body, ['{url}' => $url]), \App\MailGuard::CRITICAL);
        } catch (\Throwable $e) {
            error_log("Verification mail failed: {$e->getMessage()}");
            return false;
        }
    }

    /** @param array{error?: string, mailIssue?: bool, sent?: bool} $state */
    private function checkView(string $email, ?string $to, int $status, array $state = []): Response
    {
        $title = \App\Lang::t('auth.check.heading');
        return new Response($this->render('auth/check', $state + ['title' => $title,
            'head' => $this->head()->withTitle($title)->withCanonical('/auth/check')->withNoindex(),
            'csrf' => $this->session->csrfToken(), 'email' => $email,
            'to' => $this->destinations()->key($to)]), $status);
    }

    /** The signup this browser started and has not confirmed, if any. */
    private function pending(): ?array
    {
        $id = (int) $this->session->get('pending_signup', 0);
        return $id > 0 ? $this->users->pendingSignup($id) : null;
    }

    /** No pending signup: confirmed elsewhere (sign in), or never started one. */
    private function noPending(): Response
    {
        return Response::redirect((int) $this->session->get('pending_signup', 0) > 0
            ? '/auth/login' . self::toQuery($this->to())
            : '/auth/register' . self::toQuery($this->to()));
    }

    public function check(): Response
    {
        $pending = $this->pending();
        return $pending === null ? $this->noPending()
            : $this->checkView($pending['email'], $this->to() ?? $pending['destination'], 200);
    }

    #[Post]
    public function resend(): Response
    {
        $pending = $this->pending();
        if ($pending === null) return $this->noPending();
        return $this->mailPending($pending['email'], $this->to() ?? $pending['destination']);
    }

    #[Post]
    public function readdress(): Response
    {
        $pending = $this->pending();
        if ($pending === null) return $this->noPending();
        $to = $this->to() ?? $pending['destination'];
        $email = $this->request->postStr('email');
        // The refusal says whether an address is taken, so tries are counted first.
        $userId = (int) $this->session->get('pending_signup');
        if (!(new \App\AttemptLimiter($this->db))->claim('readdress', (string) $userId, $this->request->ip, self::READDRESS_MAX_PER_SIGNUP, self::MAIL_ADDR_MAX_PER_IP)) {
            return $this->checkView($pending['email'], $to, 429, ['error' => \App\Lang::t('auth.check.err_wait')]);
        }
        if (($refusal = $this->users->readdressRefusal($userId, $email)) !== null) {
            return $this->checkView($pending['email'], $to, 422, ['error' => $refusal]);
        }
        return $this->mailPending($pending['email'], $to, $email);
    }

    /** Mail the pending account a new link, moving it to $newEmail first when
     *  given. Same per-address and provider limits as registering. */
    private function mailPending(string $email, ?string $to, ?string $newEmail = null): Response
    {
        $target = $newEmail ?? $email;
        $limit = new \App\AttemptLimiter($this->db);
        if (!$limit->claim('mail_addr', mb_strtolower($target), $this->request->ip, self::MAIL_ADDR_MAX_PER_ADDRESS, self::MAIL_ADDR_MAX_PER_IP)) {
            return $this->checkView($email, $to, 429, ['error' => \App\Lang::t('auth.check.err_wait')]);
        }
        if (!$this->mailer->criticalFits()) {
            return $this->checkView($email, $to, 200, ['error' => \App\Lang::t('auth.check.err_busy')]);
        }
        if ($newEmail !== null && !$this->users->readdress((int) $this->session->get('pending_signup'), $email, $newEmail)) {
            return $this->checkView($email, $to, 422, ['error' => \App\Lang::t('auth.check.err_taken')]);
        }
        return $this->sendVerification($target, $to)
            ? $this->checkView($target, $to, 200, ['sent' => true])
            : $this->checkView($target, $to, 200, ['mailIssue' => true]);
    }

    /** The emailed confirmation link lands here. Opening it changes nothing
     *  (mail scanners prefetch links): the button POSTs to activate(). Works
     *  in any browser. */
    public function verify(string $token = ''): Response
    {
        // ?t= like magic(): the request log records paths only. The path form
        // still opens links mailed before the change.
        if ($token === '') {
            $t = $this->request->get['t'] ?? '';
            $token = is_string($t) ? $t : '';
        }
        $account = $this->liveVerification($token);
        return $account === null ? $this->verifyView($token, null)
            : $this->verifyView($token, $account['penname'], !$this->registeredHere($account));
    }

    #[Post]
    public function activate(): Response
    {
        $token = $this->request->postStr('token');
        $account = $this->liveVerification($token);
        if ($account === null) return $this->verifyView('', null);
        // A new hash also ends every session and sign-in link made under the old one.
        $newHash = null;
        if (!$this->registeredHere($account)) {
            $password = $this->request->postStr('password');
            if (strlen($password) < 8) {
                return $this->verifyView($token, $account['penname'], true, \App\Lang::t('auth.err_short'));
            }
            $newHash = password_hash($password, PASSWORD_DEFAULT);
        }
        $user = $this->users->consumeVerification($token, $newHash);
        if ($user === null) return $this->verifyView('', null);
        // The member just became email-verified; in verify mode registration
        // already approved them, so this is the moment they join the directory.
        (\App\StaticCache\Cache::configured($this->app))->purgeAuthors();
        if (($refusal = $this->refusal($user)) !== null) return $this->refused($refusal, $user['destination'] ?? null);
        $this->signIn($user);
        \App\ActivityLog::record($this->db, (int) $user['id'], 'auth.signin');
        return $this->redirectWithPrefCookies((int) $user['id'], $user['destination']);
    }

    /** The account a confirmation link would confirm, or null. An expired
     *  link is consumed on sight, which frees the address. */
    private function liveVerification(string $token): ?array
    {
        $account = $this->users->verification($token);
        if ($account === null || strtotime($account['expires_at']) >= time()) return $account;
        $this->users->consumeVerification($token);
        return null;
    }

    private function verifyView(string $token, ?string $penname, bool $choosePassword = false, ?string $error = null): Response
    {
        $title = \App\Lang::t('auth.verify.heading');
        $html = $this->render('auth/verify', ['title' => $title,
            'head' => $this->head()->withTitle($title)->withCanonical('/auth/verify')->withNoindex(),
            'csrf' => $this->session->csrfToken(), 'token' => $token, 'penname' => $penname,
            'choosePassword' => $choosePassword, 'error' => $error]);
        // Like magic(): the address holds a live credential.
        return (new Response($html, $penname === null ? 410 : ($error !== null ? 422 : 200)))
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Cache-Control', 'private, no-store');
    }

    /** Why this account may not be signed in by an emailed link, or null. */
    private function refusal(array $user): ?string
    {
        return match (true) {
            (int) $user['is_locked'] === 1 => \App\Lang::t('auth.err_locked'),
            $user['approved_at'] === null => \App\Lang::t('auth.err_unapproved'),
            default => null,
        };
    }

    /** $destination is what the emailed link carried, so a later sign-in from
     *  this form still lands there. */
    private function refused(string $error, ?string $destination): Response
    {
        return new Response($this->render('auth/login', ['title' => \App\Lang::t('auth.login.heading'),
            'csrf' => $this->session->csrfToken(), 'error' => $error, 'to' => $this->destinations()->key($destination),
            'registration' => (string) $this->app->config('registration_mode', 'verify')]), 403);
    }

    /** Kip\Auth::establishSession's order (private upstream): a new session
     *  id first, so a planted id never carries the signed-in state. */
    private function signIn(array $user): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
        $this->session->rotateCsrf();
        $this->session->set('user_id', (int) $user['id']);
        $this->session->set('pwd_epoch', substr((string) $user['password_hash'], 0, Auth::EPOCH_LEN));
    }

    private function registerError(string $mode, string $error, string $penname, string $email): Response
    {
        return new Response($this->render('auth/register', [
            'title' => \App\Lang::t('auth.register.title'),
            'head' => $this->head()->withTitle(\App\Lang::t('auth.register.title'))->withCanonical('/auth/register')->withNoindex(),
            'csrf' => $this->session->csrfToken(),
            'error' => $error,
            'to' => $this->to(),
            'mode' => $mode,
            'terms_url' => \App\Notices::termsUrl((string) $this->app->config('signup_terms_url', '')),
            'penname' => $penname, 'email' => $email, 'invite' => $this->request->postStr('invite'),
        ] + $this->checkFields()), 422);
    }

    #[AuthAttr] #[Post]
    public function logout(): Response
    {
        if ((int) $this->session->get('user_id', 0) > 0) \App\ActivityLog::by($this->db, $this->session, 'auth.signout');
        $this->auth->logout();
        // The cookie-sync mirror: the session dies, so the runtime cache dies
        // with it; the next render on this browser is the archive default,
        // not a stale member preference. One withAddedHeader leaf per cleared
        // cookie, the same chain shape the login sync uses.
        return Response::redirect('/')
            ->withAddedHeader('Set-Cookie', \App\Cookie::long('lang', ''))
            ->withAddedHeader('Set-Cookie', \App\Cookie::pref(\App\Theme::COOKIE, ''));
    }

    public function forgot(): string
    {
        return $this->render('auth/forgot', ['title' => \App\Lang::t('auth.forgot.title'),
            'head' => $this->head()->withTitle(\App\Lang::t('auth.forgot.title'))->withCanonical('/auth/forgot')->withNoindex(), 'sent' => false]);
    }

    #[Post]
    public function remind(): string
    {
        $email = $this->request->postStr('email');
        // The per-address mail limit runs before the reset token: a refused
        // claim mints no token and sends nothing, and the page is the same
        // page either way (the claim counts whether or not the account exists).
        if (!(new \App\AttemptLimiter($this->db))->claim('mail_addr', mb_strtolower($email), $this->request->ip, self::MAIL_ADDR_MAX_PER_ADDRESS, self::MAIL_ADDR_MAX_PER_IP)) {
            return $this->render('auth/forgot', ['title' => \App\Lang::t('auth.forgot.title'), 'sent' => true]);
        }
        $token = $this->auth->createReset($email, $this->request->ip);
        if ($token !== null) {
            $url = rtrim((string) $this->app->config('base_url', 'http://localhost:8080'), '/') . "/auth/reset/{$token}";
            [$subject, $body] = \App\Templates::get($this->db, 'password_reset', 'Reset your password',
                "Someone (hopefully you) asked to reset the password for this address.\n\n"
                . "Reset link (valid 30 minutes):\n{url}\n\nIf this wasn't you, ignore this email.");
            // Deferred past the response: this send happens only for existing
            // accounts, so its duration must not show in the response time.
            $this->app->defer(function () use ($email, $subject, $body, $url): void {
                $this->logFor($email, 'auth.reset_requested');
                try {
                    if (!$this->mailer->send($email, $subject, strtr($body, ['{url}' => $url]), \App\MailGuard::CRITICAL)) {
                        // A ceiling refusal gets a log line (subject only, never
                        // the address); the page was already identical either way.
                        error_log('Password-reset mail skipped: the verification mail limit is reached');
                        return;
                    }
                } catch (\Throwable $e) {
                    // A mailer failure must not become an account-existence oracle: the page
                    // is identical either way, and the failure lands in the server log.
                    error_log("Password-reset mail failed for a known address: {$e->getMessage()}");
                }
            });
        }
        // Same page whether the account exists or not, no enumeration.
        return $this->render('auth/forgot', ['title' => \App\Lang::t('auth.forgot.title'), 'sent' => true]);
    }

    public function reset(string $token): string
    {
        return $this->resetView($token, null);
    }

    #[Post]
    public function confirm(): Response|string
    {
        $token = $this->request->postStr('token');
        $password = $this->request->postStr('password');
        if (strlen($password) < 8) {
            return new Response($this->resetView($token, \App\Lang::t('auth.err_short')), 422);
        }
        // Read before resetPassword(), which deletes the row on success.
        $email = $this->db->one('SELECT email FROM password_resets WHERE token_hash = ?', [hash('sha256', $token)])['email'] ?? null;
        if (!$this->auth->resetPassword($token, $password)) {
            return new Response($this->resetView($token, \App\Lang::t('auth.err_reset')), 422);
        }
        // Opening a link mailed to the address proves the member owns it, so a
        // completed reset also verifies the email. Without this a member who
        // never got the verification mail resets, then still cannot sign in.
        if ($email !== null) {
            $this->markVerified('email = ?', (string) $email);
            $this->logFor((string) $email, 'auth.reset_done');
        }
        return Response::redirect('/auth/login');
    }

    private function resetView(string $token, ?string $error): string
    {
        return $this->render('auth/reset', ['title' => \App\Lang::t('auth.reset.heading'),
            'head' => $this->head()->withTitle(\App\Lang::t('auth.reset.heading'))->withCanonical($this->request->path)->withNoindex(),
            'token' => $token, 'error' => $error]);
    }

    public function link(): Response
    {
        return $this->linkView(null, 200);
    }

    #[Post]
    public function send(): Response
    {
        $email = $this->request->postStr('email');
        // The per-address mail limit (the remind() mirror): a refused claim
        // mints no link and sends nothing, and the page is the same page.
        if (!(new \App\AttemptLimiter($this->db))->claim('mail_addr', mb_strtolower($email), $this->request->ip, self::MAIL_ADDR_MAX_PER_ADDRESS, self::MAIL_ADDR_MAX_PER_IP)) {
            return $this->linkView('sent', 200);
        }
        $token = (new \App\LoginLinks($this->db))->request($email, $this->request->ip, $this->to());
        if ($token !== null) {
            $url = \App\LoginLinks::url((string) $this->app->config('base_url', 'http://localhost:8080'), $token);
            [$subject, $body] = \App\Templates::get($this->db, 'signin_link', ...\App\Templates::pair('signin_link'));
            // Deferred past the response, like remind(): this send happens only
            // for real accounts, so its duration must not show in the timing.
            $this->app->defer(function () use ($email, $subject, $body, $url): void {
                $this->logFor($email, 'auth.link_requested');
                try {
                    if (!$this->mailer->send($email, $subject, strtr($body, ['{url}' => $url]), \App\MailGuard::CRITICAL)) {
                        error_log('Sign-in link mail skipped: the verification mail limit is reached');
                        return;
                    }
                } catch (\Throwable $e) {
                    error_log("Sign-in link mail failed for a known address: {$e->getMessage()}");
                }
            });
        }
        // Same page whether the account exists or not, no enumeration.
        return $this->linkView('sent', 200);
    }

    /** The emailed link lands here. Opening it never signs in: mail scanners
     *  prefetch links, so the visitor presses a button that POSTs to enter(). */
    public function magic(): Response
    {
        $token = (string) ($this->request->get['t'] ?? '');
        if (!(new \App\LoginLinks($this->db))->peek($token)) return $this->linkView('expired', 410);
        $heading = \App\Lang::t('auth.link.magic_heading');
        $html = $this->render('auth/magic', ['title' => $heading,
            'head' => $this->head()->withTitle($heading)->withCanonical('/auth/magic')->withNoindex(),
            'csrf' => $this->session->csrfToken(), 'token' => $token]);
        // The page carries a live credential: never let it leave as a
        // Referer, and never let any cache keep it.
        return (new Response($html, 200))
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Cache-Control', 'private, no-store');
    }

    #[Post]
    public function enter(): Response
    {
        $user = (new \App\LoginLinks($this->db))->consume($this->request->postStr('t'));
        if ($user === null) return $this->linkView('expired', 410);
        // Refuse first: a locked or unapproved member must not burn their
        // password on a valid link only to be refused anyway (after a later
        // unlock they could then never sign in without a reset).
        if (($refusal = $this->refusal($user)) !== null) return $this->refused($refusal, $user['destination'] ?? null);
        // The link went to the account's address, so using it verifies the
        // email, the same as the verification link would.
        if ($user['email_verified_at'] === null) {
            // Someone may have pre-registered this address with a password of
            // their own: verifying by link retires that password too.
            $changed = $this->db->query('UPDATE users SET email_verified_at = ?, password_hash = ? WHERE id = ? AND email_verified_at IS NULL',
                [date('c'), password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), (int) $user['id']])->rowCount();
            if ($changed > 0) (\App\StaticCache\Cache::configured($this->app))->purgeAuthors();
            $user = ($this->db->one('SELECT * FROM users WHERE id = ?', [$user['id']]) ?? []) + $user;
        }
        $this->signIn($user);
        \App\ActivityLog::record($this->db, (int) $user['id'], 'auth.link_used');
        return $this->redirectWithPrefCookies((int) $user['id'], $user['destination']);
    }

    /** Log an account event for the member who owns $email. The address itself is
     *  never stored; an address with no account logs nothing. */
    private function logFor(string $email, string $action, string $detail = ''): void
    {
        $id = (int) ($this->users->findByEmail($email)['id'] ?? 0);
        if ($id > 0) \App\ActivityLog::record($this->db, $id, $action, $detail);
    }

    /** Stamp email_verified_at once (never move an existing stamp). A newly
     *  verified, approved member joins the directory, as in verify(). */
    private function markVerified(string $where, int|string $value): void
    {
        $changed = $this->db->query("UPDATE users SET email_verified_at = ? WHERE {$where} AND email_verified_at IS NULL",
            [date('c'), $value])->rowCount();
        if ($changed > 0) (\App\StaticCache\Cache::configured($this->app))->purgeAuthors();
    }

    /** @param null|'sent'|'expired' $state */
    private function linkView(?string $state, int $status): Response
    {
        $title = \App\Lang::t('auth.link.title');
        return new Response($this->render('auth/link', ['title' => $title,
            'head' => $this->head()->withTitle($title)->withCanonical('/auth/link')->withNoindex(),
            'state' => $state, 'to' => $this->to(), 'loggedIn' => \App\Viewer::id($this->request, $this->session, $this->db) !== 0]), $status);
    }

}
