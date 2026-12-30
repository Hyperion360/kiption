<?php // app/Features/Auth/Tests/SignupFlowTest.php
namespace App\Features\Auth\Tests;

use Kip\App;
use Kip\Database;
use Kip\Http\Response;
use Kip\Migrations\Migrator;
use Kip\Testing\TestClient;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\TestCase;

/** Signup keeps its place: register, the Check Your Email page, the one-button
 *  confirmation, sign in and the sign-in link all end on the page the visitor
 *  was heading for, as long as that page is on the site's own list. */
#[Medium]
final class SignupFlowTest extends TestCase
{
    private string $path = '';
    private string $mailLog = '';
    private Database $db;

    protected function setUp(): void
    {
        $this->path = \App\Tests\Support\SchemaTemplate::seededPath('kiption-flow-');
        $this->mailLog = tempnam(sys_get_temp_dir(), 'kiption-flow-mail-') . '.log';
        $this->db = new Database('sqlite:' . $this->path);
        (new Migrator($this->db, \App\Tests\Support\AppLayout::migrations()))->migrate();
    }

    protected function tearDown(): void
    {
        @unlink($this->path); @unlink($this->path . '-wal'); @unlink($this->path . '-shm');
        @unlink($this->mailLog);
    }

    /** A new browser: its own session. */
    private function client(array $overrides = []): TestClient
    {
        return new TestClient(new App(array_merge([
            'app_dir' => dirname(__DIR__, 4) . '/app',
            'env' => 'prod',
            'views' => dirname(__DIR__, 4) . '/app/views',
            'db' => ['dsn' => 'sqlite:' . $this->path],
            'log_db' => ['dsn' => 'sqlite::memory:'],
            'mail' => ['transport' => 'log', 'log_path' => $this->mailLog, 'from' => 'noreply@localhost'],
            'site_name' => 'Kiption',
            'base_url' => 'https://archive.example',
            'signup_min_seconds' => 0,
            'signup_destinations' => ['series' => '/series/new'],
        ], $overrides)));
    }

    private function register(TestClient $client, array $overrides = []): Response
    {
        return $client->postWithToken('/auth/store', $overrides + [
            'penname' => 'newperson', 'email' => 'n@e.test', 'password' => 'password123', 'to' => 'series',
        ]);
    }

    private function mailed(string $route): string
    {
        $found = preg_match_all('#/auth/' . $route . '([0-9a-f]{64})#', (string) @file_get_contents($this->mailLog), $m);
        $this->assertGreaterThan(0, $found, 'the mail was written');
        return $m[1][count($m[1]) - 1];
    }

    private function mailCount(): int
    {
        return preg_match_all('#/auth/verify\?t=#', (string) @file_get_contents($this->mailLog));
    }

    private function user(string $email = 'n@e.test'): ?array
    {
        return $this->db->one('SELECT * FROM users WHERE email = ?', [$email]);
    }

    public function test_the_register_form_has_no_confirm_password_field(): void
    {
        $body = $this->client()->get('/auth/register')->body;
        $this->assertStringNotContainsString('name="confirm"', $body);
        $this->assertStringContainsString('autocomplete="new-password"', $body);
    }

    public function test_the_destination_rides_the_register_and_login_forms_and_their_links(): void
    {
        $register = $this->client()->get('/auth/register', ['to' => 'series'])->body;
        $this->assertStringContainsString('name="to" value="series"', $register);
        $this->assertStringContainsString('href="/auth/login?to=series"', $register);
        $login = $this->client()->get('/auth/login', ['to' => 'series'])->body;
        $this->assertStringContainsString('name="to" value="series"', $login);
        $this->assertStringContainsString('href="/auth/register?to=series"', $login);
        $this->assertStringContainsString('href="/auth/link?to=series"', $login);
        $this->assertStringContainsString('name="to" value="series"', $this->client()->get('/auth/link', ['to' => 'series'])->body);
    }

    public function test_the_plain_login_page_offers_to_create_an_account_only_while_registration_is_open(): void
    {
        $link = 'href="/auth/register">Create an Account</a>';
        $this->assertStringContainsString($link, $this->client()->get('/auth/login')->body);
        $this->assertStringNotContainsString($link, $this->client(['registration_mode' => 'closed'])->get('/auth/login')->body);
    }

