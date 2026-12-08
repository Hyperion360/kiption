<?php // app/Features/Contact/Tests/ContactTest.php
namespace App\Features\Contact\Tests;
use PHPUnit\Framework\Attributes\Medium;
use Kip\App;
use Kip\Database;
use Kip\Migrations\Migrator;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/** The public /contact form. */
#[Medium]
final class ContactTest extends TestCase
{
    private string $path = '';
    private string $log = '';
    private Database $db;

    protected function setUp(): void
    {
        \App\Features::reset();
        $this->path = \App\Tests\Support\SchemaTemplate::seededPath('kiption-ct-');
        $this->log = tempnam(sys_get_temp_dir(), 'kiption-ct-mail-');
        $this->db = new Database('sqlite:' . $this->path);
        (new Migrator($this->db, \App\Tests\Support\AppLayout::migrations()))->migrate();
        \App\Features::init($this->db, []);
        \App\Adminness::setRole($this->db, (int) $this->db->one("SELECT id FROM users WHERE penname = 'betafriend'")['id'], 'admin');
        \App\Adminness::setRole($this->db, (int) $this->db->one("SELECT id FROM users WHERE penname = 'Demo Author'")['id'], 'admin');
    }

    protected function tearDown(): void
    {
        @unlink($this->path); @unlink($this->path . '-wal'); @unlink($this->path . '-shm'); @unlink($this->log);
        \App\Features::reset();
    }

    private function client(array $extra = []): TestClient
    {
        return new TestClient(new App([
            'app_dir' => dirname(__DIR__, 4) . '/app',
            'env' => 'prod',
            'views' => dirname(__DIR__, 4) . '/app/views',
            'db' => ['dsn' => 'sqlite:' . $this->path],
            'log_db' => ['dsn' => 'sqlite::memory:'],
            'mail' => ['transport' => 'log', 'log_path' => $this->log, 'from' => 'noreply@localhost'],
            'uploads' => ['dir' => sys_get_temp_dir() . '/kiption-ct-upl'],
            'site_name' => 'Kiption', 'base_url' => 'https://archive.example',
        ] + $extra));
    }

    private function form(array $over = []): array
    {
        return $over + ['name' => 'Pat Reader', 'email' => 'pat@example.test', 'message' => 'Hello, a question about the archive.', 'website' => ''];
    }

    private function mail(): string
    {
        return (string) file_get_contents($this->log);
    }

    public function test_the_form_renders_with_a_hidden_honeypot(): void
    {
        $res = $this->client()->get('/contact');
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('action="/contact/send"', $res->body);
        $this->assertStringContainsString('name="website"', $res->body);
        $this->assertMatchesRegularExpression('/<div hidden[^>]*>.*name="website"/s', $res->body);
    }

    public function test_removed_menu_links_stay_hidden_on_the_contact_page(): void
    {
        $navFile = tempnam(sys_get_temp_dir(), 'kiption-ct-nav-') . '.json';
        $this->db->query('DELETE FROM nav_links');
        $this->db->query('INSERT INTO nav_links (label, url, position) VALUES (?,?,?)', ['Recent', '/browse/recent', 1]);
        \App\NavLinks::rebuild($this->db, $navFile);
        $body = $this->client(['nav_file' => $navFile])->get('/contact')->body;
        $this->assertStringContainsString('href="/browse/recent"', $body);
        $this->assertStringNotContainsString('href="/browse/authors"', $body);
        $this->assertStringNotContainsString('href="/series"', $body);
        @unlink($navFile);
    }

    public function test_a_signed_in_member_is_not_offered_a_log_in_link(): void
    {
        $this->assertStringContainsString('<a class="nav-account" href="/auth/login">', $this->client()->get('/contact')->body);
        $id = (int) $this->db->one("SELECT id FROM users WHERE penname = 'Demo Author'")['id'];
        $body = $this->client()->actingAs($id)->get('/contact')->body;
        $this->assertStringContainsString('<a class="nav-account" href="/account">', $body);
        $this->assertStringNotContainsString('href="/auth/login"', $body);
        $link = $this->client()->actingAs($id)->get('/auth/link')->body;
        $this->assertStringContainsString('<a class="nav-account" href="/account">', $link);
    }

