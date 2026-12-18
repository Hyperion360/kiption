<?php // tests/LegalPagesMigrationTest.php
namespace App\Tests;

use App\Tests\Support\AppLayout;
use Kip\Database;
use Kip\Migrations\Migrator;
use PHPUnit\Framework\TestCase;

/** Migration 078 upgrades the seeded dmca and content-policy pages to generic
 *  text with operator placeholders, and only when the page still holds the
 *  exact text 036/037 seeded. */
final class LegalPagesMigrationTest extends TestCase
{
    private const ALLOWED = ['[OPERATOR NAME]', '[DESIGNATED AGENT NAME]', '[STREET ADDRESS]', '[PHONE]', '[DMCA EMAIL]', '[CONTACT EMAIL]'];

    private string $path = '';
    /** @var list<string> */
    private array $scratch = [];

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'kiption-legal-') . '.sqlite';
    }

    protected function tearDown(): void
    {
        @unlink($this->path); @unlink($this->path . '-wal'); @unlink($this->path . '-shm');
        foreach ($this->scratch as $d) AppLayout::removeDir($d);
    }

    private function m078(): object
    {
        return require dirname(__DIR__) . '/app/migrations/078_legal_pages_generic.php';
    }

    private function body(Database $db, string $slug): string
    {
        return (string) ($db->one('SELECT body FROM pages WHERE slug = ?', [$slug])['body'] ?? '');
    }

    /** The schema as of migration 077: pages hold the 036/037 text, 078 has not run. */
    private function dbBefore078(): Database
    {
        $dir = AppLayout::migrationsUpTo(77);
        $this->scratch[] = $dir;
        $db = new Database('sqlite:' . $this->path);
        (new Migrator($db, $dir))->migrate();
        return $db;
    }

    private function fullChain(): Database
    {
        $db = new Database('sqlite:' . $this->path);
        (new Migrator($db, AppLayout::migrations()))->migrate();
        return $db;
    }

    public function testUntouchedSeededPagesUpgradeToGenericText(): void
    {
        $db = $this->dbBefore078();
        $this->assertSame($this->m078()::OLD_DMCA, $this->body($db, 'dmca'));
        $this->assertSame($this->m078()::OLD_POLICY, $this->body($db, 'content-policy'));
        $this->m078()->up($db);
        $dmca = $this->body($db, 'dmca');
        $this->assertStringContainsString('17 U.S.C. 512', $dmca);
        $this->assertStringContainsString('[DESIGNATED AGENT NAME]', $dmca);
        $this->assertStringContainsString('Take It Down', $dmca);
        $this->assertStringContainsString('](/takedown)', $dmca, 'the Take It Down paragraph points to the takedown form');
        $this->assertStringContainsString('email [DMCA EMAIL] with the subject "Take It Down"', $dmca, 'the email fallback stays');
        $this->assertStringNotContainsString('OPERATOR CONTACT: [fill in', $dmca);
        $policy = $this->body($db, 'content-policy');
        $this->assertStringContainsString('under 18', $policy);
        $this->assertStringNotContainsString('will be removed', $policy);
    }

    public function testTheFullChainEndsOnTheGenericText(): void
    {
        $db = $this->fullChain();
        $this->assertStringContainsString('Take It Down', $this->body($db, 'dmca'));
        $this->assertStringContainsString('under 18', $this->body($db, 'content-policy'));
    }

    public function testAnOperatorsOwnPagesAreNeverTouched(): void
    {
        $db = $this->dbBefore078();
        $db->query("UPDATE pages SET body = 'my own dmca page' WHERE slug = 'dmca'");
        $db->query("UPDATE pages SET body = 'my own policy' WHERE slug = 'content-policy'");
        $this->m078()->up($db);
        $this->assertSame('my own dmca page', $this->body($db, 'dmca'));
        $this->assertSame('my own policy', $this->body($db, 'content-policy'));
    }

    public function testEditingOnePageStillUpgradesTheOther(): void
    {
        $db = $this->dbBefore078();
        $db->query("UPDATE pages SET body = 'my own policy' WHERE slug = 'content-policy'");
        $this->m078()->up($db);
        $this->assertSame('my own policy', $this->body($db, 'content-policy'));
        $this->assertStringContainsString('Take It Down', $this->body($db, 'dmca'));
    }

    public function testAHalfEditedDmcaPageIsNotOverwritten(): void
    {
        $db = $this->dbBefore078();
        $edited = str_replace('This archive respects copyright.', 'We respect copyright.', $this->body($db, 'dmca'));
        $this->assertNotSame($this->m078()::OLD_DMCA, $edited);
        $db->query("UPDATE pages SET body = ? WHERE slug = 'dmca'", [$edited]);
        $this->m078()->up($db);
        $this->assertSame($edited, $this->body($db, 'dmca'));
    }

    public function testRunningTwiceChangesNothingTheSecondTime(): void
    {
        $db = $this->dbBefore078();
        $this->m078()->up($db);
        $dmca = $this->body($db, 'dmca');
        $policy = $this->body($db, 'content-policy');
        $this->m078()->up($db);
        $this->assertSame($dmca, $this->body($db, 'dmca'));
        $this->assertSame($policy, $this->body($db, 'content-policy'));
    }

    public function testOldBodiesEqualWhatMigrations036And037Insert(): void
    {
        $db = $this->fullChain();
        $db->query("DELETE FROM pages WHERE slug IN ('dmca','content-policy')");
        (require dirname(__DIR__) . '/app/migrations/036_content_policy_page.php')->up($db);
        (require dirname(__DIR__) . '/app/migrations/037_dmca_page.php')->up($db);
        $this->assertSame($this->m078()::OLD_DMCA, $this->body($db, 'dmca'));
        $this->assertSame($this->m078()::OLD_POLICY, $this->body($db, 'content-policy'));
    }

    public function testDownIsANoOp(): void
    {
        $db = $this->fullChain();
        $dmca = $this->body($db, 'dmca');
        $this->m078()->down($db);
        $this->assertSame($dmca, $this->body($db, 'dmca'));
    }

    public function testRequiredPlaceholdersArePresent(): void
    {
        $db = $this->fullChain();
        $dmca = $this->body($db, 'dmca');
        foreach (['[OPERATOR NAME]', '[DESIGNATED AGENT NAME]', '[STREET ADDRESS]', '[PHONE]', '[DMCA EMAIL]'] as $token) {
            $this->assertStringContainsString($token, $dmca, "dmca lacks {$token}");
        }
        $this->assertStringContainsString('[CONTACT EMAIL]', $this->body($db, 'content-policy'));
    }

    public function testOnlyTheDocumentedPlaceholdersAppear(): void
    {
        $db = $this->fullChain();
        foreach (['dmca', 'content-policy'] as $slug) {
            // markdown links [text](url) are not placeholders
            $text = preg_replace('/\[[^\]]*\]\([^)]*\)/', '', $this->body($db, $slug));
            preg_match_all('/\[[^\]]*\]/', (string) $text, $m);
            $this->assertSame([], array_values(array_diff(array_unique($m[0]), self::ALLOWED)), "{$slug}: unknown bracketed token");
        }
    }

    public function testThePolicyCarriesAFixedDateNotADatePlaceholder(): void
    {
        $policy = $this->body($this->fullChain(), 'content-policy');
        $this->assertMatchesRegularExpression('/Last updated \d{4}-\d{2}-\d{2}\./', $policy);
    }

    public function testTheCounterNoticeFollowsSection512g2C(): void
    {
        $dmca = $this->body($this->fullChain(), 'dmca');
        $this->assertStringContainsString('no sooner than ten and no later than fourteen business days', $dmca);
        $this->assertStringContainsString('unless our designated agent first receives notice', $dmca);
        $this->assertStringNotContainsString('report a lawsuit', $dmca);
    }

    public function testNoKiptionSpecificFactsAreCommitted(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__) . '/app/migrations/078_legal_pages_generic.php');
        foreach (['Hyperion360', '786', 'NE 191', 'kiption.com', 'Miami'] as $needle) {
            $this->assertStringNotContainsString($needle, $src, "private fact leaked: {$needle}");
        }
    }
}
