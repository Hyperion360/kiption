<?php // app/Features/Auth/Tests/RegisterTest.php
namespace App\Features\Auth\Tests;
use PHPUnit\Framework\Attributes\Medium;
use Kip\App;
use Kip\Database;
use Kip\Migrations\Migrator;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

#[Medium]
final class RegisterTest extends TestCase
{
    private string $path = '';
    private string $mailLog = '';
    private Database $db;

    protected function setUp(): void
    {
        $this->path = \App\Tests\Support\SchemaTemplate::seededPath('kiption-reg-');
        $this->mailLog = tempnam(sys_get_temp_dir(), 'kiption-mail-') . '.log';
        $this->db = new Database('sqlite:' . $this->path);
        (new Migrator($this->db, \App\Tests\Support\AppLayout::migrations()))->migrate();
    }

    protected function tearDown(): void
    {
        @unlink($this->path); @unlink($this->path . '-wal'); @unlink($this->path . '-shm');
        @unlink($this->mailLog);
    }

    private function client(array $overrides = []): TestClient
    {
        $config = array_merge([
            'app_dir' => dirname(__DIR__, 4) . '/app',
            'env' => 'prod',
            'views' => dirname(__DIR__, 4) . '/app/views',
            'db' => ['dsn' => 'sqlite:' . $this->path],
            'log_db' => ['dsn' => 'sqlite::memory:'],
            'mail' => ['transport' => 'log', 'log_path' => $this->mailLog, 'from' => 'noreply@localhost'],
            'site_name' => 'Kiption',
            'base_url' => 'https://archive.example',
            'signup_min_seconds' => 0, // these tests post the form without loading it first
        ], $overrides);
        return new TestClient(new App($config));
    }

    private function form(array $overrides = []): array
    {
        return array_merge([
            'penname' => 'newperson', 'email' => 'n@e.test', 'password' => 'password123',
        ], $overrides);
    }

    private function verifyTokenFromMail(): string
    {
        $log = (string) file_get_contents($this->mailLog);
        $ok = preg_match_all('#/auth/verify\?t=([0-9a-f]{64})#', $log, $m);
        $this->assertGreaterThan(0, $ok, 'verification mail was written');
        return $m[1][count($m[1]) - 1]; // LAST token wins (per-test log, no stale-run contamination)
    }

    public function test_open_mode_registers_active(): void
    {
        $res = $this->client(['registration_mode' => 'open'])->post('/auth/store', $this->form());
        $this->assertSame(302, $res->status, $res->body);
        $row = $this->db->one("SELECT * FROM users WHERE email = 'n@e.test'");
        $this->assertNotNull($row['email_verified_at']);
        $this->assertNotNull($row['approved_at']);
        $this->assertSame('member', $row['role']);
        $this->assertSame(1, (int) $this->db->one("SELECT COUNT(*) c FROM user_prefs WHERE user_id = ?", [$row['id']])['c']);
    }

    public function test_locked_account_login_gate(): void
    {
        // The third gate: a locked account authenticates, is logged back out,
        // and gets the locked message (contract: locked/unverified/unapproved
        // each log out with their own message).
        $client = $this->client(['registration_mode' => 'open']);
        $client->post('/auth/store', $this->form(['email' => 'l@e.test', 'penname' => 'lockedone']));
        $this->db->query("UPDATE users SET is_locked = 1 WHERE email = 'l@e.test'");
        $login = $client->post('/auth/attempt', ['email' => 'l@e.test', 'password' => 'password123']);
        $this->assertStringContainsString('account is locked', $login->body);
        $this->assertSame(302, $client->get('/account')->status, 'gate must have logged the session back out');
    }