    public function test_a_message_goes_to_every_admin(): void
    {
        $c = $this->client();
        $res = $c->postWithToken('/contact/send', $this->form());
        $this->assertSame(302, $res->status, $res->body);
        $this->assertSame('/contact?sent=1', $res->headers['Location'] ?? '');
        $mail = $this->mail();
        $this->assertStringContainsString('beta@example.test', $mail);
        $this->assertStringContainsString('demo@example.test', $mail);
        $this->assertStringContainsString('Pat Reader', $mail);
        $this->assertStringContainsString('a question about the archive', $mail);
        $this->assertStringContainsString('Thank you', $c->get('/contact', ['sent' => '1'])->body);
    }

    public function test_a_locked_admin_gets_nothing(): void
    {
        $this->db->query("UPDATE users SET is_locked = 1 WHERE penname = 'betafriend'");
        $this->client()->postWithToken('/contact/send', $this->form());
        $this->assertStringNotContainsString('beta@example.test', $this->mail());
        $this->assertStringContainsString('demo@example.test', $this->mail());
    }

    public function test_the_honeypot_is_dropped_silently(): void
    {
        $res = $this->client()->postWithToken('/contact/send', $this->form(['website' => 'http://spam.example']));
        $this->assertSame(302, $res->status);
        $this->assertSame('/contact?sent=1', $res->headers['Location'] ?? '', 'looks like success to a bot');
        $this->assertSame('', $this->mail());
        // The cheap branch is not free: a honeypot hit spends a throttle slot
        // like a real send would, so a bot cannot probe at unlimited rate.
        $this->assertSame(1, (int) $this->db->one("SELECT COUNT(*) c FROM login_attempts WHERE kind = 'contact'")['c']);
    }

    public function test_the_fourth_message_in_a_window_is_rate_limited(): void
    {
        $c = $this->client();
        for ($i = 0; $i < 3; $i++) $this->assertSame(302, $c->postWithToken('/contact/send', $this->form())->status);
        $res = $c->postWithToken('/contact/send', $this->form(['message' => 'fourth']));
        $this->assertSame(429, $res->status);
        $this->assertStringNotContainsString('fourth', $this->mail());
    }

    public function test_bad_input_is_refused_and_sends_nothing(): void
    {
        $c = $this->client();
        $this->assertSame(422, $c->postWithToken('/contact/send', $this->form(['email' => 'nope']))->status);
        $this->assertSame(422, $c->postWithToken('/contact/send', $this->form(['name' => '']))->status);
        $this->assertSame(422, $c->postWithToken('/contact/send', $this->form(['message' => '   ']))->status);
        $this->assertSame(422, $c->postWithToken('/contact/send', $this->form(['message' => str_repeat('a', 5001)]))->status);
        $this->assertSame('', $this->mail());
    }

    public function test_a_blocked_word_is_refused_and_sends_nothing(): void
    {
        $this->db->query("INSERT INTO word_filter (word) VALUES ('zorbleflux')");
        \App\Features\Wordfilter\WordFilter::forget();
        $c = $this->client();
        $res = $c->postWithToken('/contact/send', $this->form(['message' => 'Hello, this has Zorbleflux in it.']));
        $this->assertSame(422, $res->status);
        $this->assertStringContainsString('Hello, this has Zorbleflux in it.', $res->body, 'the visitor keeps what they typed');
        $this->assertSame(422, $c->postWithToken('/contact/send', $this->form(['name' => 'zorbleflux']))->status);
        $this->assertSame('', $this->mail());
    }

    public function test_line_breaks_in_name_and_email_cannot_forge_headers(): void
    {
        $this->client()->postWithToken('/contact/send', $this->form(['name' => "Pat\r\nBcc: victim@example.test"]));
        $this->assertDoesNotMatchRegularExpression('/^Bcc:/mi', $this->mail());
        $this->assertSame(422, $this->client()->postWithToken('/contact/send', $this->form(['email' => "pat@example.test\r\nBcc: x@example.test"]))->status);
    }

    public function test_cross_site_post_without_token_is_refused(): void
    {
        $res = $this->client()->post('/contact/send', $this->form(), ['sec-fetch-site' => 'cross-site']);
        $this->assertSame(403, $res->status);
        $this->assertSame('', $this->mail());
    }

    public function test_the_feature_flag_turns_it_off(): void
    {
        \App\Features::toggle('contact', false);
        $c = $this->client();
        $this->assertSame(404, $c->get('/contact')->status);
        $this->assertSame(404, $c->postWithToken('/contact/send', $this->form())->status);
        $this->assertSame('', $this->mail());
    }

