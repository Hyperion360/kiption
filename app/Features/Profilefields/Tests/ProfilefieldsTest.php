<?php // app/Features/Profilefields/Tests/ProfilefieldsTest.php
namespace App\Features\Profilefields\Tests;
use PHPUnit\Framework\Attributes\Medium;
use Kip\App;
use Kip\Database;
use Kip\Migrations\Migrator;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/** Owner-defined author profile fields: the admin screen, the member form, the profile page. */
#[Medium]
final class ProfilefieldsTest extends TestCase
{
    private string $path = '';
    private Database $db;
    private int $adminId = 0;
    private int $memberId = 0;

    protected function setUp(): void
    {
        $this->path = \App\Tests\Support\SchemaTemplate::seededPath('kiption-pf-');
        $this->db = new Database('sqlite:' . $this->path);
        (new Migrator($this->db, \App\Tests\Support\AppLayout::migrations()))->migrate();
        $this->adminId = (int) $this->db->one("SELECT id FROM users WHERE penname = 'betafriend'")['id'];
        \App\Adminness::setRole($this->db, $this->adminId, 'admin');
        $this->memberId = (int) $this->db->one("SELECT id FROM users WHERE penname = 'Demo Author'")['id'];
    }

    protected function tearDown(): void
    {
        @unlink($this->path); @unlink($this->path . '-wal'); @unlink($this->path . '-shm');
        if (is_dir($this->cacheDir())) exec('rm -rf ' . escapeshellarg($this->cacheDir()));
    }

    private function cacheDir(): string
    {
        return sys_get_temp_dir() . '/kiption-pf-cache-' . md5($this->path);
    }

    private function client(?int $as = null): TestClient
    {
        $c = new TestClient(new App([
            'app_dir' => dirname(__DIR__, 4) . '/app',
            'env' => 'prod',
            'views' => dirname(__DIR__, 4) . '/app/views',
            'db' => ['dsn' => 'sqlite:' . $this->path],
            'log_db' => ['dsn' => 'sqlite::memory:'],
            'mail' => ['transport' => 'log', 'log_path' => sys_get_temp_dir() . '/kiption-pf-mail.log', 'from' => 'noreply@localhost'],
            'uploads' => ['dir' => sys_get_temp_dir() . '/kiption-pf-upl'],
            'site_name' => 'Kiption', 'base_url' => 'https://archive.example',
            // a throwaway static cache: purges never touch the real public/cache
            'static_cache' => ['enabled' => true, 'dir' => $this->cacheDir()],
        ]));
        return $as === null ? $c : $c->actingAs($as);
    }

    private function admin(): TestClient { return $this->client($this->adminId); }
    private function member(): TestClient { return $this->client($this->memberId); }

    private function addField(string $label, string $type): int
    {
        $this->assertSame(302, $this->admin()->postWithToken('/profilefields/add', ['label' => $label, 'type' => $type])->status);
        return (int) $this->db->one('SELECT id FROM profile_fields WHERE label = ?', [$label])['id'];
    }

    private function labels(): array
    {
        return array_column($this->db->all('SELECT label FROM profile_fields ORDER BY position, id'), 'label');
    }

    private function profile(): string
    {
        return $this->client()->get('/user/view/demo-author')->body;
    }

    public function test_admin_adds_renames_and_lists_fields(): void
    {
        $id = $this->addField('Website', 'url');
        $this->assertStringContainsString('Website', $this->admin()->get('/profilefields')->body);
        $this->assertSame(302, $this->admin()->postWithToken('/profilefields/rename/' . $id, ['label' => 'My site'])->status);
        $this->assertSame(['My site'], $this->labels());
    }

    public function test_the_screen_is_admin_only_and_writes_need_a_token(): void
    {
        $this->assertSame(403, $this->client()->get('/profilefields')->status, 'guest');
        $this->assertSame(403, $this->member()->get('/profilefields')->status, 'member');
        $this->assertSame(403, $this->member()->postWithToken('/profilefields/add', ['label' => 'X', 'type' => 'text'])->status);
        $this->assertSame([], $this->labels());
        $res = $this->admin()->post('/profilefields/add', ['label' => 'X', 'type' => 'text'], ['sec-fetch-site' => 'cross-site']);
        $this->assertSame(403, $res->status);
        $this->assertSame([], $this->labels());
    }

    public function test_bad_labels_and_types_are_refused(): void
    {
        $this->assertSame(422, $this->admin()->postWithToken('/profilefields/add', ['label' => '  ', 'type' => 'text'])->status);
        $this->assertSame(422, $this->admin()->postWithToken('/profilefields/add', ['label' => 'Ok', 'type' => 'html'])->status);
        $this->assertSame([], $this->labels());
    }

    public function test_reordering_moves_a_field_and_the_ends_stay_put(): void
    {
        $a = $this->addField('A', 'text');
        $b = $this->addField('B', 'text');
        $c = $this->addField('C', 'text');
        $this->admin()->postWithToken('/profilefields/move/' . $c, ['dir' => 'up']);
        $this->assertSame(['A', 'C', 'B'], $this->labels());
        $this->admin()->postWithToken('/profilefields/move/' . $a, ['dir' => 'up']);
        $this->assertSame(['A', 'C', 'B'], $this->labels(), 'first stays first');
        $this->admin()->postWithToken('/profilefields/move/' . $a, ['dir' => 'down']);
        $this->assertSame(['C', 'A', 'B'], $this->labels());
        $this->assertSame(422, $this->admin()->postWithToken('/profilefields/move/' . $b, ['dir' => 'sideways'])->status);
    }

