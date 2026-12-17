<?php // tests/ContentPolicyBackfillTest.php
namespace App\Tests;
use PHPUnit\Framework\Attributes\Medium;
use Kip\Database;
use Kip\Migrations\Migrator;
use PHPUnit\Framework\TestCase;

/** Migration 036 backfills the content-policy page onto installs that predate
 *  the Seeder::bootstrap addition. Three contracts: a missing page is inserted
 *  with the launch clause; an operator-authored page with the same slug is
 *  never touched; down() lifts only a row the migration itself would have
 *  inserted (the clause fingerprint), never an operator's text. */
#[Medium]
final class ContentPolicyBackfillTest extends TestCase
{
    private string $path = '';
    private Database $db;
    private string $upTo036 = '';

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'kiption-cpb-') . '.sqlite';
        $this->db = new Database('sqlite:' . $this->path);
        // The schema as of 036: later migrations (077 rewrites this page) must
        // not leak into what 036 itself is tested against.
        $this->upTo036 = \App\Tests\Support\AppLayout::migrationsUpTo(36);
        (new Migrator($this->db, $this->upTo036))->migrate();
    }

    protected function tearDown(): void
    {
        @unlink($this->path); @unlink($this->path . '-wal'); @unlink($this->path . '-shm');
        \App\Tests\Support\AppLayout::removeDir($this->upTo036);
    }

    private function page(): ?array
    {
        $row = $this->db->one("SELECT title, body FROM pages WHERE slug = 'content-policy'");
        return $row === null ? null : $row;
    }

    public function test_missing_page_is_backfilled_with_the_clause(): void
    {
        $row = $this->page();
        $this->assertNotNull($row, 'the backfill inserted the policy page');
        $this->assertSame('Content policy', $row['title']);
        $this->assertStringContainsString('material written to arouse is out of scope', $row['body']);
    }

    public function test_an_operator_authored_page_survives_the_backfill(): void
    {
        // Simulate a pre-036 install whose operator already wrote the page:
        // drop the backfilled row, insert theirs, re-run 036's up().
        $this->db->query("DELETE FROM pages WHERE slug = 'content-policy'");
        $this->db->query("INSERT INTO pages (slug, title, body) VALUES ('content-policy', 'House rules', 'Be kind.')");
        (require dirname(__DIR__) . '/app/migrations/036_content_policy_page.php')->up($this->db);
        $row = $this->page();
        $this->assertSame('House rules', $row['title'], 'OR IGNORE never overwrites an operator page');
        $this->assertSame('Be kind.', $row['body']);
    }

    public function test_down_lifts_only_the_backfilled_row(): void
    {
        $migration = require dirname(__DIR__) . '/app/migrations/036_content_policy_page.php';
        $migration->down($this->db);
        $this->assertNull($this->page(), 'the backfilled row is lifted with the migration');
    }

    public function test_the_full_chain_ends_on_the_generic_policy(): void
    {
        // Migration 077 upgrades the untouched 036 text; a fresh install lands on it.
        $path = tempnam(sys_get_temp_dir(), 'kiption-cpb-full-') . '.sqlite';
        try {
            $db = new Database('sqlite:' . $path);
            (new Migrator($db, \App\Tests\Support\AppLayout::migrations()))->migrate();
            $row = $db->one("SELECT title, body FROM pages WHERE slug = 'content-policy'");
            $this->assertSame('Content policy', $row['title']);
            $this->assertStringContainsString('under 18', $row['body']);
            $this->assertStringNotContainsString('will be removed', $row['body']);
        } finally {
            @unlink($path); @unlink($path . '-wal'); @unlink($path . '-shm');
        }
    }
}