    public function test_verify_mode_gates_login_until_token(): void
    {
        $client = $this->client();
        $client->post('/auth/store', $this->form(['email' => 'v@e.test', 'penname' => 'verifyme']));
        $login = $client->post('/auth/attempt', ['email' => 'v@e.test', 'password' => 'password123']);
        $this->assertStringContainsString('verify your email', $login->body);

        $token = $this->verifyTokenFromMail();
        $this->assertSame(200, $client->get('/auth/verify/' . $token)->status);
        $res = $client->postWithToken('/auth/activate', ['token' => $token]);
        $this->assertSame(302, $res->status, $res->body);
        $row = $this->db->one("SELECT * FROM users WHERE email = 'v@e.test'");
        $this->assertNotNull($row['email_verified_at']);
        $login = $client->post('/auth/attempt', ['email' => 'v@e.test', 'password' => 'password123']);
        $this->assertSame(302, $login->status);
        $this->assertSame(0, (int) $this->db->one("SELECT COUNT(*) c FROM email_verifications")['c']);
    }

    public function test_expired_verification_deletes_never_activated_account(): void
    {
        $client = $this->client();
        $client->post('/auth/store', $this->form(['email' => 'g@e.test', 'penname' => 'ghost']));
        $raw = $this->verifyTokenFromMail();
        $this->db->query("UPDATE email_verifications SET expires_at = '2000-01-01T00:00:00Z' WHERE email = 'g@e.test'");
        $client->get('/auth/verify/' . $raw);
        $this->assertSame(0, (int) $this->db->one("SELECT COUNT(*) c FROM users WHERE email = 'g@e.test'")['c']);
    }

    public function test_approval_mode_gates_login(): void
    {
        $client = $this->client(['registration_mode' => 'approval']);
        $client->post('/auth/store', $this->form(['email' => 'w@e.test', 'penname' => 'waiting']));
        $login = $client->post('/auth/attempt', ['email' => 'w@e.test', 'password' => 'password123']);
        $this->assertStringContainsString('awaiting approval', $login->body);
        $this->db->query("UPDATE users SET approved_at = '2026-01-01T00:00:00Z' WHERE email = 'w@e.test'");
        $login = $client->post('/auth/attempt', ['email' => 'w@e.test', 'password' => 'password123']);
        $this->assertSame(302, $login->status);
    }

    public function test_invite_mode_requires_unused_code(): void
    {
        $client = $this->client(['registration_mode' => 'invite']);
        $res = $client->post('/auth/store', $this->form(['invite' => 'nope']));
        $this->assertStringContainsString('Invalid invite code', $res->body);
        $this->db->query("INSERT INTO invites (code, created_by) VALUES ('abc123', 1)");
        $res = $client->post('/auth/store', $this->form(['invite' => 'abc123']));
        $this->assertSame(302, $res->status, $res->body);
        $row = $this->db->one("SELECT used_by, used_at FROM invites WHERE code = 'abc123'");
        $this->assertNotNull($row['used_by']);
        $this->assertNotNull($row['used_at']);
        $res = $client->post('/auth/store', $this->form(['penname' => 'inv2', 'email' => 'i2@e.test', 'invite' => 'abc123']));
        $this->assertStringContainsString('Invalid invite code', $res->body);
    }

    public function test_penname_rules_and_collisions(): void
    {
        $client = $this->client();
        $res = $client->post('/auth/store', $this->form(['penname' => 'DeMo Author']));
        $this->assertStringContainsString('That pen name is already taken', $res->body); // NOCASE unique
        $res = $client->post('/auth/store', $this->form(['penname' => 'bad name!']));
        $this->assertStringContainsString('A pen name is 2 to 40 characters', $res->body);
        // capitals, spaces and accents are fine now
        $res = $client->post('/auth/store', $this->form(['penname' => 'Upper Case Chloé', 'email' => 'upper@e.test']));
        $this->assertSame(302, $res->status, $res->body);
        $this->assertSame('Upper Case Chloé', $this->db->one("SELECT penname FROM users WHERE email = 'upper@e.test'")['penname']);
        $res = $client->post('/auth/store', $this->form(['email' => 'demo@example.test']));
        $this->assertStringContainsString('Email is already registered', $res->body);
        // a case change is the same mailbox: sign-in links match emails case-insensitively
        $res = $client->post('/auth/store', $this->form(['email' => 'DEMO@Example.test']));
        $this->assertStringContainsString('Email is already registered', $res->body);
        $res = $client->post('/auth/store', $this->form(['password' => 'short']));
        $this->assertStringContainsString('at least 8 characters', $res->body);
    }