    public function test_a_mail_dropped_by_the_daily_cap_is_not_reported_as_sent(): void
    {
        $res = $this->client(['mail_daily_cap' => 10])->postWithToken('/contact/send', $this->form());
        $this->assertSame(502, $res->status);
        $this->assertSame('', $this->mail());
    }

    public function test_no_admin_means_a_clear_refusal_not_a_silent_loss(): void
    {
        $this->db->query("UPDATE users SET role = 'member', is_admin = 0");
        $this->assertSame(503, $this->client()->postWithToken('/contact/send', $this->form())->status);
    }

    /** Task B6: the contact form's content exists nowhere else, so a
     *  sending-limit refusal writes one null-actor activity row (the topic
     *  in the detail, never the address) and the page claims no success. */
    public function test_a_refused_contact_form_mail_writes_one_activity_row(): void
    {
        $res = $this->client(['mail_daily_cap' => 10])->postWithToken('/contact/send', $this->form()); // usable 0
        $this->assertSame(502, $res->status);
        $this->assertStringContainsString(\App\Lang::t('contact.err_mail'), $res->body, 'the page does not claim the mail was sent');
        $rows = $this->db->all("SELECT actor_id, action, detail FROM activity_log WHERE action = 'contact.refused'");
        $this->assertCount(1, $rows, 'one row per refusal');
        $this->assertNull($rows[0]['actor_id']);
        $this->assertStringContainsString('contact form', $rows[0]['detail'], 'the topic is named');
        $this->assertStringNotContainsString('pat@example.test', $rows[0]['detail'], 'the address never rides the log');
        $this->assertSame('', $this->mail());
    }

    public function test_a_delivered_contact_form_writes_no_refusal_row(): void
    {
        $this->client()->postWithToken('/contact/send', $this->form());
        $this->assertSame(0, (int) $this->db->one("SELECT COUNT(*) c FROM activity_log WHERE action = 'contact.refused'")['c']);
    }

    /** Turn the Turnstile check on with the given keys and count the outside calls. */
    private function turnstileOn(?string $answer, int &$calls, array &$sent = []): array
    {
        \App\Features::init($this->db, []);
        \App\Settings::put('turnstile_site_key', '1x00000000000000000000AA');
        \App\Settings::put('turnstile_secret', '1x0000000000000000000000000000000AA');
        return ['turnstile_transport' => function (string $url, string $body) use ($answer, &$calls, &$sent): ?string {
            $calls++;
            parse_str($body, $sent);
            return $answer;
        }];
    }

    public function test_with_no_turnstile_keys_the_form_loads_nothing_from_outside(): void
    {
        $body = $this->client()->get('/contact')->body;
        $this->assertStringNotContainsString('challenges.cloudflare.com', $body);
        $this->assertStringNotContainsString('cf-turnstile', $body);
        $calls = 0;
        $res = $this->client(['turnstile_transport' => function () use (&$calls) { $calls++; return null; }])
            ->postWithToken('/contact/send', $this->form());
        $this->assertSame(302, $res->status, 'off means no check at all');
        $this->assertSame(0, $calls);
    }

    public function test_with_keys_the_form_carries_the_widget_and_a_noscript_note(): void
    {
        $calls = 0;
        $body = $this->client($this->turnstileOn('{"success":true}', $calls))->get('/contact')->body;
        $this->assertStringContainsString('<div class="cf-turnstile" data-sitekey="1x00000000000000000000AA"></div>', $body);
        $this->assertStringContainsString('<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>', $body);
        $this->assertStringContainsString(\App\Lang::t('contact.noscript'), $body);
        $this->assertStringNotContainsString('1x0000000000000000000000000000000AA', $body, 'the secret never reaches the page');
    }

    public function test_a_passed_check_sends_and_hands_cloudflare_the_token_and_ip(): void
    {
        $calls = 0;
        $sent = [];
        $res = $this->client($this->turnstileOn('{"success":true}', $calls, $sent))
            ->postWithToken('/contact/send', $this->form(['cf-turnstile-response' => 'XXXX.DUMMY.TOKEN.XXXX']));
        $this->assertSame(302, $res->status, $res->body);
        $this->assertSame(1, $calls, 'a token is single use: one call');
        $this->assertSame('XXXX.DUMMY.TOKEN.XXXX', $sent['response'] ?? '');
        $this->assertSame('1x0000000000000000000000000000000AA', $sent['secret'] ?? '');
        $this->assertArrayHasKey('remoteip', $sent);
        $this->assertStringContainsString('Pat Reader', $this->mail());
    }