    public function test_resending_is_the_main_button_on_check_your_email(): void
    {
        $client = $this->client();
        $this->register($client);
        $body = $client->get('/auth/check', ['to' => 'series'])->body;
        $this->assertStringContainsString('<button class="btn-primary">Resend the Email</button>', $body);
        $this->assertStringContainsString('<button class="btn-secondary">Change Email</button>', $body);
    }

    public function test_a_destination_that_is_not_listed_never_appears_or_redirects(): void
    {
        foreach (['https://evil.test', '//evil.test', '/series/new', 'nope'] as $to) {
            foreach (['/auth/register', '/auth/login', '/auth/link'] as $page) {
                $body = $this->client()->get($page, ['to' => $to])->body;
                $this->assertStringNotContainsString('name="to"', $body, "$page $to");
                $this->assertStringNotContainsString('evil.test', $body, "$page $to");
            }
        }
        $this->register($this->client(), ['to' => 'https://evil.test']);
        $this->assertNull($this->db->one("SELECT destination FROM email_verifications")['destination']);
        $client = $this->client();
        $res = $client->postWithToken('/auth/activate', ['token' => $this->mailed('verify\?t='), 'password' => 'password456']);
        $this->assertSame('/', $res->headers['Location']);
    }

    public function test_registering_lands_on_check_your_email_with_the_address(): void
    {
        $client = $this->client();
        $res = $this->register($client);
        $this->assertSame(302, $res->status, $res->body);
        $this->assertSame('/auth/check?to=series', $res->headers['Location']);
        $this->assertSame('series', $this->db->one('SELECT destination FROM email_verifications')['destination']);
        $page = $client->get('/auth/check', ['to' => 'series']);
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('Check Your Email', $page->body);
        $this->assertStringContainsString('n@e.test', $page->body);
        $this->assertStringContainsString('action="/auth/resend"', $page->body);
        $this->assertStringContainsString('action="/auth/readdress"', $page->body);
        $this->assertStringContainsString('noindex', $page->body);
    }

    public function test_check_your_email_shows_nothing_to_a_browser_that_did_not_register(): void
    {
        $this->register($this->client());
        $res = $this->client()->get('/auth/check');
        $this->assertSame(302, $res->status);
        $this->assertSame('/auth/register', $res->headers['Location']);
        foreach (['/auth/resend' => [], '/auth/readdress' => ['email' => 'thief@e.test']] as $route => $data) {
            $this->assertSame('/auth/register', $this->client()->postWithToken($route, $data)->headers['Location'], $route);
        }
        $this->assertNotNull($this->user());
        $this->assertSame(1, $this->mailCount());
    }

    public function test_opening_the_emailed_link_changes_nothing_and_offers_one_button(): void
    {
        $this->register($this->client());
        $token = $this->mailed('verify\?t=');
        $page = $this->client()->get('/auth/verify/' . $token);
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('action="/auth/activate"', $page->body);
        $this->assertStringContainsString('newperson', $page->body, 'the visitor sees whose account they are about to enter');
        $this->assertSame('private, no-store', $page->headers['Cache-Control']);
        $this->assertSame('no-referrer', $page->headers['Referrer-Policy']);
        $this->assertNull($this->user()['email_verified_at'], 'a mail scanner fetching the link confirms nothing');
    }

    public function test_the_button_in_the_registering_browser_keeps_the_password_and_asks_for_nothing(): void
    {
        $client = $this->client();
        $this->register($client);
        $hash = $this->user()['password_hash'];
        $token = $this->mailed('verify\?t=');
        $this->assertStringNotContainsString('name="password"', $client->get('/auth/verify/' . $token)->body);
        $res = $client->postWithToken('/auth/activate', ['token' => $token]);
        $this->assertSame('/series/new', $res->headers['Location']);
        $this->assertSame($hash, $this->user()['password_hash']);
        $this->assertSame((int) $this->user()['id'], (int) $client->session->get('user_id'));
    }

    public function test_another_browser_must_choose_a_password_before_anything_changes(): void
    {
        $this->register($this->client());
        $hash = $this->user()['password_hash'];
        $token = $this->mailed('verify\?t=');
        $owner = $this->client();
        $this->assertStringContainsString('name="password"', $owner->get('/auth/verify/' . $token)->body);
        foreach ([[], ['password' => 'short']] as $data) {
            $res = $owner->postWithToken('/auth/activate', ['token' => $token] + $data);
            $this->assertSame(422, $res->status);
            $this->assertStringContainsString('name="password"', $res->body);
            $this->assertStringContainsString('at least 8 characters', $res->body);
        }
        $this->assertNull($this->user()['email_verified_at']);
        $this->assertSame($hash, $this->user()['password_hash']);
        $this->assertNull($owner->session->get('user_id'));
    }

