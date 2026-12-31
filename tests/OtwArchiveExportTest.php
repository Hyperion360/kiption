<?php
namespace App\Tests;

use App\Import\BundleReader;
use App\Tests\Support\OtwSource;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\TestCase;

/** The exporter decides what leaves the source server at all. */
#[Medium]
final class OtwArchiveExportTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/kiption-otwx-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @return array{0: array<string, list<array>>, 1: string, 2: array} rows by table, every byte of the bundle, manifest */
    private function bundle(OtwSource $src, bool $peppered = false): array
    {
        $reader = new BundleReader($src->export($this->dir . '/out', $peppered));
        $rows = [];
        foreach ($reader->rows() as $r) $rows[$r['table']][] = $r['row'];
        $raw = gzdecode((string) file_get_contents($reader->bundlePath()));
        $tar = new \PharData($reader->bundlePath());
        foreach (new \RecursiveIteratorIterator($tar) as $member) {
            $bytes = (string) file_get_contents($member->getPathname());
            $raw .= str_ends_with($member->getFilename(), '.gz') ? gzdecode($bytes) : $bytes;
        }
        return [$rows, $raw, $reader->manifest()];
    }

    public function testGuestEmailsAndIpAddressesNeverEnterTheBundle(): void // P5
    {
        $src = new OtwSource();
        [$uid, $pseud] = $src->user('writer', ['reset_password_token' => 'SENTINEL-TOKEN', 'current_sign_in_ip' => '198.51.100.11']);
        [$work, $chapter] = $src->work('A Work', [$pseud], ['ip_address' => '198.51.100.12']);
        $src->add('comments', ['name' => 'Passer By', 'email' => 'guest-sentinel@example.test', 'ip_address' => '198.51.100.13',
            'user_agent' => 'SENTINEL-AGENT', 'comment_content' => 'Nice.', 'commentable_id' => $chapter, 'parent_id' => $chapter]);
        $src->add('kudos', ['commentable_id' => $work, 'ip_address' => '198.51.100.14']);

        [$rows, $raw] = $this->bundle($src);

        self::assertCount(1, $rows['comment']);
        self::assertCount(1, $rows['kudo']);
        foreach (['guest-sentinel@example.test', '198.51.100.', 'SENTINEL-TOKEN', 'SENTINEL-AGENT'] as $secret) {
            self::assertStringNotContainsString($secret, $raw);
        }
    }

    public function testAdminHiddenBookmarksNeverLeaveAndPrivateOnesStayApart(): void // P6
    {
        $src = new OtwSource();
        [, $pseud] = $src->user('writer');
        [, $reader] = $src->user('reader');
        [$work] = $src->work('A Work', [$pseud]);
        $src->add('bookmarks', ['bookmarkable_id' => $work, 'pseud_id' => $reader, 'private' => 1, 'bookmarker_notes' => 'SENTINEL-PRIVATE']);
        $src->add('bookmarks', ['bookmarkable_id' => $work, 'pseud_id' => $reader, 'hidden_by_admin' => 1, 'bookmarker_notes' => 'SENTINEL-HIDDEN']);
        $src->add('bookmarks', ['bookmarkable_id' => $work, 'pseud_id' => $pseud, 'bookmarker_notes' => 'public one']);

        [$rows, $raw] = $this->bundle($src);

        self::assertStringNotContainsString('SENTINEL-HIDDEN', $raw);
        self::assertSame(['public one'], array_column($rows['favorite'], 'notes'));
        self::assertSame(['SENTINEL-PRIVATE'], array_column($rows['private_bookmark'], 'notes'));
    }

    public function testDeletedUnreviewedSpamUnapprovedAndHiddenCommentsStayBehind(): void // P7
    {
        $src = new OtwSource();
        [, $pseud] = $src->user('writer');
        [, $chapter] = $src->work('A Work', [$pseud]);
        $base = ['commentable_id' => $chapter, 'parent_id' => $chapter, 'name' => 'Guest'];
        $src->add('comments', $base + ['comment_content' => 'visible']);
        foreach (['is_deleted' => 1, 'unreviewed' => 1, 'spam' => 1, 'approved' => 0, 'hidden_by_admin' => 1] as $col => $v) {
            $src->add('comments', $base + ['comment_content' => "SENTINEL-{$col}", $col => $v]);
        }

        [$rows, $raw, $manifest] = $this->bundle($src);

        self::assertCount(1, $rows['comment']);
        self::assertStringNotContainsString('SENTINEL', $raw);
        self::assertSame(6, $manifest['counts']['comments']['source']);
        self::assertSame(1, $manifest['counts']['comments']['exported']);
    }

    public function testAnAnonymousWorkCarriesNoLinkToItsCreators(): void // P1
    {
        $src = new OtwSource();
        [$creator, $pseud] = $src->user('secretwriter');
        [$friend, $friendPseud] = $src->user('cowriter');
        [, $readerPseud] = $src->user('reader');
        $alt = $src->add('pseuds', ['user_id' => $creator, 'name' => 'secretalt', 'is_default' => 0]);
        [$work, $chapter] = $src->work('Masked', [$pseud, $friendPseud], ['in_anon_collection' => 1]);
        $series = $src->add('series', ['title' => 'A Series']);
        $src->add('creatorships', ['creation_id' => $series, 'creation_type' => 'Series', 'pseud_id' => $pseud]);
        $src->add('serial_works', ['series_id' => $series, 'work_id' => $work, 'position' => 1]);
        $base = ['commentable_id' => $chapter, 'parent_id' => $chapter];
        $src->add('comments', $base + ['pseud_id' => $alt, 'comment_content' => 'thanks all']);
        $src->add('comments', $base + ['pseud_id' => $readerPseud, 'comment_content' => 'lovely']);
        foreach ([$creator, $friend] as $u) $src->add('kudos', ['commentable_id' => $work, 'user_id' => $u]);
        $src->add('bookmarks', ['bookmarkable_id' => $work, 'pseud_id' => $alt]);
        $src->add('bookmarks', ['bookmarkable_type' => 'Series', 'bookmarkable_id' => $series, 'pseud_id' => $friendPseud]);

        [$rows] = $this->bundle($src);

        self::assertArrayNotHasKey('creator', $rows);
        self::assertArrayNotHasKey('serial_work', $rows);
        self::assertArrayNotHasKey('kudo', $rows);
        self::assertArrayNotHasKey('favorite', $rows);
        self::assertTrue((bool) $rows['series'][0]['has_anon']);
        [$mine, $theirs] = $rows['comment'];
        self::assertNull($mine['user_id']);
        self::assertNull($mine['name']);
        self::assertTrue((bool) $mine['anon_creator']);
        self::assertFalse((bool) $theirs['anon_creator']);
        self::assertNotNull($theirs['user_id']);
    }

    public function testOnlyApprovedCreatorshipsAreExported(): void // P8
    {
        $src = new OtwSource();
        [$writer, $pseud] = $src->user('writer');
        [, $invited] = $src->user('invited');
        [$work] = $src->work('A Work', [$pseud]);
        $src->add('creatorships', ['creation_id' => $work, 'pseud_id' => $invited, 'approved' => 0]);

        [$rows] = $this->bundle($src);

        self::assertSame([['creation_type' => 'Work', 'creation_id' => $work, 'user_id' => $writer, 'pseud' => 'writer']], $rows['creator']);
    }

    public function testSpamWorksStayBehindWithEverythingAttached(): void // P3
    {
        $src = new OtwSource();
        [, $pseud] = $src->user('writer');
        [$work, $chapter] = $src->work('SENTINEL-SPAM', [$pseud], ['spam' => 1], '<p>SENTINEL-BODY</p>');
        $src->add('comments', ['commentable_id' => $chapter, 'parent_id' => $chapter, 'name' => 'x', 'comment_content' => 'SENTINEL-C']);
        $src->add('kudos', ['commentable_id' => $work]);

        [$rows, $raw] = $this->bundle($src);

        self::assertArrayNotHasKey('work', $rows);
        self::assertArrayNotHasKey('chapter', $rows);
        self::assertStringNotContainsString('SENTINEL', $raw);
    }

    public function testOnlyAUsablePasswordHashTravels(): void
    {
        $src = new OtwSource();
        $hash = password_hash('pw', PASSWORD_BCRYPT, ['cost' => 4]);
        $src->user('plain', ['encrypted_password' => $hash]);
        $src->user('salted', ['encrypted_password' => $hash, 'password_salt' => 'SALTSENTINEL']);
        $src->user('ancient', ['encrypted_password' => str_repeat('ab', 64), 'password_salt' => 'SALTSENTINEL2']);
        $src->user('banned', ['encrypted_password' => $hash, 'banned' => 1]);
        $src->user('suspended', ['suspended' => 1]);

        [$rows, $raw] = $this->bundle($src);
        $by = array_column($rows['user'], null, 'login');

        self::assertSame([$hash, 'carried'], [$by['plain']['bcrypt'], $by['plain']['password_state']]);
        self::assertSame([$hash, 'maybe'], [$by['salted']['bcrypt'], $by['salted']['password_state']]);
        self::assertSame([null, 'reset'], [$by['ancient']['bcrypt'], $by['ancient']['password_state']]);
        self::assertSame([null, true], [$by['banned']['bcrypt'], (bool) $by['banned']['banned']]);
        self::assertSame([null, true], [$by['suspended']['bcrypt'], (bool) $by['suspended']['banned']]);
        self::assertStringNotContainsString('SALTSENTINEL', $raw);
        self::assertStringNotContainsString(str_repeat('ab', 64), $raw);
    }

    public function testAPepperedSiteExportsNoHashes(): void
    {
        $src = new OtwSource();
        $src->user('plain');

        [$rows] = $this->bundle($src, peppered: true);

        self::assertSame([null, 'reset'], [$rows['user'][0]['bcrypt'], $rows['user'][0]['password_state']]);
    }
}