    public function test_a_missing_token_is_refused_without_an_outside_call_or_a_throttle_slot(): void
    {
        $calls = 0;
        $res = $this->client($this->turnstileOn('{"success":true}', $calls))->postWithToken('/contact/send', $this->form());
        $this->assertSame(422, $res->status);
        $this->assertStringContainsString('a question about the archive', $res->body, 'the visitor keeps what they typed');
        $this->assertSame(0, $calls);
        $this->assertSame(0, (int) $this->db->one("SELECT COUNT(*) c FROM login_attempts WHERE kind = 'contact'")['c']);
        $this->assertSame('', $this->mail());
    }

    public function test_an_oversized_token_is_refused_without_an_outside_call_or_a_throttle_slot(): void
    {
        $calls = 0;
        $res = $this->client($this->turnstileOn('{"success":true}', $calls))
            ->postWithToken('/contact/send', $this->form(['cf-turnstile-response' => str_repeat('a', 2049)]));
        $this->assertSame(422, $res->status);
        $this->assertSame(0, $calls);
        $this->assertSame(0, (int) $this->db->one("SELECT COUNT(*) c FROM login_attempts WHERE kind = 'contact'")['c']);
    }

    public function test_the_honeypot_makes_no_outside_call(): void
    {
        $calls = 0;
        $this->client($this->turnstileOn('{"success":true}', $calls))
            ->postWithToken('/contact/send', $this->form(['website' => 'http://spam.example', 'cf-turnstile-response' => 'tok']));
        $this->assertSame(0, $calls);
    }

    public function test_a_rejected_token_is_refused_and_sends_nothing(): void
    {
        $calls = 0;
        $res = $this->client($this->turnstileOn('{"success":false,"error-codes":["invalid-input-response"]}', $calls))
            ->postWithToken('/contact/send', $this->form(['cf-turnstile-response' => 'bad']));
        $this->assertSame(422, $res->status);
        $this->assertStringContainsString(\App\Lang::t('contact.err_check'), $res->body);
        $this->assertSame('', $this->mail());
        $this->assertSame(0, (int) $this->db->one("SELECT COUNT(*) c FROM activity_log WHERE action = 'contact.turnstile'")['c']);
    }

    public function test_cloudflare_unreachable_fails_closed_with_its_own_message(): void
    {
        $calls = 0;
        foreach ([null, 'not json', '{"success":false,"error-codes":["internal-error"]}'] as $answer) {
            $res = $this->client($this->turnstileOn($answer, $calls))
                ->postWithToken('/contact/send', $this->form(['cf-turnstile-response' => 'tok', 'message' => 'Try ' . $calls]));
            $this->assertSame(503, $res->status, var_export($answer, true));
            $this->assertStringContainsString(\App\Lang::t('contact.err_check_down'), $res->body);
        }
        $this->assertSame('', $this->mail());
        $this->assertSame(1, (int) $this->db->one("SELECT COUNT(*) c FROM activity_log WHERE action = 'contact.turnstile' AND detail LIKE '%could not be reached%'")['c'],
            'a host that cannot reach Cloudflare is not a silent failure, and three failures write one line, not three');
    }

    public function test_a_rejected_secret_key_tells_the_owner_in_the_activity_log(): void
    {
        $calls = 0;
        $res = $this->client($this->turnstileOn('{"success":false,"error-codes":["invalid-input-secret"]}', $calls))
            ->postWithToken('/contact/send', $this->form(['cf-turnstile-response' => 'tok']));
        $this->assertSame(503, $res->status);
        $rows = $this->db->all("SELECT detail FROM activity_log WHERE action = 'contact.turnstile'");
        $this->assertCount(1, $rows);
        $this->assertStringNotContainsString('1x0000000000000000000000000000000AA', $rows[0]['detail'], 'the secret never rides the log');
    }

    public function test_a_flood_of_junk_tokens_buys_at_most_three_outside_calls(): void
    {
        $calls = 0;
        $c = $this->client($this->turnstileOn('{"success":false,"error-codes":["invalid-input-response"]}', $calls));
        for ($i = 0; $i < 6; $i++) $c->postWithToken('/contact/send', $this->form(['cf-turnstile-response' => 'junk' . $i]));
        $this->assertSame(3, $calls);
    }
}