    public function test_confirming_from_another_browser_retires_the_registrants_password_and_sessions(): void
    {
        // Someone registers with another person's address and their own password.
        $registrant = $this->client();
        $this->register($registrant);
        $registrant->session->set('user_id', (int) $this->user()['id']);
        $registrant->session->set('pwd_epoch', substr($this->user()['password_hash'], 0, \Kip\Auth::EPOCH_LEN));
        $this->assertTrue(\App\SessionGuard::valid($this->db, $registrant->session));

        $owner = $this->client();
        $token = $this->mailed('verify\?t=');
        $res = $owner->postWithToken('/auth/activate', ['token' => $token, 'password' => 'owners-own-secret']);
        $this->assertSame(302, $res->status, $res->body);
        $this->assertSame('/series/new', $res->headers['Location']);
        $this->assertNotNull($this->user()['email_verified_at']);
        $this->assertTrue(\App\SessionGuard::valid($this->db, $owner->session));
        $this->assertFalse(\App\SessionGuard::valid($this->db, $registrant->session), 'earlier sessions end');

        $old = $this->client();
        $old->postWithToken('/auth/attempt', ['email' => 'n@e.test', 'password' => 'password123']);
        $this->assertNull($old->session->get('user_id'), 'the first password no longer works');
        $new = $this->client();
        $new->postWithToken('/auth/attempt', ['email' => 'n@e.test', 'password' => 'owners-own-secret']);
        $this->assertNotNull($new->session->get('user_id'));
        $again = $this->client()->postWithToken('/auth/activate', ['token' => $token, 'password' => 'owners-own-secret']);
        $this->assertSame(410, $again->status, 'the link works once');
    }

    public function test_a_browser_holding_an_older_password_for_the_same_account_id_is_not_trusted(): void
    {
        // The account id alone is not proof: the password changed since signup.
        $client = $this->client();
        $this->register($client);
        $this->db->query("UPDATE users SET password_hash = ?", [password_hash('someone-elses', PASSWORD_DEFAULT)]);
        $res = $client->postWithToken('/auth/activate', ['token' => $this->mailed('verify\?t=')]);
        $this->assertSame(422, $res->status);
    }

    public function test_a_locked_account_is_confirmed_but_not_signed_in(): void
    {
        $this->register($this->client());
        $this->db->query("UPDATE users SET is_locked = 1 WHERE email = 'n@e.test'");
        $client = $this->client();
        $res = $client->postWithToken('/auth/activate', ['token' => $this->mailed('verify\?t='), 'password' => 'password456']);
        $this->assertSame(403, $res->status);
        $this->assertNull($client->session->get('user_id'));
    }

    public function test_a_member_refused_after_confirming_keeps_the_destination_on_the_login_form(): void
    {
        $this->register($this->client());
        $this->db->query("UPDATE users SET approved_at = NULL WHERE email = 'n@e.test'");
        $res = $this->client()->postWithToken('/auth/activate', ['token' => $this->mailed('verify\?t='), 'password' => 'password456']);
        $this->assertSame(403, $res->status);
        $this->assertStringContainsString('name="to" value="series"', $res->body);
    }

    public function test_an_expired_link_signs_nobody_in_and_frees_the_address(): void
    {
        $this->register($this->client());
        $token = $this->mailed('verify\?t=');
        $this->db->query("UPDATE email_verifications SET expires_at = '2000-01-01T00:00:00Z'");
        $res = $this->client()->get('/auth/verify/' . $token);
        $this->assertSame(410, $res->status);
        $this->assertStringContainsString('href="/auth/register"', $res->body);
        $this->assertNull($this->user());
    }

    public function test_resend_mails_a_new_link_that_keeps_the_destination(): void
    {
        $client = $this->client();
        $this->register($client);
        $first = $this->mailed('verify\?t=');
        $res = $client->postWithToken('/auth/resend');
        $this->assertSame(200, $res->status, $res->body);
        $this->assertStringContainsString('We sent a new link.', $res->body);
        $second = $this->mailed('verify\?t=');
        $this->assertNotSame($first, $second);
        $this->assertSame(410, $this->client()->get('/auth/verify/' . $first)->status);
        $this->assertSame('/series/new', $this->client()->postWithToken('/auth/activate', ['token' => $second, 'password' => 'password456'])->headers['Location']);
    }