    public function test_register_view_is_noindexed(): void
    {
        $res = $this->client()->get('/auth/register');
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('name="robots" content="noindex, follow"', $res->body);
    }

    public function test_the_case_insensitive_email_lookup_uses_an_index(): void
    {
        $plan = implode(' ', array_column($this->db->all("EXPLAIN QUERY PLAN SELECT * FROM users WHERE lower(email) = lower(?)", ['a@b.test']), 'detail'));
        $this->assertStringContainsString('USING INDEX', $plan, $plan);
    }

    private function signsIn(string $password): bool
    {
        return $this->client()->post('/auth/attempt', ['email' => 'n@e.test', 'password' => $password])->status === 302;
    }

    public function test_opening_the_link_in_another_browser_confirms_nothing_until_a_new_password_is_chosen(): void
    {
        // Someone registers with another person's address and their own password.
        $this->client()->post('/auth/store', $this->form());
        $hash = $this->db->one("SELECT password_hash FROM users WHERE email = 'n@e.test'")['password_hash'];
        $token = $this->verifyTokenFromMail();
        $owner = $this->client();
        $page = $owner->get('/auth/verify/' . $token);
        $this->assertFalse($this->signsIn('password123'), 'the registrant cannot sign in after the owner opens the link');
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('name="password"', $page->body);
        $this->assertSame('private, no-store', $page->headers['Cache-Control']);
        $this->assertSame('no-referrer', $page->headers['Referrer-Policy']);
        foreach ([[], ['password' => 'short']] as $data) {
            $res = $owner->postWithToken('/auth/activate', ['token' => $token] + $data);
            $this->assertSame(422, $res->status, $res->body);
        }
        $row = $this->db->one("SELECT * FROM users WHERE email = 'n@e.test'");
        $this->assertNull($row['email_verified_at']);
        $this->assertSame($hash, $row['password_hash']);

        $res = $owner->postWithToken('/auth/activate', ['token' => $token, 'password' => 'owners-own-secret']);
        $this->assertSame('/', $res->headers['Location'], $res->body);
        $this->assertNotNull($this->db->one("SELECT email_verified_at FROM users WHERE email = 'n@e.test'")['email_verified_at']);
        $this->assertFalse($this->signsIn('password123'), 'the first password no longer works');
        $this->assertTrue($this->signsIn('owners-own-secret'));
        // A used link changes nothing.
        $owner->postWithToken('/auth/activate', ['token' => $token, 'password' => 'a-later-secret']);
        $this->assertFalse($this->signsIn('a-later-secret'));
    }

    public function test_the_registering_browser_confirms_with_one_button_and_no_new_password(): void
    {
        $client = $this->client();
        $client->post('/auth/store', $this->form());
        $token = $this->verifyTokenFromMail();
        $page = $client->get('/auth/verify/' . $token);
        $this->assertSame(200, $page->status);
        $this->assertStringNotContainsString('name="password"', $page->body);
        $this->assertNull($this->db->one("SELECT email_verified_at FROM users WHERE email = 'n@e.test'")['email_verified_at'], 'opening the link confirms nothing');
        $res = $client->postWithToken('/auth/activate', ['token' => $token]);
        $this->assertSame('/', $res->headers['Location'], $res->body);
        $this->assertTrue($this->signsIn('password123'));
    }

    public function test_a_browser_holding_an_older_password_for_the_account_is_not_trusted(): void
    {
        // The account id alone is not proof: ids can be reused after an expiry.
        $client = $this->client();
        $client->post('/auth/store', $this->form());
        $this->db->query('UPDATE users SET password_hash = ? WHERE email = ?', [password_hash('someone-elses', PASSWORD_DEFAULT), 'n@e.test']);
        $token = $this->verifyTokenFromMail();
        $this->assertStringContainsString('name="password"', $client->get('/auth/verify/' . $token)->body);
        $this->assertSame(422, $client->postWithToken('/auth/activate', ['token' => $token])->status);
        $this->assertNull($this->db->one("SELECT email_verified_at FROM users WHERE email = 'n@e.test'")['email_verified_at']);
    }
}