    public function test_delete_asks_first_then_removes_the_field_and_its_answers(): void
    {
        $id = $this->addField('Pronouns', 'text');
        $this->member()->postWithToken('/account/fields', ['field' => [$id => 'she/her']]);
        $this->assertStringContainsString('she/her', $this->profile());
        $confirm = $this->admin()->get('/profilefields/delete/' . $id);
        $this->assertSame(200, $confirm->status);
        $this->assertStringContainsString('action="/profilefields/destroy/' . $id . '"', $confirm->body);
        $this->assertNotNull($this->db->one('SELECT 1 AS x FROM profile_fields WHERE id = ?', [$id]), 'opening the page deletes nothing');
        $this->assertSame(403, $this->member()->postWithToken('/profilefields/destroy/' . $id)->status);
        $this->assertSame(302, $this->admin()->postWithToken('/profilefields/destroy/' . $id)->status);
        $this->assertNull($this->db->one('SELECT 1 AS x FROM profile_fields WHERE id = ?', [$id]));
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) c FROM profile_field_values')['c']);
        $this->assertStringNotContainsString('she/her', $this->profile());
        $this->assertSame(404, $this->admin()->get('/profilefields/delete/9999')->status);
    }

    public function test_a_member_fills_fields_and_they_show_on_the_profile(): void
    {
        $t = $this->addField('Pronouns', 'text');
        $u = $this->addField('Website', 'url');
        $y = $this->addField('Open to requests', 'yesno');
        $page = $this->member()->get('/account/settings')->body;
        foreach (['Pronouns', 'Website', 'Open to requests'] as $label) $this->assertStringContainsString($label, $page);
        $res = $this->member()->postWithToken('/account/fields', ['field' => [$t => 'she/her', $u => 'https://example.test/me', $y => '1']]);
        $this->assertSame(302, $res->status, $res->body);
        $profile = $this->profile();
        $this->assertStringContainsString('she/her', $profile);
        $this->assertStringContainsString('<a href="https://example.test/me" rel="noopener nofollow">example.test</a>', $profile);
        $this->assertStringContainsString('Open to requests', $profile);
    }

    public function test_javascript_and_other_unsafe_links_are_rejected(): void
    {
        $u = $this->addField('Website', 'url');
        foreach (['javascript:alert(1)', 'JaVaScRiPt:alert(1)', 'data:text/html,<b>x</b>', 'ftp://example.test/x', '//example.test', 'http://', 'https://exa mple.test', "https://example.test/\"onmouseover=\"x"] as $bad) {
            $res = $this->member()->postWithToken('/account/fields', ['field' => [$u => $bad]]);
            $this->assertSame(422, $res->status, $bad);
            $this->assertStringContainsString('must start with http', $res->body);
        }
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) c FROM profile_field_values')['c']);
    }

    public function test_an_unsafe_link_that_got_in_another_way_is_not_rendered_as_a_link(): void
    {
        $u = $this->addField('Website', 'url');
        $this->db->query('INSERT INTO profile_field_values (user_id, field_id, value) VALUES (?, ?, ?)', [$this->memberId, $u, 'javascript:alert(1)']);
        $profile = $this->profile();
        $this->assertStringNotContainsString('javascript:', $profile);
    }

    public function test_text_values_are_escaped_and_one_bad_value_saves_nothing(): void
    {
        $t = $this->addField('Pronouns', 'text');
        $u = $this->addField('Website', 'url');
        $this->member()->postWithToken('/account/fields', ['field' => [$t => '<script>alert(1)</script>']]);
        $profile = $this->profile();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $profile);
        $this->assertStringContainsString('&lt;script&gt;', $profile);
        $res = $this->member()->postWithToken('/account/fields', ['field' => [$t => 'changed', $u => 'javascript:x']]);
        $this->assertSame(422, $res->status);
        $this->assertStringNotContainsString('changed</', $this->profile(), 'a refused form saved none of it');
    }

    public function test_clearing_a_value_removes_it_and_an_unchecked_box_turns_it_off(): void
    {
        $t = $this->addField('Pronouns', 'text');
        $y = $this->addField('Open to requests', 'yesno');
        $this->member()->postWithToken('/account/fields', ['field' => [$t => 'she/her', $y => '1']]);
        $this->member()->postWithToken('/account/fields', ['field' => [$t => '', $y => '0']]);
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) c FROM profile_field_values')['c']);
        $this->assertStringNotContainsString('Open to requests', $this->profile());
    }

    public function test_account_fields_needs_login_and_a_token(): void
    {
        $t = $this->addField('Pronouns', 'text');
        $this->assertSame(302, $this->client()->postWithToken('/account/fields', ['field' => [$t => 'x']])->status);
        $this->assertSame(403, $this->member()->post('/account/fields', ['field' => [$t => 'x']])->status);
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) c FROM profile_field_values')['c']);
    }

    public function test_an_unknown_field_id_in_the_form_is_ignored(): void
    {
        $t = $this->addField('Pronouns', 'text');
        $this->member()->postWithToken('/account/fields', ['field' => [$t => 'ok', 9999 => 'ghost']]);
        $this->assertSame(1, (int) $this->db->one('SELECT COUNT(*) c FROM profile_field_values')['c']);
    }

    public function test_rename_move_and_destroy_refuse_a_cross_site_post_and_change_nothing(): void
    {
        $a = $this->addField('A', 'text');
        $b = $this->addField('B', 'text');
        $cross = ['sec-fetch-site' => 'cross-site'];
        $this->assertSame(403, $this->admin()->post('/profilefields/rename/' . $a, ['label' => 'Hacked'], $cross)->status);
        $this->assertSame(403, $this->admin()->post('/profilefields/move/' . $b, ['dir' => 'up'], $cross)->status);
        $this->assertSame(403, $this->admin()->post('/profilefields/destroy/' . $a, [], $cross)->status);
        $this->assertSame(403, $this->admin()->post('/profilefields/destroy/' . $a)->status, 'no token and no fetch headers');
        $this->assertSame(['A', 'B'], $this->labels());
    }

    public function test_a_member_cannot_rename_or_move_a_field(): void
    {
        $a = $this->addField('A', 'text');
        $b = $this->addField('B', 'text');
        $this->assertSame(403, $this->member()->postWithToken('/profilefields/rename/' . $a, ['label' => 'Mine'])->status);
        $this->assertSame(403, $this->member()->postWithToken('/profilefields/move/' . $b, ['dir' => 'up'])->status);
        $this->assertSame(403, $this->member()->get('/profilefields/delete/' . $a)->status);
        $this->assertSame(['A', 'B'], $this->labels());
    }

    public function test_renaming_or_moving_a_field_that_does_not_exist_is_refused(): void
    {
        $this->assertSame(422, $this->admin()->postWithToken('/profilefields/rename/9999', ['label' => 'Ghost'])->status);
        $this->assertSame(422, $this->admin()->postWithToken('/profilefields/move/9999', ['dir' => 'up'])->status);
        $this->assertSame(422, $this->admin()->postWithToken('/profilefields/destroy/9999')->status);
    }

    public function test_renaming_to_a_blank_label_keeps_the_old_one(): void
    {
        $id = $this->addField('Pronouns', 'text');
        $this->assertSame(422, $this->admin()->postWithToken('/profilefields/rename/' . $id, ['label' => " \t "])->status);
        $this->assertSame(['Pronouns'], $this->labels());
    }

    public function test_the_twenty_first_field_is_refused(): void
    {
        for ($n = 1; $n <= \App\ProfileFields::MAX_FIELDS; $n++) $this->addField('Field ' . $n, 'text');
        $this->assertSame(422, $this->admin()->postWithToken('/profilefields/add', ['label' => 'One too many', 'type' => 'text'])->status);
        $this->assertCount(\App\ProfileFields::MAX_FIELDS, $this->labels());
    }

    public function test_long_labels_and_text_answers_are_cut_to_their_limits(): void
    {
        $this->admin()->postWithToken('/profilefields/add', ['label' => str_repeat('L', 100), 'type' => 'text']);
        $id = (int) $this->db->one('SELECT id FROM profile_fields')['id'];
        $this->assertSame(\App\ProfileFields::MAX_LABEL, mb_strlen($this->labels()[0]));
        $res = $this->member()->postWithToken('/account/fields', ['field' => [$id => str_repeat('é', 300)]]);
        $this->assertSame(302, $res->status, $res->body);
        $stored = (string) $this->db->one('SELECT value FROM profile_field_values WHERE field_id = ?', [$id])['value'];
        $this->assertSame(\App\ProfileFields::MAX_TEXT, mb_strlen($stored));
    }

    public function test_a_filtered_word_in_an_answer_is_refused_without_echoing_it(): void
    {
        $this->db->query("INSERT OR IGNORE INTO word_filter (word) VALUES ('casino')");
        $id = $this->addField('Pronouns', 'text');
        $r = $this->member()->postWithToken('/account/fields', ['field' => [$id => 'casino nights']]);
        $this->assertSame(422, $r->status);
        $this->assertStringNotContainsString('casino nights', $this->profile(), 'nothing was saved');
        $this->assertNull($this->db->one('SELECT 1 AS x FROM profile_field_values WHERE field_id = ?', [$id]));
    }

    // Staff-only fields.

    private function addStaffField(string $label, string $type): int
    {
        $this->assertSame(302, $this->admin()->postWithToken('/profilefields/add', ['label' => $label, 'type' => $type, 'staff_only' => '1'])->status);
        return (int) $this->db->one('SELECT id FROM profile_fields WHERE label = ?', [$label])['id'];
    }

    private function fields(): \App\ProfileFields
    {
        return new \App\ProfileFields($this->db);
    }

    private function value(int $field, ?int $user = null): ?string
    {
        $r = $this->db->one('SELECT value FROM profile_field_values WHERE user_id = ? AND field_id = ?', [$user ?? $this->memberId, $field]);
        return $r === null ? null : (string) $r['value'];
    }

    private function put(int $field, string $value, ?int $user = null): void
    {
        $this->db->query('INSERT INTO profile_field_values (user_id, field_id, value) VALUES (?, ?, ?)', [$user ?? $this->memberId, $field, $value]);
    }

    private function isStaffOnly(int $field): int
    {
        return (int) $this->db->one('SELECT staff_only FROM profile_fields WHERE id = ?', [$field])['staff_only'];
    }

    public function test_a_script_value_with_a_bad_byte_is_not_treated_as_empty(): void
    {
        $f = $this->addStaffField('Role', 'text');
        $this->assertNull($this->fields()->set($this->memberId, $f, 'Editor'));
        $this->assertNull($this->fields()->set($this->memberId, $f, "Jos\xE9"));
        $this->assertSame('Jos?', $this->value($f));
    }

    public function test_the_staff_only_option_is_off_by_default_and_the_admin_turns_it_on_and_off(): void
    {
        $id = $this->addField('Website', 'url');
        $this->assertSame(0, $this->isStaffOnly($id));
        $this->assertSame(1, $this->isStaffOnly($this->addStaffField('Bibliography', 'url')));
        $this->assertStringContainsString('name="staff_only"', $this->admin()->get('/profilefields')->body);
        $this->assertSame(302, $this->admin()->postWithToken('/profilefields/staff/' . $id, ['staff_only' => '1'])->status);
        $this->assertSame(1, $this->isStaffOnly($id));
        $this->assertSame(302, $this->admin()->postWithToken('/profilefields/staff/' . $id, ['staff_only' => '0'])->status);
        $this->assertSame(0, $this->isStaffOnly($id));
        $this->assertSame(422, $this->admin()->postWithToken('/profilefields/staff/9999', ['staff_only' => '1'])->status);
    }

    public function test_the_migration_leaves_fields_on_an_existing_database_member_editable(): void
    {
        $migration = require dirname(__DIR__, 4) . '/app/migrations/091_profile_field_staff_only.php';
        $migration->down($this->db);
        $this->db->query("INSERT INTO profile_fields (label, type, position) VALUES ('Older Field', 'text', 1)");
        $older = (int) $this->db->lastInsertId();
        $this->put($older, 'kept');
        $migration->up($this->db);
        $this->assertSame(['value' => 'kept', 'staff_set' => 0], $this->db->one('SELECT value, staff_set FROM profile_field_values WHERE field_id = ?', [$older]));
        $this->assertSame(0, (int) $this->db->one("SELECT staff_only FROM profile_fields WHERE label = 'Older Field'")['staff_only']);
    }

    public function test_a_member_save_keeps_a_staff_set_value(): void
    {
        $s = $this->addStaffField('Bibliography', 'url');
        $t = $this->addField('Pronouns', 'text');
        $this->put($s, 'https://example.test/bib');
        $this->assertSame(302, $this->member()->postWithToken('/account/fields', ['field' => [$t => 'they']])->status);
        $this->assertSame('https://example.test/bib', $this->value($s));
        $this->assertSame('they', $this->value($t));
    }

    public function test_a_forged_value_for_a_staff_field_is_ignored(): void
    {
        $s = $this->addStaffField('Bibliography', 'url');
        $y = $this->addStaffField('Verified', 'yesno');
        $this->assertSame(302, $this->member()->postWithToken('/account/fields', ['field' => [$s => 'https://forged.test/', $y => '1']])->status);
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) c FROM profile_field_values')['c'], 'no row is created');
        $this->put($s, 'https://example.test/bib');
        $this->member()->postWithToken('/account/fields', ['field' => [$s => 'https://forged.test/']]);
        $this->assertSame('https://example.test/bib', $this->value($s), 'an existing value is not changed');
        $this->member()->postWithToken('/account/fields', ['field' => [$s => '']]);
        $this->assertSame('https://example.test/bib', $this->value($s), 'nor cleared');
    }

    public function test_a_staff_field_is_absent_from_the_member_form_and_present_for_staff(): void
    {
        $s = $this->addStaffField('Bibliography', 'url');
        $t = $this->addField('Pronouns', 'text');
        $settings = $this->member()->get('/account/settings')->body;
        $this->assertStringContainsString('name="field[' . $t . ']"', $settings);
        $this->assertStringNotContainsString('name="field[' . $s . ']"', $settings);
        $this->assertStringNotContainsString('Bibliography', $settings);
        $staff = $this->admin()->get('/adminmembers/fields/' . $this->memberId);
        $this->assertSame(200, $staff->status);
        $this->assertStringContainsString('name="field[' . $s . ']"', $staff->body);
        $this->assertStringNotContainsString('name="field[' . $t . ']"', $staff->body);
    }

    public function test_staff_set_and_clear_a_value_without_touching_the_members_answers(): void
    {
        $s = $this->addStaffField('Bibliography', 'url');
        $y = $this->addStaffField('Verified', 'yesno');
        $t = $this->addField('Pronouns', 'text');
        $this->put($t, 'they');
        $url = '/adminmembers/setfields/' . $this->memberId;
        $this->assertSame(302, $this->admin()->postWithToken($url, ['field' => [$s => 'https://example.test/bib', $y => '1', $t => 'forged']])->status);
        $this->assertSame(['https://example.test/bib', '1', 'they'], [$this->value($s), $this->value($y), $this->value($t)]);
        $this->assertNotNull($this->db->one("SELECT 1 AS x FROM activity_log WHERE action = 'members.fields' AND actor_id = ?", [$this->adminId]));
        $this->assertSame(302, $this->admin()->postWithToken($url, ['field' => [$s => '', $y => '0']])->status);
        $this->assertSame([null, null, 'they'], [$this->value($s), $this->value($y), $this->value($t)]);
    }

    public function test_the_staff_form_refuses_an_unsafe_link_and_saves_nothing(): void
    {
        $s = $this->addStaffField('Bibliography', 'url');
        $y = $this->addStaffField('Verified', 'yesno');
        $res = $this->admin()->postWithToken('/adminmembers/setfields/' . $this->memberId, ['field' => [$s => 'javascript:alert(1)', $y => '1']]);
        $this->assertSame(422, $res->status);
        $this->assertStringContainsString('must start with http', $res->body);
        $this->assertSame([null, null], [$this->value($s), $this->value($y)]);
    }

    public function test_only_an_admin_can_set_a_staff_field(): void
    {
        $s = $this->addStaffField('Bibliography', 'url');
        $this->put($s, 'https://example.test/bib');
        $this->db->query("INSERT INTO users (email, password_hash, penname, profile_slug, approved_at, email_verified_at) VALUES ('mod@example.test', '!', 'Mod', 'mod', datetime('now'), datetime('now'))");
        $mod = (int) $this->db->lastInsertId();
        \App\Adminness::setRole($this->db, $mod, 'moderator');
        $forged = ['field' => [$s => 'https://forged.test/']];
        foreach (['guest' => null, 'member' => $this->memberId, 'moderator' => $mod] as $who => $as) {
            $get = $this->client($as)->get('/adminmembers/fields/' . $this->memberId);
            $post = $this->client($as)->postWithToken('/adminmembers/setfields/' . $this->memberId, $forged);
            $flag = $this->client($as)->postWithToken('/profilefields/staff/' . $s, ['staff_only' => '0']);
            foreach ([$get, $post, $flag] as $res) $this->assertContains($res->status, $as === null ? [302, 403] : [403], $who);
            $this->assertSame('https://example.test/bib', $this->value($s), $who);
            $this->assertSame(1, $this->isStaffOnly($s), $who);
        }
        $this->assertSame(403, $this->admin()->post('/adminmembers/setfields/' . $this->memberId, $forged, ['sec-fetch-site' => 'cross-site'])->status);
        $this->assertSame('https://example.test/bib', $this->value($s));
    }

    public function test_the_staff_page_refuses_missing_and_deleted_accounts(): void
    {
        $s = $this->addStaffField('Bibliography', 'url');
        $this->assertSame(404, $this->admin()->get('/adminmembers/fields/9999')->status);
        $this->assertSame(404, $this->admin()->postWithToken('/adminmembers/setfields/9999', ['field' => [$s => '']])->status);
        $this->db->query("UPDATE users SET email = ? WHERE id = ?", ['deleted-x' . \App\AccountSecurity::DELETED_EMAIL_SUFFIX, $this->memberId]);
        $this->assertSame(422, $this->admin()->postWithToken('/adminmembers/setfields/' . $this->memberId, ['field' => [$s => 'https://example.test/']])->status);
        $this->assertNull($this->value($s));
    }

    public function test_the_member_list_offers_the_staff_page_only_when_there_is_a_staff_field(): void
    {
        $this->addField('Pronouns', 'text');
        $menu = fn (string $q): string => preg_match('#<details class="member-menu">.*?</details>#s', $this->admin()->get('/adminmembers', ['q' => $q])->body, $m) === 1 ? $m[0] : '';
        $this->assertStringNotContainsString('/adminmembers/fields/', $menu('Demo Author'));
        $this->assertSame('', $menu('betafriend'), 'no staff field: your own row has no menu');
        $this->addStaffField('Bibliography', 'url');
        $this->assertStringContainsString('href="/adminmembers/fields/' . $this->memberId . '"', $menu('Demo Author'));
        $own = $menu('betafriend');
        $this->assertStringContainsString('href="/adminmembers/fields/' . $this->adminId . '"', $own);
        $this->assertStringNotContainsString('/adminmembers/lock/', $own);
        $this->assertStringNotContainsString('/adminmembers/remove/', $own);
    }

    public function test_the_single_field_setter_leaves_the_others_alone_and_clears(): void
    {
        $s = $this->addStaffField('Bibliography', 'url');
        $y = $this->addStaffField('Verified', 'yesno');
        $t = $this->addField('Pronouns', 'text');
        $this->put($t, 'they');
        $this->put($y, '1');
        $this->assertNull($this->fields()->set($this->memberId, $s, ' https://example.test/bib '));
        $this->assertSame(['https://example.test/bib', '1', 'they'], [$this->value($s), $this->value($y), $this->value($t)]);
        $this->assertNull($this->fields()->set($this->memberId, $s, 'https://example.test/two'));
        $this->assertSame('https://example.test/two', $this->value($s));
        $this->assertNull($this->fields()->set($this->memberId, $s, ''));
        $this->assertSame([null, '1', 'they'], [$this->value($s), $this->value($y), $this->value($t)]);
        foreach (['', '0'] as $off) {
            $this->assertNull($this->fields()->set($this->memberId, $y, '1'));
            $this->assertNull($this->fields()->set($this->memberId, $y, $off));
            $this->assertNull($this->value($y));
        }
    }

    public function test_the_single_field_setter_validates_like_the_form(): void
    {
        $s = $this->addStaffField('Bibliography', 'url');
        $t = $this->addField('Pronouns', 'text');
        $this->put($s, 'https://example.test/bib');
        $this->assertSame('profilefields.err_url', $this->fields()->set($this->memberId, $s, 'javascript:alert(1)'));
        $this->assertSame('https://example.test/bib', $this->value($s));
        $this->assertNull($this->fields()->set($this->memberId, $t, str_repeat('é', 300)));
        $this->assertSame(\App\ProfileFields::MAX_TEXT, mb_strlen((string) $this->value($t)));
        $this->assertSame('profilefields.err_missing', $this->fields()->set($this->memberId, 9999, 'x'));
        $this->assertSame('profilefields.err_member', $this->fields()->set(9999, $t, 'x'));
        $this->db->query("UPDATE users SET email = ? WHERE id = ?", ['deleted-x' . \App\AccountSecurity::DELETED_EMAIL_SUFFIX, $this->memberId]);
        $this->assertSame('profilefields.err_member', $this->fields()->set($this->memberId, $t, 'x'));
    }

    public function test_a_web_link_shows_its_host_and_only_member_links_are_nofollow(): void
    {
        $s = $this->addStaffField('Bibliography', 'url');
        $u = $this->addField('Website', 'url');
        $this->assertNull($this->fields()->set($this->memberId, $s, 'https://WWW.Example.test/authors/demo?x=1&y=2'));
        $this->put($u, 'http://blog.www.example.org:8080/me');
        $profile = $this->profile();
        $this->assertStringContainsString('<a href="https://WWW.Example.test/authors/demo?x=1&amp;y=2" rel="noopener">example.test</a>', $profile);
        $this->assertStringContainsString('<a href="http://blog.www.example.org:8080/me" rel="noopener nofollow">blog.www.example.org</a>', $profile);
    }

    public function test_an_unsafe_staff_value_is_not_rendered_as_a_link(): void
    {
        $this->put($this->addStaffField('Bibliography', 'url'), 'javascript:alert(1)');
        $this->assertStringNotContainsString('javascript:', $this->profile());
    }

    public function test_deleting_a_member_removes_their_field_values(): void
    {
        $s = $this->addStaffField('Bibliography', 'url');
        $this->put($s, 'https://example.test/bib');
        $res = $this->admin()->postWithToken('/adminmembers/destroy/' . $this->memberId, ['stories' => 'remove']);
        $this->assertSame(302, $res->status, $res->body);
        $this->assertNull($this->value($s));
    }

    private function setStaffOnly(int $field, bool $on): void
    {
        $this->assertSame(302, $this->admin()->postWithToken('/profilefields/staff/' . $field, ['staff_only' => $on ? '1' : '0'])->status);
    }

    /** What a browser would post for the form with this action: document
     *  order, ticked boxes only, the last value winning for a repeated name. */
    private function submitted(string $html, string $action, array $untick = []): array
    {
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        $xp = new \DOMXPath($doc);
        $this->assertSame(1, $xp->query('//form[@action="' . $action . '"]')->length, $action);
        $pairs = [];
        foreach ($xp->query('//form[@action="' . $action . '"]//*[self::input or self::button][@name]') as $el) {
            $name = $el->getAttribute('name');
            if ($el->getAttribute('type') === 'checkbox' && (!$el->hasAttribute('checked') || in_array($name, $untick, true))) continue;
            $pairs[] = urlencode($name) . '=' . urlencode($el->getAttribute('value'));
        }
        parse_str(implode('&', $pairs), $post);
        unset($post['_token']); // the client adds its own
        return $post;
    }

    public function test_a_members_link_stays_nofollow_after_a_switch_until_staff_save_it(): void
    {
        $u = $this->addField('Website', 'url');
        $this->member()->postWithToken('/account/fields', ['field' => [$u => 'https://member.test/']]);
        $this->setStaffOnly($u, true);
        $this->assertStringContainsString('<a href="https://member.test/" rel="noopener nofollow">', $this->profile());
        $this->admin()->postWithToken('/adminmembers/setfields/' . $this->memberId, ['field' => [$u => 'https://member.test/']]);
        $this->assertStringContainsString('<a href="https://member.test/" rel="noopener">', $this->profile());
        $this->setStaffOnly($u, false);
        $this->assertStringContainsString('<a href="https://member.test/" rel="noopener nofollow">', $this->profile(), 'members can edit it again');
        $this->setStaffOnly($u, true);
        $this->assertStringContainsString('<a href="https://member.test/" rel="noopener">', $this->profile(), 'staff wrote it');
        $this->setStaffOnly($u, false);
        $this->member()->postWithToken('/account/fields', ['field' => [$u => 'https://other.test/']]);
        $this->setStaffOnly($u, true);
        $this->assertStringContainsString('<a href="https://other.test/" rel="noopener nofollow">', $this->profile(), 'a member rewrote it');
    }

    public function test_a_member_form_opened_before_a_field_became_editable_keeps_its_value(): void
    {
        $s = $this->addStaffField('Bibliography', 'url');
        $y = $this->addStaffField('Verified', 'yesno');
        $t = $this->addField('Pronouns', 'text');
        $this->fields()->set($this->memberId, $s, 'https://staff.test/');
        $this->fields()->set($this->memberId, $y, '1');
        $form = $this->submitted($this->member()->get('/account/settings')->body, '/account/fields');
        $this->setStaffOnly($s, false);
        $this->setStaffOnly($y, false);
        $this->assertSame(302, $this->member()->postWithToken('/account/fields', $form)->status);
        $this->assertSame(['https://staff.test/', '1'], [$this->value($s), $this->value($y)]);
        $this->assertNull($this->value($t));
    }

    public function test_a_staff_form_opened_before_a_field_became_staff_only_keeps_its_value(): void
    {
        $s = $this->addStaffField('Bibliography', 'url');
        $u = $this->addField('Website', 'url');
        $y = $this->addField('Open to requests', 'yesno');
        $this->member()->postWithToken('/account/fields', ['field' => [$u => 'https://member.test/', $y => '1']]);
        $action = '/adminmembers/setfields/' . $this->memberId;
        $form = $this->submitted($this->admin()->get('/adminmembers/fields/' . $this->memberId)->body, $action);
        $this->setStaffOnly($u, true);
        $this->setStaffOnly($y, true);
        $this->assertSame(302, $this->admin()->postWithToken($action, $form)->status);
        $this->assertSame(['https://member.test/', '1'], [$this->value($u), $this->value($y)]);
        $this->assertNull($this->value($s));
    }

    public function test_unticking_a_box_in_either_rendered_form_turns_it_off(): void
    {
        $y = $this->addField('Open to requests', 'yesno');
        $s = $this->addStaffField('Verified', 'yesno');
        foreach ([[$y, $this->memberId, '/account/settings', '/account/fields'],
                  [$s, $this->adminId, '/adminmembers/fields/' . $this->memberId, '/adminmembers/setfields/' . $this->memberId]] as [$field, $as, $page, $action]) {
            $this->assertNull($this->fields()->set($this->memberId, $field, '1'));
            $ticked = $this->submitted($this->client($as)->get($page)->body, $action);
            $this->assertSame('1', $ticked['field'][$field], $page . ' shows a ticked box');
            $this->client($as)->postWithToken($action, $ticked);
            $this->assertSame('1', $this->value($field), $page);
            $off = $this->submitted($this->client($as)->get($page)->body, $action, ['field[' . $field . ']']);
            $this->assertSame(302, $this->client($as)->postWithToken($action, $off)->status);
            $this->assertNull($this->value($field), $page);
        }
    }

    /** Run $meanwhile on a second connection just before $mine runs its first
     *  statement containing $needle: after the field list was read. */
    private function between(string $needle, callable $meanwhile): array
    {
        $mine = new Database('sqlite:' . $this->path);
        $ran = new \ArrayObject();
        \App\Tests\Support\QueryTap::on($mine, function (string $sql) use ($needle, $meanwhile, $ran): void {
            if (count($ran) > 0 || !str_contains($sql, $needle)) return;
            $ran[] = true;
            $meanwhile(new \App\ProfileFields(new Database('sqlite:' . $this->path)));
        });
        return [new \App\ProfileFields($mine), $ran];
    }

    public function test_a_member_save_does_not_overwrite_a_field_that_just_became_staff_only(): void
    {
        $u = $this->addField('Website', 'url');
        foreach (['INTO profile_field_values' => 'https://member.test/', 'DELETE FROM profile_field_values' => ''] as $needle => $typed) {
            $this->fields()->setStaffOnly($u, false);
            [$member, $ran] = $this->between($needle, function (\App\ProfileFields $other) use ($u): void {
                $other->setStaffOnly($u, true);
                $other->set($this->memberId, $u, 'https://staff.test/');
            });
            $this->assertNull($member->save($this->memberId, [$u => $typed]));
            $this->assertCount(1, $ran, $needle);
            $this->assertSame('https://staff.test/', $this->value($u), $needle);
        }
    }

    public function test_the_single_field_setter_writes_through_a_switch_and_reports_a_deleted_field(): void
    {
        $u = $this->addField('Website', 'url');
        [$script, $ran] = $this->between('INTO profile_field_values', fn (\App\ProfileFields $other) => $other->setStaffOnly($u, true));
        $this->assertNull($script->set($this->memberId, $u, 'https://script.test/'));
        $this->assertCount(1, $ran);
        $this->assertSame('https://script.test/', $this->value($u));

        [$script, $ran] = $this->between('INTO profile_field_values', fn (\App\ProfileFields $other) => $other->delete($u));
        $this->assertSame('profilefields.err_missing', $script->set($this->memberId, $u, 'https://script.test/two'));
        $this->assertCount(1, $ran);
        $this->assertNull($this->value($u));
    }

    public function test_a_link_on_a_bare_www_host_keeps_a_readable_name(): void
    {
        foreach (['https://www./' => 'www.', 'https://www.com/x' => 'www.com', 'https://WWW.example.test/' => 'example.test', 'https://www.a.io/' => 'a.io'] as $url => $name) {
            $this->assertSame($name, \App\ProfileFields::hostLabel($url), $url);
        }
    }

    public function test_the_staff_page_shows_that_members_saved_values_and_no_one_elses(): void
    {
        $s = $this->addStaffField('Bibliography', 'url');
        $y = $this->addStaffField('Verified', 'yesno');
        $this->fields()->set($this->memberId, $s, 'https://mine.test/');
        $this->fields()->set($this->adminId, $s, 'https://theirs.test/');
        $this->fields()->set($this->adminId, $y, '1');
        $page = $this->admin()->get('/adminmembers/fields/' . $this->memberId)->body;
        $form = $this->submitted($page, '/adminmembers/setfields/' . $this->memberId);
        $this->assertSame([$s => 'https://mine.test/', $y => '0'], $form['field']);
        $this->assertStringNotContainsString('theirs.test', $page);
        $theirs = $this->submitted($this->admin()->get('/adminmembers/fields/' . $this->adminId)->body, '/adminmembers/setfields/' . $this->adminId);
        $this->assertSame([$s => 'https://theirs.test/', $y => '1'], $theirs['field']);
    }

    public function test_a_refused_staff_form_keeps_what_was_typed(): void
    {
        $t = $this->addStaffField('Credit', 'text');
        $u = $this->addStaffField('Bibliography', 'url');
        $y = $this->addStaffField('Verified', 'yesno');
        $action = '/adminmembers/setfields/' . $this->memberId;
        $typed = [$t => 'typed words', $u => 'javascript:x', $y => '1'];
        $res = $this->admin()->postWithToken($action, ['field' => $typed]);
        $this->assertSame(422, $res->status);
        $this->assertSame($typed, $this->submitted($res->body, $action)['field']);
    }

    public function test_labels_values_and_names_are_escaped_on_the_staff_page_and_the_profile(): void
    {
        $label = '"><script>l</script>';
        $t = $this->addStaffField($label, 'text');
        $u = $this->addStaffField('<i>Link</i>', 'url');
        $this->db->query("UPDATE users SET penname = '<b>Name</b>' WHERE id = ?", [$this->memberId]);
        $this->fields()->set($this->memberId, $t, '"><script>v</script>');
        $page = $this->admin()->get('/adminmembers/fields/' . $this->memberId)->body;
        $this->assertStringNotContainsString('<script>l', $page);
        $this->assertStringNotContainsString('<script>v', $page);
        $this->assertStringNotContainsString('<b>Name', $page);
        $this->assertStringContainsString('&lt;script&gt;l', $page);
        $this->assertStringContainsString('&lt;script&gt;v', $page);
        $this->assertStringContainsString('&lt;b&gt;Name', $page);
        $refused = $this->admin()->postWithToken('/adminmembers/setfields/' . $this->memberId, ['field' => [$u => 'javascript:x']]);
        $this->assertSame(422, $refused->status);
        $this->assertStringNotContainsString('<i>Link', $refused->body);
        $this->assertStringContainsString('The link in "&lt;i&gt;Link&lt;/i&gt;"', $refused->body);
        $profile = $this->profile();
        $this->assertStringNotContainsString('<script>l', $profile);
        $this->assertStringContainsString('<dt>&quot;&gt;&lt;script&gt;l', $profile);
    }

    public function test_an_unsafe_stored_link_is_left_off_the_profile_altogether(): void
    {
        $this->put($this->addField('Website', 'url'), 'data:text/html,x');
        $profile = $this->profile();
        $this->assertStringNotContainsString('data:text/html', $profile);
        $this->assertStringNotContainsString('<dt>Website</dt>', $profile);
    }

    public function test_the_staff_page_is_not_found_for_a_deleted_member(): void
    {
        $this->addStaffField('Bibliography', 'url');
        $this->assertSame(200, $this->admin()->get('/adminmembers/fields/' . $this->memberId)->status);
        $this->db->query('UPDATE users SET email = ? WHERE id = ?', ['deleted-x' . \App\AccountSecurity::DELETED_EMAIL_SUFFIX, $this->memberId]);
        $this->assertSame(404, $this->admin()->get('/adminmembers/fields/' . $this->memberId)->status);
    }

    public function test_a_staff_save_and_a_switch_purge_the_cached_profile_and_are_logged_without_values(): void
    {
        $u = $this->addStaffField('Bibliography', 'url');
        $cache = new \App\StaticCache\Cache($this->cacheDir());
        $req = new \Kip\Http\Request('GET', '/user/view/demo-author', [], [], []);
        $prime = function () use ($cache, $req): void {
            $cache->maybeStore($req, new \Kip\Http\Response('stale profile', 200));
            $this->assertNotNull($cache->serve($req));
        };
        $last = fn (): array => $this->db->one('SELECT action, detail FROM activity_log ORDER BY id DESC LIMIT 1');
        $prime();
        $this->assertSame(302, $this->admin()->postWithToken('/adminmembers/setfields/' . $this->memberId, ['field' => [$u => 'https://secret.test/']])->status);
        $this->assertNull($cache->serve($req), 'staff save');
        $this->assertSame(['action' => 'members.fields', 'detail' => 'member ' . $this->memberId], $last());
        $prime();
        $this->setStaffOnly($u, false);
        $this->assertNull($cache->serve($req), 'switch');
        $this->assertSame(['action' => 'profilefields.staff', 'detail' => 'field ' . $u . ' off'], $last());
    }

    public function test_the_switch_button_in_the_list_turns_off_as_well_as_on_and_names_its_field(): void
    {
        $id = $this->addField('My "Site"', 'url');
        foreach ([[1, 'Make Staff Only'], [0, 'Let Members Edit']] as [$after, $words]) {
            $page = $this->admin()->get('/profilefields')->body;
            $this->assertStringContainsString('aria-label="' . $words . ': My &quot;Site&quot;">' . $words . '</button>', $page);
            $action = '/profilefields/staff/' . $id;
            $this->assertSame(302, $this->admin()->postWithToken($action, $this->submitted($page, $action))->status);
            $this->assertSame($after, $this->isStaffOnly($id));
        }
    }
}