    public function test_resend_stops_at_the_per_address_mail_limit(): void
    {
        $client = $this->client();
        $this->register($client);
        $client->postWithToken('/auth/resend');
        $client->postWithToken('/auth/resend');
        $res = $client->postWithToken('/auth/resend');
        $this->assertSame(429, $res->status);
        $this->assertSame(3, $this->mailCount());
    }

    public function test_a_resend_the_mail_server_refuses_says_so_and_offers_the_reset_page(): void
    {
        $client = $this->client();
        $this->register($client);
        // A directory where the log file should be makes the next send fail.
        unlink($this->mailLog);
        mkdir($this->mailLog);
        $errorLog = ini_set('error_log', '/dev/null');
        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            $res = $client->postWithToken('/auth/resend');
        } finally {
            restore_error_handler();
            ini_set('error_log', (string) $errorLog);
            rmdir($this->mailLog);
        }
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('could not be sent', $res->body);
        $this->assertStringContainsString('href="/auth/forgot"', $res->body);
        $this->assertStringNotContainsString('We sent a new link', $res->body);
    }

    public function test_change_email_moves_the_pending_account_and_kills_the_old_link(): void
    {
        $client = $this->client();
        $this->register($client, ['email' => 'typo@e.test']);
        $old = $this->mailed('verify\?t=');
        $res = $client->postWithToken('/auth/readdress', ['email' => 'right@e.test']);
        $this->assertSame(200, $res->status, $res->body);
        $this->assertStringContainsString('right@e.test', $res->body);
        $this->assertNull($this->user('typo@e.test'));
        $this->assertNotNull($this->user('right@e.test'));
        $this->assertSame(410, $this->client()->get('/auth/verify/' . $old)->status);
        $this->assertSame('/series/new', $this->client()->postWithToken('/auth/activate', ['token' => $this->mailed('verify\?t='), 'password' => 'password456'])->headers['Location']);
    }

    public function test_change_email_refuses_a_bad_or_taken_address(): void
    {
        $client = $this->client();
        $this->register($client);
        foreach (['not-an-address' => 'not valid', 'demo@example.test' => 'already registered', 'DEMO@Example.test' => 'already registered'] as $email => $message) {
            $res = $client->postWithToken('/auth/readdress', ['email' => $email]);
            $this->assertSame(422, $res->status, $email);
            $this->assertStringContainsString($message, $res->body, $email);
        }
        $this->assertNotNull($this->user());
    }

    public function test_change_email_stops_working_once_the_account_is_confirmed(): void
    {
        $client = $this->client();
        $this->register($client);
        $this->client()->postWithToken('/auth/activate', ['token' => $this->mailed('verify\?t='), 'password' => 'password456']);
        $res = $client->postWithToken('/auth/readdress', ['email' => 'late@e.test']);
        $this->assertSame('/auth/login', $res->headers['Location'], 'confirmed elsewhere: sign in');
        $this->assertNotNull($this->user());
    }

    public function test_an_unconfirmed_member_who_signs_in_gets_check_your_email(): void
    {
        $this->register($this->client());
        $other = $this->client();
        $res = $other->postWithToken('/auth/attempt', ['email' => 'n@e.test', 'password' => 'password123', 'to' => 'series']);
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('verify your email first', $res->body);
        $this->assertStringContainsString('action="/auth/resend"', $res->body);
        $this->assertStringContainsString('name="to" value="series"', $res->body);
        $this->assertNull($other->session->get('user_id'));
        $this->assertSame(200, $other->postWithToken('/auth/resend', ['to' => 'series'])->status);
    }

    public function test_an_unverified_account_with_no_pending_signup_gets_no_new_link(): void
    {
        // Its confirmation link could expire, and an expired link deletes the account.
        $this->register($this->client());
        $this->db->query('DELETE FROM email_verifications');
        $res = $this->client()->postWithToken('/auth/attempt', ['email' => 'n@e.test', 'password' => 'password123']);
        $this->assertStringContainsString('verify your email first', $res->body);
        $this->assertStringNotContainsString('action="/auth/resend"', $res->body);
    }

    public function test_signing_in_with_a_destination_opens_it_and_without_one_goes_home(): void
    {
        $this->register($this->client(['registration_mode' => 'open']));
        $form = ['email' => 'n@e.test', 'password' => 'password123'];
        $this->assertSame('/series/new', $this->client()->postWithToken('/auth/attempt', $form + ['to' => 'series'])->headers['Location']);
        $this->assertSame('/', $this->client()->postWithToken('/auth/attempt', $form + ['to' => 'https://evil.test'])->headers['Location']);
        $this->assertSame('/', $this->client()->postWithToken('/auth/attempt', $form)->headers['Location']);
    }

    public function test_a_failed_sign_in_keeps_the_destination(): void
    {
        $res = $this->client()->postWithToken('/auth/attempt', ['email' => 'no@e.test', 'password' => 'password123', 'to' => 'series']);
        $this->assertStringContainsString('name="to" value="series"', $res->body);
    }

    public function test_the_sign_in_link_carries_the_destination_to_another_browser(): void
    {
        $this->register($this->client(['registration_mode' => 'open']));
        $this->client()->postWithToken('/auth/send', ['email' => 'n@e.test', 'to' => 'series']);
        $res = $this->client()->postWithToken('/auth/enter', ['t' => $this->mailed('magic\?t=')]);
        $this->assertSame('/series/new', $res->headers['Location']);
    }

    public function test_a_sign_in_link_asked_for_before_confirming_keeps_the_signup_destination(): void
    {
        $this->register($this->client());
        $this->client()->postWithToken('/auth/send', ['email' => 'n@e.test']);
        $res = $this->client()->postWithToken('/auth/enter', ['t' => $this->mailed('magic\?t=')]);
        $this->assertSame('/series/new', $res->headers['Location']);
    }

    public function test_the_new_pages_stay_inside_the_one_query_budget(): void
    {
        $app = new App(['app_dir' => dirname(__DIR__, 4) . '/app', 'env' => 'prod', 'views' => dirname(__DIR__, 4) . '/app/views',
            'db' => ['dsn' => 'sqlite:' . $this->path], 'log_db' => ['dsn' => 'sqlite::memory:'],
            'mail' => ['transport' => 'log', 'log_path' => $this->mailLog, 'from' => 'noreply@localhost'], 'signup_min_seconds' => 0]);
        $client = new TestClient($app);
        $this->register($client);
        $db = $app->container->make(Database::class);
        foreach (['/auth/check', '/auth/verify/' . $this->mailed('verify\?t=')] as $path) {
            $queries = 0;
            \App\Tests\Support\QueryTap::on($db, function () use (&$queries): void { $queries++; });
            $this->assertSame(200, $client->get($path)->status, $path);
            \App\Tests\Support\QueryTap::off($db);
            $this->assertLessThanOrEqual(1, $queries, $path);
        }
    }

    public function test_the_request_log_never_holds_a_live_confirmation_token(): void
    {
        $log = $this->path . '-log';
        $client = $this->client(['log_db' => ['dsn' => 'sqlite:' . $log]]);
        $this->register($client);
        $this->assertStringContainsString('/auth/verify?t=', (string) file_get_contents($this->mailLog));
        $token = $this->mailed('verify\?t=');
        $this->assertSame(200, $client->get('/auth/verify', ['t' => $token])->status);
        $paths = array_column((new Database('sqlite:' . $log))->all('SELECT path FROM requests'), 'path');
        foreach (glob($log . '*') as $file) @unlink($file);
        $this->assertContains('/auth/verify', $paths);
        $this->assertStringNotContainsString($token, implode("\n", $paths));
    }

    public function test_change_email_cannot_be_used_to_probe_addresses_without_limit(): void
    {
        $client = $this->client();
        $this->register($client);
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(422, $client->postWithToken('/auth/readdress', ['email' => 'demo@example.test'])->status, "try $i");
        }
        $res = $client->postWithToken('/auth/readdress', ['email' => 'demo@example.test']);
        $this->assertSame(429, $res->status);
        $this->assertStringNotContainsString('already registered', $res->body);
    }

    public function test_the_story_form_reason_survives_the_whole_trip(): void
    {
        $this->register($this->client(), ['to' => 'post']);
        $res = $this->client()->postWithToken('/auth/activate', ['token' => $this->mailed('verify\?t='), 'password' => 'password456']);
        $this->assertSame('/story/new', $res->headers['Location']);
    }
}
