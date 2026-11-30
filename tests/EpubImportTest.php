<?php // tests/EpubImportTest.php
namespace App\Tests;
use PHPUnit\Framework\Attributes\Medium;
use App\Import\Epub;
use Kip\Database;
use PHPUnit\Framework\TestCase;

/** Harness for the EPUB bulk importer: a fully migrated and seeded temp
 *  database plus throwaway uploads and fixtures directories, removed
 *  recursively on teardown. The later pipeline tasks build their tests on
 *  this scaffold. */
#[Medium]
final class EpubImportTest extends TestCase
{
    private string $path = '';
    private string $uploads = '';
    private string $fixtures = '';
    private Database $db;
    /** what the seeder left behind, so import assertions measure deltas */
    private array $seeded = ['stories' => 0, 'chapters' => 0];

    protected function setUp(): void
    {
        $stub = tempnam(sys_get_temp_dir(), 'kiption-epub-db-');
        if ($stub === false) { $this->fail('tempnam failed: no database stub to rename to .sqlite'); }
        $this->path = $stub . '.sqlite';
        $this->db = new Database('sqlite:' . $this->path);
        (new \Kip\Migrations\Migrator($this->db, \App\Tests\Support\AppLayout::migrations()))->migrate();
        \App\Seeder::run($this->db);
        $this->uploads = $this->tempDir('kiption-epub-upl-');
        $this->fixtures = $this->tempDir('kiption-epub-fx-');
        $this->seeded = [
            'stories' => (int) $this->db->one('SELECT COUNT(*) c FROM stories')['c'],
            'chapters' => (int) $this->db->one('SELECT COUNT(*) c FROM chapters')['c'],
        ];
    }

    protected function tearDown(): void
    {
        $this->rmDir($this->uploads);
        $this->rmDir($this->fixtures);
        @unlink($this->path); @unlink($this->path . '-wal'); @unlink($this->path . '-shm');
        @unlink(substr($this->path, 0, -strlen('.sqlite'))); // the zero-byte tempnam stub itself
    }

    private function tempDir(string $prefix): string
    {
        $dir = sys_get_temp_dir() . '/' . $prefix . uniqid('', true);
        mkdir($dir, 0775, true);
        return $dir;
    }

    /** Pure-PHP recursive removal, the DoctorTest idiom. */
    private function rmDir(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) return;
        $ri = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($ri as $f) { $f->isDir() ? @rmdir((string) $f) : @unlink((string) $f); }
        @rmdir($dir);
    }

    public function test_epub_imports_ledger_exists_with_exactly_the_ledger_columns(): void
    {
        $cols = array_map(static fn(array $c): string => $c['name'], $this->db->all('PRAGMA table_info(epub_imports)'));
        $this->assertSame(['sha256', 'story_id', 'imported_at'], $cols, 'the epub_imports ledger carries exactly the three ledger columns');
    }

    // ------------------------------------------------------------------
    // Task 2: bounded reading. The fixtures build real zips on the fly and
    // always hand back the ABSOLUTE path; every inspect() call passes that
    // return value, never a bare filename.
    // ------------------------------------------------------------------

    /** Builds a real zip at fixtures/<name> via ZipArchive and returns its
     *  absolute path. $entries maps archive entry names to string contents;
     *  $opts['files'] (entry name => disk path) adds entries from files on
     *  disk, which is how the sparse-file bomb fixtures reach the zip.
     *  $opts['book'] merges a full generated book (bookEntries) UNDER the
     *  hand-written entries (union: left wins), so a fixture can override a
     *  generated chapter or the cover without regenerating the OPF. */
    private function makeEpub(string $name, array $entries, array $opts = []): string
    {
        if (isset($opts['book'])) {
            $entries = $entries + $this->bookEntries($opts['book']);
        }
        $path = $this->fixtures . '/' . $name;
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            $this->fail("fixture zip {$name} failed to open for writing");
        }
        foreach ($entries as $entryName => $content) {
            if (!$zip->addFromString((string) $entryName, (string) $content)) {
                $this->fail("fixture zip {$name} failed to add entry {$entryName}");
            }
        }
        foreach ($opts['files'] ?? [] as $entryName => $diskPath) {
            if (!$zip->addFile((string) $diskPath, (string) $entryName)) {
                $this->fail("fixture zip {$name} failed to add file {$entryName} from {$diskPath}");
            }
        }
        if (!$zip->close()) {
            $this->fail("fixture zip {$name} failed to close");
        }
        return $path;
    }

    /** A sparse file of exactly $bytes: ftruncate past the end leaves a hole
     *  that allocates no blocks, so a 16 MiB declared bomb costs kilobytes of
     *  real disk and compresses to almost nothing inside the fixture. */
    private function bigFileOnDisk(int $bytes): string
    {
        $path = tempnam($this->fixtures, 'big-');
        $f = fopen($path, 'rb+');
        if ($f === false || ftruncate($f, $bytes) === false) {
            $this->fail("sparse fixture failed to build at {$bytes} bytes");
        }
        fclose($f);
        return $path;
    }

    /** A full book fixture: META-INF/container.xml pointing at a
     *  configurable OPF ($b['opf'], default OEBPS/content.opf), the OPF
     *  itself (dc:title, dc:creator, dc:description with inline <b> and an
     *  entity, dc:language), a manifest whose chapter hrefs live in an
     *  OEBPS/Text/ subdirectory, a cover png under one of the two
     *  conventions, and a spine of N xhtml idrefs. Per-chapter href/entry
     *  pairs override the defaults ($b['hrefs'], each pair [href, entry]).
     *  Toggles: cover 'property'|'meta'|'none', rootfile false (container
     *  without a rootfile), doctype, truncate, escape (an href resolving
     *  above root), missing (a spine href with no zip entry), emptySpine,
     *  and chapters N (513 reproduces the spine cap). */
    private function bookEntries(array $b = []): array
    {
        $opfPath = $b['opf'] ?? 'OEBPS/content.opf';
        $dir = dirname($opfPath);
        if ($dir === '.' || $dir === '/') { $dir = ''; }
        $prefix = $dir === '' ? '' : $dir . '/';
        $pairs = $b['hrefs'] ?? [];
        $count = $b['chapters'] ?? 3;
        while (count($pairs) < $count) {
            $n = count($pairs) + 1;
            $pairs[] = ['Text/ch' . $n . '.xhtml', 'Text/ch' . $n . '.xhtml'];
        }
        $entries = [
            'mimetype' => 'application/epub+zip',
            'META-INF/container.xml' => '<?xml version="1.0"?>' . "\n"
                . '<container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles>'
                . (($b['rootfile'] ?? true) === false ? '' : sprintf(
                    '<rootfile full-path="%s" media-type="application/oebps-package+xml"/>', $opfPath))
                . '</rootfiles></container>',
        ];
        $items = [];
        $refs = [];
        foreach ($pairs as $n => [$href, $entry]) {
            $id = 'ch' . ($n + 1);
            $items[] = sprintf('<item id="%s" href="%s" media-type="application/xhtml+xml"/>', $id, $href);
            if (empty($b['emptySpine'])) { $refs[] = sprintf('<itemref idref="%s"/>', $id); }
            $entries[$prefix . $entry] = sprintf(
                '<html xmlns="http://www.w3.org/1999/xhtml"><head><title>%s</title></head>'
                . '<body><h2>%s</h2><p>Prose for chapter %d.</p></body></html>',
                $id, $id, $n + 1);
        }
        $cover = $b['cover'] ?? 'property';
        if ($cover === 'property') {
            $items[] = '<item id="cover-img" href="cover.png" media-type="image/png" properties="cover-image"/>';
        } elseif ($cover === 'meta') {
            $items[] = '<item id="cover-page" href="cover.png" media-type="image/png"/>';
        }
        if ($cover !== 'none') {
            $entries[$prefix . 'cover.png'] = "\x89PNG\r\n\x1a\n fixture bytes, never inspected";
        }
        if (!empty($b['escape'])) {
            $items[] = '<item id="bad-esc" href="../../x.xhtml" media-type="application/xhtml+xml"/>';
            $refs[] = '<itemref idref="bad-esc"/>';
        }
        if (!empty($b['missing'])) {
            $items[] = '<item id="bad-miss" href="Text/ghost.xhtml" media-type="application/xhtml+xml"/>';
            $refs[] = '<itemref idref="bad-miss"/>';
        }
        $opf = '<?xml version="1.0"?>' . "\n"
            . (empty($b['doctype']) ? '' : "<!DOCTYPE package>\n")
            . '<package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="bookid">'
            . '<metadata xmlns:dc="http://purl.org/dc/elements/1.1/">'
            . '<dc:title>' . ($b['title'] ?? 'Stamped Title') . '</dc:title>'
            . '<dc:creator>' . ($b['creator'] ?? 'author-one') . '</dc:creator>'
            . '<dc:description>' . ($b['description'] ?? 'A summary with <b>bold</b> &amp; inline markup.') . '</dc:description>'
            . '<dc:language>' . ($b['language'] ?? 'EN') . '</dc:language>'
            . ($cover === 'meta' ? '<meta name="cover" content="cover-page"/>' : '')
            . '</metadata>'
            . '<manifest>' . implode('', $items) . '</manifest>'
            . '<spine>' . implode('', $refs) . '</spine>'
            . '</package>';
        if (!empty($b['truncate'])) { $opf = substr($opf, 0, intdiv(strlen($opf), 2)); }
        $entries[$opfPath] = $opf;
        return $entries;
    }

    public function test_a_legit_zip_passes_the_bounds_and_stops_at_the_missing_container(): void
    {
        $epub = $this->makeEpub('clean.epub', [
            'mimetype' => 'application/epub+zip',
            'OEBPS/content.opf' => '<?xml version="1.0"?><package/>',
        ]);
        // no META-INF/container.xml: the bounds pass, the container gate
        // refuses; the structure pass itself is Task 3's work
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/not an EPUB/');
        (new Epub($this->db, $this->uploads))->inspect($epub);
    }

    public function test_an_entry_declaring_over_16_mib_is_refused_before_any_payload_read(): void
    {
        $big = $this->bigFileOnDisk(16 * 1024 * 1024 + 1);
        $epub = $this->makeEpub('declared-file-bomb.epub', ['mimetype' => 'application/epub+zip'],
            ['files' => ['OEBPS/big.bin' => $big]]);
        $before = scandir($this->fixtures);
        try {
            (new Epub($this->db, $this->uploads))->inspect($epub);
            $this->fail('an entry declaring over 16 MiB must be refused');
        } catch (\RuntimeException $ex) {
            $this->assertMatchesRegularExpression('/16 MiB/', $ex->getMessage());
        }
        // the probe: the refusal came from the central directory alone, no
        // payload read ever ran, so the fixtures dir holds exactly what it
        // held before (no extracted files next to the fixture)
        $this->assertSame($before, scandir($this->fixtures), 'no payload read: the fixtures dir gained no extracted files');
    }

    /** Rewrites one central directory record's uncompressed size to a smaller
     *  lie, leaving the local header and the compressed stream alone: the
     *  archive opens clean, and only the read can expose the lie. */
    private function lieAboutSize(string $epub, string $entry, int $claimed): void
    {
        $data = (string) file_get_contents($epub);
        $pos = 0;
        $patched = 0;
        while (($pos = strpos($data, "PK\x01\x02", $pos)) !== false) {
            $nameLen = unpack('v', substr($data, $pos + 28, 2))[1];
            if (substr($data, $pos + 46, $nameLen) === $entry) {
                $data = substr_replace($data, pack('V', $claimed), $pos + 24, 4);
                $patched++;
            }
            $pos += 46 + $nameLen;
        }
        if ($patched !== 1) {
            $this->fail("expected exactly one central directory record for {$entry}, patched {$patched}");
        }
        file_put_contents($epub, $data);
    }

    public function test_an_entry_returning_more_bytes_than_it_declares_is_refused(): void
    {
        // the +1-byte ask in readEntry exists for exactly this: a central
        // directory that understates an entry passes every declared-size cap,
        // so only the read itself can catch the difference
        $epub = $this->makeEpub('liar.epub', $this->bookEntries(['chapters' => 1]));
        $zip = new \ZipArchive();
        $this->assertSame(true, $zip->open($epub, \ZipArchive::RDONLY));
        $idx = $zip->locateName('OEBPS/Text/ch1.xhtml');
        $zip->close();
        $this->lieAboutSize($epub, 'OEBPS/Text/ch1.xhtml', 20);
        $importer = new Epub($this->db, $this->uploads);
        $importer->inspect($epub); // the declared sizes are all tiny: the bounds pass is clean
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('holds more bytes than the 20 it declares');
        $importer->readEntry($idx);
    }

    public function test_a_zip_with_5000_entries_is_refused_at_the_4096_member_cap(): void
    {
        $entries = [];
        for ($i = 0; $i < 5000; $i++) { $entries['x' . $i . '.txt'] = 'x'; }
        $epub = $this->makeEpub('member-bomb.epub', $entries);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/4096/');
        (new Epub($this->db, $this->uploads))->inspect($epub);
    }

    public function test_declared_sizes_summing_over_64_mib_are_refused(): void
    {
        // five entries at 15 MiB each: every entry sits under the per-entry
        // cap while the declared sum reaches 75 MiB, over the archive cap
        $big = $this->bigFileOnDisk(15 * 1024 * 1024);
        $epub = $this->makeEpub('declared-total-bomb.epub', ['mimetype' => 'application/epub+zip'],
            ['files' => [
                'OEBPS/a.bin' => $big, 'OEBPS/b.bin' => $big, 'OEBPS/c.bin' => $big,
                'OEBPS/d.bin' => $big, 'OEBPS/e.bin' => $big,
            ]]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/64 MiB/');
        (new Epub($this->db, $this->uploads))->inspect($epub);
    }

    // ------------------------------------------------------------------
    // Task 3: container, OPF, spine, cover resolution. The generated book
    // fixtures (bookEntries via $opts['book']) carry a real container and
    // OPF; every assertion below runs against inspect()'s structure array.
    // ------------------------------------------------------------------

    public function test_a_real_book_exposes_metadata_and_resolved_spine_paths(): void
    {
        $epub = $this->makeEpub('book.epub', [], ['book' => ['chapters' => 3]]);
        $s = (new Epub($this->db, $this->uploads))->inspect($epub);
        $this->assertSame('Stamped Title', $s['title']);
        $this->assertSame('author-one', $s['creator']);
        // the summary is PLAIN text: the inline <b> is gone, the &amp;
        // entity is decoded, no tag fragments survive
        $this->assertSame('A summary with bold & inline markup.', $s['summary']);
        $this->assertSame('en', $s['language']);
        // href-as-given would be 'Text/chN.xhtml'; resolution prefixes the
        // OPF's own directory, so this assertion fails against the stub
        $this->assertSame(
            ['OEBPS/Text/ch1.xhtml', 'OEBPS/Text/ch2.xhtml', 'OEBPS/Text/ch3.xhtml'],
            $s['spine']
        );
        // the EPUB 3 properties="cover-image" convention resolves to the
        // archive entry name
        $this->assertSame('OEBPS/cover.png', $s['cover']);
    }

    public function test_a_summary_over_1000_characters_is_capped(): void
    {
        $epub = $this->makeEpub('long-summary.epub', [], ['book' => ['description' => str_repeat('x', 1200)]]);
        $s = (new Epub($this->db, $this->uploads))->inspect($epub);
        $this->assertSame(1000, strlen($s['summary']));
        $this->assertSame(str_repeat('x', 1000), $s['summary']);
    }

    public function test_manifest_hrefs_are_percent_decoded_and_fragment_stripped(): void
    {
        $epub = $this->makeEpub('escaped-hrefs.epub', [], ['book' => [
            'chapters' => 2,
            'hrefs' => [
                ['Text/ch%20one.xhtml#top', 'Text/ch one.xhtml'],
                ['./Text/ch2.xhtml', 'Text/ch2.xhtml'],
            ],
        ]]);
        $s = (new Epub($this->db, $this->uploads))->inspect($epub);
        // percent escapes decode, fragments drop, a leading ./ goes away,
        // and each still lands on the OPF-relative prefix
        $this->assertSame(['OEBPS/Text/ch one.xhtml', 'OEBPS/Text/ch2.xhtml'], $s['spine']);
    }

    public function test_the_meta_name_cover_convention_resolves_too(): void
    {
        $epub = $this->makeEpub('meta-cover.epub', [], ['book' => ['cover' => 'meta']]);
        $s = (new Epub($this->db, $this->uploads))->inspect($epub);
        $this->assertSame('OEBPS/cover.png', $s['cover']);
    }

    public function test_a_book_with_no_cover_convention_reports_a_null_cover(): void
    {
        $epub = $this->makeEpub('no-cover.epub', [], ['book' => ['cover' => 'none']]);
        $s = (new Epub($this->db, $this->uploads))->inspect($epub);
        $this->assertNull($s['cover']);
    }

    public function test_a_container_without_a_rootfile_is_no_package_document(): void
    {
        $epub = $this->makeEpub('no-rootfile.epub', [], ['book' => ['rootfile' => false]]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/no package document/');
        (new Epub($this->db, $this->uploads))->inspect($epub);
    }

    /** Coverage pin: the DOCTYPE scan covers the CONTAINER document too,
     *  not only the OPF (entity expansion is refused at both parses). */
    public function test_a_doctype_in_the_container_is_refused(): void
    {
        $epub = $this->importBook('container-doctype.epub', [], [
            'META-INF/container.xml' => '<?xml version="1.0"?>' . "\n"
                . "<!DOCTYPE container>\n"
                . '<container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles>'
                . '<rootfile full-path="OEBPS/content.opf" media-type="application/oebps-package+xml"/>'
                . '</rootfiles></container>',
        ]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/refuses DOCTYPE/');
        (new Epub($this->db, $this->uploads))->inspect($epub);
    }

    /** Coverage pin: a container naming a rootfile no entry carries refuses
     *  with the missing-entry phrasing, not the no-rootfile one. */
    public function test_a_rootfile_missing_from_the_archive_refuses(): void
    {
        $epub = $this->importBook('ghost-rootfile.epub', [], [
            'META-INF/container.xml' => '<?xml version="1.0"?>' . "\n"
                . '<container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles>'
                . '<rootfile full-path="OEBPS/elsewhere.opf" media-type="application/oebps-package+xml"/>'
                . '</rootfiles></container>',
        ]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/rootfile full-path is missing from the archive/');
        (new Epub($this->db, $this->uploads))->inspect($epub);
    }

    public function test_a_doctype_in_the_opf_is_refused(): void
    {
        $epub = $this->makeEpub('doctype.epub', [], ['book' => ['doctype' => true]]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/refuses DOCTYPE/');
        (new Epub($this->db, $this->uploads))->inspect($epub);
    }

    public function test_truncated_opf_xml_is_an_unreadable_package_document(): void
    {
        $epub = $this->makeEpub('truncated.epub', [], ['book' => ['truncate' => true]]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/unreadable package document/');
        (new Epub($this->db, $this->uploads))->inspect($epub);
    }

    public function test_an_empty_spine_has_no_readable_chapters(): void
    {
        $epub = $this->makeEpub('empty-spine.epub', [], ['book' => ['emptySpine' => true]]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/no readable chapters/');
        (new Epub($this->db, $this->uploads))->inspect($epub);
    }

    public function test_a_spine_href_resolving_above_root_escapes_the_archive(): void
    {
        $epub = $this->makeEpub('escape.epub', [], ['book' => ['escape' => true]]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/escapes the archive/');
        (new Epub($this->db, $this->uploads))->inspect($epub);
    }

    /** Coverage pin: the other escape shape, a leading absolute path,
     *  refuses the same way (the escape toggle above walks above root
     *  instead). The manifest entry the href points at exists, so the
     *  refusal is purely the absolute path. */
    public function test_an_absolute_manifest_href_escapes_the_archive(): void
    {
        $epub = $this->makeEpub('abs-href.epub', [], ['book' => [
            'chapters' => 2,
            'hrefs' => [
                ['/x.xhtml', 'Text/ch1.xhtml'],
                ['Text/ch2.xhtml', 'Text/ch2.xhtml'],
            ],
        ]]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/escapes the archive/');
        (new Epub($this->db, $this->uploads))->inspect($epub);
    }

    public function test_a_spine_href_with_no_zip_entry_is_missing_from_the_archive(): void
    {
        $epub = $this->makeEpub('missing-href.epub', [], ['book' => ['missing' => true]]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/missing from the archive/');
        (new Epub($this->db, $this->uploads))->inspect($epub);
    }

    public function test_a_spine_over_512_chapters_is_refused(): void
    {
        $epub = $this->makeEpub('over-cap.epub', [], ['book' => ['chapters' => 513]]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/spine exceeds 512 chapters/');
        (new Epub($this->db, $this->uploads))->inspect($epub);
    }

    /** Policy: an empty or whitespace dc:title would import a story titled
     *  '', so the structure pass refuses before any author, digest or
     *  chapter work, and the refusal stays retryable. */
    public function test_an_empty_title_refuses(): void
    {
        $this->member('realauthor');
        foreach (['', '   '] as $title) {
            $epub = $this->makeEpub('no-title.epub', [], ['book' => ['title' => $title, 'creator' => 'realauthor']]);
            try {
                (new Epub($this->db, $this->uploads))->importFile($epub, null, true);
                $this->fail('an empty dc:title must refuse');
            } catch (\RuntimeException $ex) {
                $this->assertStringContainsString('no usable title', $ex->getMessage());
            }
        }
        $this->assertSame(['stories' => 0, 'chapters' => 0, 'ledger' => 0], $this->counts(), 'the refusal stays retryable: no ledger row');
    }

    // ------------------------------------------------------------------
    // Task 4: story persistence. importFile(path, authorId, commit) turns
    // inspect() output into a story, chapters, a Storage cover, and an
    // epub_imports ledger row, inside one transaction with rollback.
    // ------------------------------------------------------------------

    /** A member with a known penname via the ImporterTest user-INSERT idiom;
     *  returns the id. */
    private function member(string $penname): int
    {
        $this->db->query("INSERT INTO users (email, password_hash, penname, email_verified_at, approved_at) VALUES (?, ?, ?, ?, ?)",
            [$penname . '@e.test', \App\Tests\Support\Hashes::of('x1234567'), $penname, date('c'), date('c')]);
        return (int) $this->db->lastInsertId();
    }

    /** A real 1x1 PNG: Storage's finfo check must see image/png for the
     *  cover to store, so the fixture carries real magic bytes. */
    private function png(): string
    {
        return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
    }

    /** An importable book: dc:creator 'realauthor' (override with $book),
     *  a cover by the default convention, N generated chapters. $over maps
     *  archive entry names to replacement content; the flipped union makes
     *  hand-written entries win over the generated ones. */
    private function importBook(string $name, array $book = [], array $over = []): string
    {
        return $this->makeEpub($name, $over, ['book' => $book + ['creator' => 'realauthor']]);
    }

    /** The img-bearing ch2 override: one remote and one embedded image,
     *  both stripped before conversion and counted into one note. */
    private function imgChapter(): string
    {
        return '<html xmlns="http://www.w3.org/1999/xhtml"><head><title>ch2</title></head>'
            . '<body><h2>ch2</h2><p>Pictures <img src="https://x/y.png" alt="far"/> and <img src="images/pic.png"/> together.</p></body></html>';
    }

    private function counts(): array
    {
        return [
            'stories' => (int) $this->db->one('SELECT COUNT(*) c FROM stories')['c'] - $this->seeded['stories'],
            'chapters' => (int) $this->db->one('SELECT COUNT(*) c FROM chapters')['c'] - $this->seeded['chapters'],
            'ledger' => (int) $this->db->one('SELECT COUNT(*) c FROM epub_imports')['c'],
        ];
    }

    public function test_commit_import_persists_story_chapters_cover_and_ledger(): void
    {
        $authorId = $this->member('realauthor');
        $epub = $this->importBook('import.epub', [], [
            'OEBPS/cover.png' => $this->png(),
            'OEBPS/Text/ch2.xhtml' => $this->imgChapter(),
        ]);
        $importer = new Epub($this->db, $this->uploads);
        $importer->importFile($epub, null, true);
        $rep = $importer->lastReport();
        $this->assertSame('imported', $rep['status']);
        $this->assertSame($epub, $rep['file']);
        $this->assertSame('Stamped Title', $rep['title']);
        $this->assertSame(3, $rep['chapters']);
        $this->assertGreaterThan(0, $rep['words']);

        $stories = $this->db->all('SELECT s.*, r.label rating_label FROM stories s JOIN ratings r ON r.id = s.rating_id WHERE s.author_id = ?', [$authorId]);
        $this->assertCount(1, $stories, 'one import, one story');
        $s = $stories[0];
        $this->assertSame('Stamped Title', $s['title']);
        $this->assertSame('stamped-title', $s['slug']);
        $this->assertSame('A summary with bold & inline markup.', $s['summary'], 'the summary lands plain: tags off, entity decoded');
        $this->assertSame(1, (int) $s['validated']);
        $this->assertSame(0, (int) $s['is_restricted']);
        $this->assertSame(0, (int) $s['completed']);
        $this->assertSame('General', $s['rating_label'], 'the default rating is the seeded ladder top');
        $this->assertSame('en', $s['language'], "dc:language 'EN' resolves through installed packs");
        $this->assertSame($authorId, (int) $s['author_id'], 'dc:creator realauthor resolved to the member');
        $this->assertStringStartsWith('/uploads/', (string) $s['cover_path']);
        $this->assertFileIsReadable($this->uploads . '/' . basename((string) $s['cover_path']));

        $chapters = $this->db->all('SELECT * FROM chapters WHERE story_id = ? ORDER BY position', [$s['id']]);
        $this->assertCount(3, $chapters);
        $this->assertSame(['ch1', 'ch2', 'ch3'], array_column($chapters, 'title'), 'titles come from each chapter h2');
        $this->assertSame([1, 2, 3], array_map(static fn (array $c): int => (int) $c['position'], $chapters), 'spine order');
        $this->assertSame('Prose for chapter 1.', rtrim($chapters[0]['content']));
        $this->assertStringNotContainsString('img', $chapters[1]['content'], 'chapter images are stripped before conversion');
        $this->assertStringNotContainsString('](', $chapters[1]['content']);
        $this->assertSame('Pictures  and  together.', rtrim($chapters[1]['content']), 'the stripped elements leave their surrounding text only');
        foreach ($chapters as $c) {
            $this->assertSame(\App\Markdown::wordCount($c['content']), (int) $c['word_count']);
        }
        $sum = array_sum(array_map(static fn (array $c): int => (int) $c['word_count'], $chapters));
        $this->assertSame($sum, (int) $s['word_count'], 'stories.word_count is the chapter SUM');
        $this->assertSame($sum, $rep['words']);

        $this->assertContains('<img> elements stripped: 2', $rep['notes'], 'remote and embedded images share one drop-and-count note');

        $led = $this->db->one('SELECT * FROM epub_imports');
        $this->assertSame(hash_file('sha256', $epub), $led['sha256']);
        $this->assertSame((int) $s['id'], (int) $led['story_id']);

        // idempotency: the same bytes again report skipped and write nothing
        $importer->importFile($epub, null, true);
        $rep2 = $importer->lastReport();
        $this->assertSame('skipped', $rep2['status']);
        $this->assertSame((int) $s['id'], $rep2['storyId']);
        $this->assertContains('skipped (already imported as story ' . $s['id'] . ')', $rep2['notes']);
        $this->assertSame(['stories' => 1, 'chapters' => 3, 'ledger' => 1], $this->counts(), 'a re-run writes nothing');
    }

    public function test_an_unvalidated_import_keeps_the_story_and_every_chapter_hidden(): void
    {
        $authorId = $this->member('realauthor');
        $epub = $this->importBook('held.epub');
        $importer = new Epub($this->db, $this->uploads);
        $importer->importFile($epub, null, true, false);
        $this->assertSame('imported', $importer->lastReport()['status']);
        $story = $this->db->one('SELECT id, validated FROM stories WHERE author_id = ?', [$authorId]);
        $this->assertSame(0, (int) $story['validated'], 'the story waits for its approval');
        $flags = array_column($this->db->all('SELECT validated FROM chapters WHERE story_id = ?', [$story['id']]), 'validated');
        $this->assertCount(3, $flags);
        $this->assertSame([0, 0, 0], array_map('intval', $flags), 'no chapter is readable before the story is approved');
        $this->assertSame(1, $this->counts()['ledger'], 'the ledger row still lands, so a re-run skips the file');
    }

    public function test_an_unknown_author_id_refuses_before_any_write(): void
    {
        $this->member('realauthor');
        $epub = $this->importBook('who.epub');
        $importer = new Epub($this->db, $this->uploads);
        try {
            $importer->importFile($epub, 999999, true);
            $this->fail('an unknown author id must refuse');
        } catch (\RuntimeException $ex) {
            $this->assertStringContainsString('no member carries author id 999999', $ex->getMessage());
        }
        $this->assertSame(['stories' => 0, 'chapters' => 0, 'ledger' => 0], $this->counts());
        $this->assertSame('failed', $importer->lastReport()['status'], 'the refusal lands in the report for the CLI');
    }

    public function test_an_unmatched_creator_refuses_quoting_the_creator(): void
    {
        $this->member('realauthor');
        $epub = $this->importBook('ghost.epub', ['creator' => 'Ghost Writer']);
        try {
            (new Epub($this->db, $this->uploads))->importFile($epub, null, true);
            $this->fail('an unmatched dc:creator must refuse');
        } catch (\RuntimeException $ex) {
            $this->assertStringContainsString("no member matches the EPUB creator 'Ghost Writer'", $ex->getMessage());
        }
        $this->assertSame(['stories' => 0, 'chapters' => 0, 'ledger' => 0], $this->counts());
    }

    public function test_a_penname_matches_case_insensitively(): void
    {
        $this->member('RealAuthor');
        $epub = $this->importBook('case.epub');
        (new Epub($this->db, $this->uploads))->importFile($epub, null, true);
        $this->assertSame(1, $this->counts()['stories']);
    }

    public function test_dry_run_populates_the_report_and_writes_nothing(): void
    {
        $this->member('realauthor');
        $epub = $this->importBook('dry.epub', [], [
            'OEBPS/cover.png' => $this->png(),
            'OEBPS/Text/ch2.xhtml' => $this->imgChapter(),
        ]);
        $importer = new Epub($this->db, $this->uploads);
        $importer->importFile($epub, null, false);
        $rep = $importer->lastReport();
        $this->assertSame('would import', $rep['status']);
        $this->assertSame('Stamped Title', $rep['title']);
        $this->assertSame(3, $rep['chapters']);
        $this->assertGreaterThan(0, $rep['words']);
        $this->assertContains('<img> elements stripped: 2', $rep['notes']);
        $this->assertSame(['stories' => 0, 'chapters' => 0, 'ledger' => 0], $this->counts());
        $this->assertSame([], glob($this->uploads . '/*', GLOB_MARK), 'a dry run stores no cover either');
    }

    /** Finding: the digest check was guarded by $commit, so a dry run
     *  printed "Would import" for a file commit would skip. The ledger
     *  lookup runs in both modes and the dry run reports would-skip. */
    public function test_a_dry_run_reports_would_skip_for_an_already_imported_digest(): void
    {
        $this->member('realauthor');
        $epub = $this->importBook('twice.epub');
        $importer = new Epub($this->db, $this->uploads);
        $importer->importFile($epub, null, true);
        $first = $importer->lastReport();
        $importer->importFile($epub, null, false);
        $rep = $importer->lastReport();
        $this->assertSame('would skip', $rep['status']);
        $this->assertSame($first['storyId'], $rep['storyId']);
        $this->assertContains('would skip (already imported as story ' . $first['storyId'] . ')', $rep['notes']);
        $this->assertSame(['stories' => 1, 'chapters' => 3, 'ledger' => 1], $this->counts(), 'the dry run writes nothing');
    }

    public function test_a_dry_run_with_unvalidated_reports_the_hold(): void
    {
        // the preview says what --unvalidated will do, instead of the hold
        // surfacing only after the commit
        $this->member('realauthor');
        $epub = $this->importBook('hold.epub');
        $importer = new Epub($this->db, $this->uploads);
        $importer->importFile($epub, null, false, false);
        $rep = $importer->lastReport();
        $this->assertSame('would import', $rep['status']);
        $this->assertContains('held for approval: the story and its chapters would not be public yet', $rep['notes']);
        $this->assertSame(['stories' => 0, 'chapters' => 0, 'ledger' => 0], $this->counts());
    }

    public function test_the_removed_passages_are_named_in_the_report(): void
    {
        // a bare count hides a wrongly dropped chapter; each removed passage
        // is named, by heading and size, right under the summary line
        $this->member('realauthor');
        $header = '<section class="pg-boilerplate pgheader header" id="pg-header"><h2>The Project Gutenberg eBook of Stamped Title</h2>'
            . '<div id="pg-start-separator"><span>*** START OF THE PROJECT GUTENBERG EBOOK STAMPED TITLE ***</span></div></section>';
        $epub = $this->importBook('named-remove.epub', [], [
            'OEBPS/Text/ch1.xhtml' => $this->page($header . '<h1>Stamped Title</h1><h2>by Real Author</h2><h2>Contents</h2><p>'
                . '<a class="pginternal" href="a#1">CHAPTER I</a> <a class="pginternal" href="a#2">CHAPTER II</a> <a class="pginternal" href="a#3">CHAPTER III</a> '
                . '<a class="pginternal" href="a#4">CHAPTER IV</a> <a class="pginternal" href="a#5">CHAPTER V</a></p>'),
            'OEBPS/Text/ch2.xhtml' => $this->page('<h2>CHAPTER I</h2><p>' . trim(str_repeat('prose ', 150)) . '</p>'),
            'OEBPS/Text/ch3.xhtml' => $this->page('<h2>CHAPTER II</h2><p>' . trim(str_repeat('more ', 150)) . '</p>'),
        ]);
        $importer = new Epub($this->db, $this->uploads);
        $importer->importFile($epub, null, true);
        $rep = $importer->lastReport();
        $this->assertContains('Project Gutenberg front and back matter removed (1 passages)', $rep['notes']);
        $this->assertStringContainsString('  contents list (', implode("\n", $rep['notes']));
        $this->assertStringContainsString('by Real Author', implode("\n", $rep['notes']));
    }

    public function test_all_whitespace_chapters_refuse_without_a_ledger_row(): void
    {
        $this->member('realauthor');
        $over = [];
        foreach ([1, 2, 3] as $n) {
            // a blank page still carries its heading; the heading becomes
            // the title column, the whitespace body converts to nothing
            $over['OEBPS/Text/ch' . $n . '.xhtml'] = '<html xmlns="http://www.w3.org/1999/xhtml"><head><title>ch' . $n . '</title></head>'
                . '<body><h2>ch' . $n . '</h2><p>   </p></body></html>';
        }
        $epub = $this->importBook('blank.epub', [], $over);
        try {
            (new Epub($this->db, $this->uploads))->importFile($epub, null, true);
            $this->fail('zero surviving chapters must refuse');
        } catch (\RuntimeException $ex) {
            $this->assertStringContainsString('no readable chapters', $ex->getMessage());
        }
        $this->assertSame(['stories' => 0, 'chapters' => 0, 'ledger' => 0], $this->counts(), 'the refusal stays retryable: no ledger row');
    }

    public function test_a_rolled_back_import_leaves_no_cover_orphan(): void
    {
        $this->member('realauthor');
        $epub = $this->importBook('orphan.epub', [], ['OEBPS/cover.png' => $this->png()]);
        // forced failure AFTER the cover has moved: dropping chapters lets
        // the digest pre-check pass, the cover store, and the story row
        // land, and only then blows up the first chapter INSERT, which is
        // exactly the rollback+unlink path this test guards (dropping
        // epub_imports instead dies in the pre-check, before persist(),
        // and the empty-uploads assertion passes vacuously)
        $this->db->exec('DROP TABLE chapters');
        $importer = new Epub($this->db, $this->uploads, true);
        try {
            $importer->importFile($epub, null, true);
            $this->fail('the missing chapters table must abort the import');
        } catch (\PDOException $ex) {
            $this->assertStringContainsString('chapters', $ex->getMessage());
        }
        $this->assertSame($this->seeded['stories'], (int) $this->db->one('SELECT COUNT(*) c FROM stories')['c'], 'the catch rolled the story back');
        $this->assertSame([], glob($this->uploads . '/*', GLOB_MARK), 'the rollback unlinked the stored cover');
        $this->assertSame('failed', $importer->lastReport()['status']);
    }

    public function test_a_language_outside_the_installed_packs_falls_back_to_en(): void
    {
        $this->member('realauthor');
        $epub = $this->importBook('fr.epub', ['language' => 'fr']);
        (new Epub($this->db, $this->uploads))->importFile($epub, null, true);
        $this->assertSame('en', $this->db->one("SELECT language FROM stories WHERE slug = 'stamped-title'")['language']);
    }

    public function test_a_second_story_with_the_same_title_uniques_the_slug(): void
    {
        $this->member('realauthor');
        $importer = new Epub($this->db, $this->uploads);
        $importer->importFile($this->importBook('a.epub'), null, true);
        $second = $this->importBook('b.epub', [], [
            'OEBPS/Text/ch1.xhtml' => '<html xmlns="http://www.w3.org/1999/xhtml"><head><title>ch1</title></head>'
                . '<body><h2>ch1</h2><p>Different prose entirely.</p></body></html>',
        ]);
        $importer->importFile($second, null, true);
        $slugs = array_column($this->db->all("SELECT slug FROM stories WHERE slug LIKE 'stamped-title%' ORDER BY id"), 'slug');
        $this->assertSame(['stamped-title', 'stamped-title-2'], $slugs);
    }

    public function test_a_non_image_cover_skips_with_a_note(): void
    {
        $this->member('realauthor');
        $epub = $this->importBook('badcover.epub', [], ['OEBPS/cover.png' => 'plain text, not an image at all']);
        $importer = new Epub($this->db, $this->uploads);
        $importer->importFile($epub, null, true);
        $rep = $importer->lastReport();
        $this->assertSame('imported', $rep['status'], 'a bad cover never sinks the book');
        $coverNotes = array_values(array_filter($rep['notes'], static fn (string $n): bool => str_starts_with($n, 'cover skipped: ')));
        $this->assertCount(1, $coverNotes, 'the skip carries one note quoting the Storage reason');
        $s = $this->db->one('SELECT cover_path FROM stories');
        $this->assertNull($s['cover_path']);
        $this->assertSame([], glob($this->uploads . '/*', GLOB_MARK));
    }

    /** Coverage pin: no cover convention at all is a clean import, not a
     *  skip note and not a failure: the story row carries a null cover_path
     *  and the uploads dir stays empty. */
    public function test_a_book_with_no_cover_imports_cleanly(): void
    {
        $this->member('realauthor');
        $epub = $this->importBook('coverless.epub', ['cover' => 'none']);
        $importer = new Epub($this->db, $this->uploads);
        $importer->importFile($epub, null, true);
        $rep = $importer->lastReport();
        $this->assertSame('imported', $rep['status']);
        $this->assertSame([], array_values(array_filter($rep['notes'],
            static fn (string $n): bool => str_starts_with($n, 'cover skipped: '))), 'a coverless book carries no cover note');
        $s = $this->db->one('SELECT cover_path FROM stories WHERE slug = ?', ['stamped-title']);
        $this->assertNull($s['cover_path']);
        $this->assertSame([], glob($this->uploads . '/*', GLOB_MARK), 'no cover reached the uploads dir');
    }

    public function test_strict_mode_turns_a_cover_skip_into_a_throw(): void
    {
        $this->member('realauthor');
        $epub = $this->importBook('strict.epub', [], ['OEBPS/cover.png' => 'plain text, not an image at all']);
        $importer = new Epub($this->db, $this->uploads, true);
        try {
            $importer->importFile($epub, null, true);
            $this->fail('strict mode must turn the cover skip into a throw');
        } catch (\Kip\UploadException $ex) {
            $this->assertStringContainsString('does not match', $ex->getMessage());
        }
        $this->assertSame(['stories' => 0, 'chapters' => 0, 'ledger' => 0], $this->counts());
        $this->assertSame([], glob($this->uploads . '/*', GLOB_MARK));
    }

    /** Finding: the story word_count SUM UPDATE ran without a WHERE (a
     *  migration-time idiom), so every imported book rewrote every story
     *  row. The probe: a neighbour story whose chapters carry a deliberately
     *  wrong word_count must keep it through the import, while the imported
     *  story still sums its own chapters. */
    public function test_the_word_count_sum_scopes_to_the_imported_story(): void
    {
        $authorId = $this->member('realauthor');
        $rating = (int) $this->db->one('SELECT id FROM ratings ORDER BY position, id LIMIT 1')['id'];
        // story and chapter both carry the same deliberately wrong 999: the
        // unscoped SUM UPDATE would recompute it to 7 on the next import
        $this->db->query('INSERT INTO stories (title, slug, author_id, rating_id, word_count) VALUES (?, ?, ?, ?, 999)',
            ['Neighbour', 'neighbour', $authorId, $rating]);
        $neighbour = (int) $this->db->lastInsertId();
        $this->db->query('INSERT INTO chapters (story_id, position, content, validated, word_count) VALUES (?, 1, ?, 1, ?)',
            [$neighbour, 'one two three four five six seven', 999]);
        $epub = $this->importBook('scoped.epub');
        (new Epub($this->db, $this->uploads))->importFile($epub, null, true);
        $this->assertSame(999, (int) $this->db->one('SELECT word_count FROM stories WHERE id = ?', [$neighbour])['word_count'],
            'the SUM UPDATE carries the story WHERE: the neighbour row stays untouched');
        $chapters = $this->db->all('SELECT word_count FROM chapters WHERE story_id = (SELECT id FROM stories WHERE slug = ?)', ['stamped-title']);
        $this->assertSame(array_sum(array_map(static fn (array $c): int => (int) $c['word_count'], $chapters)),
            (int) $this->db->one("SELECT word_count FROM stories WHERE slug = 'stamped-title'")['word_count'],
            'the imported story still sums its own chapters');
    }

    /** Finding: itemrefs carrying linear="no" are EPUB auxiliary content
     *  (FanFicFare's title_page/log_page) and a second itemref to one
     *  manifest item imported the chapter twice; both skip with a counted
     *  note and the distinct linear chapters land in spine order. */
    public function test_linear_no_and_duplicate_spine_itemrefs_skip_with_counted_notes(): void
    {
        $this->member('realauthor');
        $opf = '<?xml version="1.0"?><package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="bookid">'
            . '<metadata xmlns:dc="http://purl.org/dc/elements/1.1/">'
            . '<dc:title>Stamped Title</dc:title><dc:creator>realauthor</dc:creator>'
            . '<dc:description>Spine shape fixture.</dc:description><dc:language>en</dc:language></metadata>'
            . '<manifest>'
            . '<item id="ch1" href="Text/ch1.xhtml" media-type="application/xhtml+xml"/>'
            . '<item id="ch2" href="Text/ch2.xhtml" media-type="application/xhtml+xml"/>'
            . '<item id="ch3" href="Text/ch3.xhtml" media-type="application/xhtml+xml"/>'
            . '<item id="aux" href="Text/aux.xhtml" media-type="application/xhtml+xml"/>'
            . '</manifest>'
            . '<spine><itemref idref="ch1"/><itemref idref="ch2"/><itemref idref="ch2"/>'
            . '<itemref idref="aux" linear="no"/><itemref idref="ch3"/></spine></package>';
        $epub = $this->importBook('spine-shape.epub', [], [
            'OEBPS/content.opf' => $opf,
            'OEBPS/Text/aux.xhtml' => '<html xmlns="http://www.w3.org/1999/xhtml"><head><title>aux</title></head>'
                . '<body><h2>aux</h2><p>Auxiliary page.</p></body></html>',
        ]);
        $importer = new Epub($this->db, $this->uploads);
        $importer->importFile($epub, null, true);
        $rep = $importer->lastReport();
        $this->assertSame('imported', $rep['status']);
        $this->assertSame(3, $rep['chapters'], 'the duplicate and the linear=no itemref import once each');
        $this->assertContains('linear="no" itemrefs skipped: 1', $rep['notes']);
        $this->assertContains('duplicate spine itemrefs skipped: 1', $rep['notes']);
        $this->assertSame(['ch1', 'ch2', 'ch3'],
            array_column($this->db->all('SELECT title FROM chapters WHERE story_id = ? ORDER BY position', [$rep['storyId']]), 'title'),
            'the distinct linear chapters land in spine order');
    }

    /** The FanFicFare OPF shape: title_page and log_page as DISTINCT manifest
     *  items ahead of the real chapters, every itemref at linear="yes" (the
     *  way writer_epub.py writes them). $titleId/$logId set the manifest
     *  id casing. */
    private function fanficfareOpf(string $titleId = 'title_page', string $logId = 'log_page'): string
    {
        return '<?xml version="1.0"?><package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="bookid">'
            . '<metadata xmlns:dc="http://purl.org/dc/elements/1.1/">'
            . '<dc:title>Stamped Title</dc:title><dc:creator>realauthor</dc:creator>'
            . '<dc:description>FanFicFare shape fixture.</dc:description><dc:language>en</dc:language></metadata>'
            . '<manifest>'
            . '<item id="' . $titleId . '" href="titlepage.xhtml" media-type="application/xhtml+xml"/>'
            . '<item id="' . $logId . '" href="log_page.xhtml" media-type="application/xhtml+xml"/>'
            . '<item id="ch1" href="Text/ch1.xhtml" media-type="application/xhtml+xml"/>'
            . '<item id="ch2" href="Text/ch2.xhtml" media-type="application/xhtml+xml"/>'
            . '</manifest>'
            . '<spine><itemref idref="' . $titleId . '" linear="yes"/><itemref idref="' . $logId . '" linear="yes"/>'
            . '<itemref idref="ch1" linear="yes"/><itemref idref="ch2" linear="yes"/></spine></package>';
    }

    /** An override pair: the upstream front matter pages themselves, each
     *  carrying exactly what writer_epub.py dumps there (title + byline +
     *  summary on the title page, the update log list on the log page). */
    private function fanficfarePages(): array
    {
        return [
            'OEBPS/titlepage.xhtml' => '<html xmlns="http://www.w3.org/1999/xhtml"><head><title>Title Page</title></head>'
                . '<body><h2>Stamped Title</h2><p>by realauthor</p><p>The summary dump lives here.</p></body></html>',
            'OEBPS/log_page.xhtml' => '<html xmlns="http://www.w3.org/1999/xhtml"><head><title>Update Log</title></head>'
                . '<body><h2>Update Log</h2><p>Published: 2026-01-01.</p></body></html>',
        ];
    }

    /** Finding: the real FanFicFare epub writer emits title_page and
     *  log_page as DISTINCT manifest items with every itemref at
     *  linear="yes", so neither the linear=no guard nor the duplicate-path
     *  guard ever saw them: the title page imported as chapter 1 and the
     *  update log as chapter 2. The skip is the manifest idref fingerprint
     *  ('title_page', 'log_page'), with 'titlepage' kept as a legacy alias;
     *  each skip counted in one note. */
    public function test_fanficfare_front_matter_idrefs_skip_with_a_counted_note(): void
    {
        $this->member('realauthor');
        $epub = $this->importBook('fanficfare.epub', ['chapters' => 2], [
            'OEBPS/content.opf' => $this->fanficfareOpf(),
        ] + $this->fanficfarePages());
        $importer = new Epub($this->db, $this->uploads);
        $importer->importFile($epub, null, true);
        $rep = $importer->lastReport();
        $this->assertSame('imported', $rep['status']);
        $this->assertSame(2, $rep['chapters'], 'the title page and the update log import as zero chapters');
        $this->assertContains('FanFicFare front matter pages skipped: 2', $rep['notes']);
        $this->assertSame(['ch1', 'ch2'],
            array_column($this->db->all('SELECT title FROM chapters WHERE story_id = ? ORDER BY position', [$rep['storyId']]), 'title'),
            'only the real chapters import, in spine order');
    }

    /** The fingerprint matches the upstream idref convention case
     *  insensitively and exactly: a variant casing still skips, while a
     *  chapter whose TITLE reads "Title Page" is untouched prose. */
    public function test_the_front_matter_fingerprint_matches_the_idref_case_insensitively(): void
    {
        $this->member('realauthor');
        $epub = $this->importBook('fanficfare-case.epub', ['chapters' => 2], [
            'OEBPS/content.opf' => $this->fanficfareOpf('Title_Page', 'LOG_PAGE'),
        ] + $this->fanficfarePages());
        $importer = new Epub($this->db, $this->uploads);
        $importer->importFile($epub, null, true);
        $rep = $importer->lastReport();
        $this->assertSame('imported', $rep['status']);
        $this->assertSame(2, $rep['chapters']);
        $this->assertContains('FanFicFare front matter pages skipped: 2', $rep['notes']);
    }

    /** Finding: the /u whitespace collapse returns null on invalid UTF-8 and
     *  the old cast silently emptied the summary. loadXML refuses invalid
     *  bytes on the wire, so the only way they reach the pipeline is a
     *  fabricated DOM text node; readMetadata runs via reflection. */
    public function test_a_summary_with_invalid_utf8_bytes_still_collapses(): void
    {
        $doc = new \DOMDocument();
        $doc->loadXML('<package xmlns:dc="http://purl.org/dc/elements/1.1/"><metadata><dc:description/></metadata></package>');
        $desc = $doc->getElementsByTagNameNS('http://purl.org/dc/elements/1.1/', 'description')->item(0);
        $desc->appendChild(new \DOMText("Caf\xe9 <b>&</b> cr\xe8me \xFF garbage"));
        $meta = (new \ReflectionMethod(Epub::class, 'readMetadata'))->invoke(new Epub($this->db, $this->uploads), $doc);
        $this->assertSame("Caf\xe9 & cr\xe8me \xFF garbage", $meta['summary'], 'invalid UTF-8 never empties the summary');
    }

    private function page(string $body): string
    {
        return '<html xmlns="http://www.w3.org/1999/xhtml"><head><title>t</title></head><body>' . $body . '</body></html>';
    }

    public function test_a_small_entry_costs_its_own_size_in_memory_not_the_per_entry_cap(): void
    {
        $epub = $this->importBook('small.epub');
        $importer = new Epub($this->db, $this->uploads);
        $importer->inspect($epub);
        $held = [];
        $before = memory_get_usage();
        for ($n = 0; $n < 40; $n++) {
            $held[] = $importer->readEntry(0);
        }
        $this->assertLessThan(8 * 1024 * 1024, memory_get_usage() - $before, 'forty small reads held at once stay far under one 16 MiB buffer each');
        $this->assertCount(40, $held);
    }

    public function test_reading_the_spine_twice_counts_its_bytes_once_against_the_archive_cap(): void
    {
        $this->member('realauthor');
        $chapter = static fn (int $n): string => '<html xmlns="http://www.w3.org/1999/xhtml"><head><title>c</title></head><body><h2>Chapter ' . $n . '</h2><p>'
            . trim(str_repeat('word ', 40000)) . '</p></body></html>';
        $docs = ['OEBPS/Text/ch1.xhtml' => $chapter(1), 'OEBPS/Text/ch2.xhtml' => $chapter(2), 'OEBPS/Text/ch3.xhtml' => $chapter(3)];
        $spineBytes = array_sum(array_map('strlen', $docs));
        $epub = $this->importBook('twice.epub', [], $docs);
        $importer = new Epub($this->db, $this->uploads);
        $importer->importFile($epub, null, false);
        $total = (new \ReflectionProperty($importer, 'actualTotal'))->getValue($importer);
        // The importer looks at every spine document once to tell a Project
        // Gutenberg book from any other, then reads them again to convert.
        // Counting both passes would refuse an honest book at half the cap.
        $this->assertLessThan((int) ($spineBytes * 1.5), $total);
        $this->assertGreaterThanOrEqual($spineBytes, $total);
    }

    public function test_a_project_gutenberg_book_imports_without_licence_title_page_or_contents(): void
    {
        $this->member('realauthor');
        $prose = static fn (string $w, int $n): string => '<p>' . trim(str_repeat($w . ' ', $n)) . '</p>';
        $header = '<section class="pg-boilerplate pgheader header" id="pg-header"><h2>The Project Gutenberg eBook of Stamped Title</h2>'
            . '<div id="pg-start-separator"><span>*** START OF THE PROJECT GUTENBERG EBOOK STAMPED TITLE ***</span></div></section>';
        $footer = '<section class="pg-boilerplate pgheader footer" id="pg-footer"><h2>THE FULL PROJECT GUTENBERG LICENSE</h2><p>Terms of use and redistribution.</p></section>';
        $epub = $this->importBook('gutenberg.epub', [], [
            'OEBPS/Text/ch1.xhtml' => $this->page($header . '<h1>Stamped Title</h1><h2>by Real Author</h2><h2>Contents</h2><p>'
                . '<a class="pginternal" href="a#1">CHAPTER I</a> <a class="pginternal" href="a#2">CHAPTER II</a> <a class="pginternal" href="a#3">CHAPTER III</a> '
                . '<a class="pginternal" href="a#4">CHAPTER IV</a> <a class="pginternal" href="a#5">CHAPTER V</a></p>'),
            'OEBPS/Text/ch2.xhtml' => $this->page('<h2>CHAPTER I</h2>' . $prose('one', 150) . '<h2>CHAPTER II</h2><p>Roses are red,<br/>violets are blue.</p>' . $prose('two', 150)),
            'OEBPS/Text/ch3.xhtml' => $this->page('<h2>CHAPTER III</h2>' . $prose('three', 150) . $footer),
        ]);
        $importer = new Epub($this->db, $this->uploads);
        $importer->importFile($epub, null, true);
        $rep = $importer->lastReport();
        $this->assertSame('imported', $rep['status']);
        $this->assertSame(3, $rep['chapters'], 'three chapters from three documents that do not line up with them');
        $this->assertContains('Project Gutenberg front and back matter removed (1 passages)', $rep['notes']);
        $chapters = $this->db->all('SELECT title, content FROM chapters WHERE story_id = ? ORDER BY position', [$rep['storyId']]);
        $this->assertSame(['CHAPTER I', 'CHAPTER II', 'CHAPTER III'], array_column($chapters, 'title'));
        $all = implode("\n", array_column($chapters, 'content'));
        foreach (['Gutenberg', 'LICENSE', 'Terms of use', 'Real Author', 'Contents', 'Stamped Title'] as $gone) {
            $this->assertStringNotContainsString($gone, $all);
        }
        $this->assertStringContainsString("Roses are red,  \nviolets are blue.", $chapters[1]['content'], 'a verse line break survives as a markdown hard break');
        $this->assertStringContainsString("Roses are red,<br>\nviolets are blue.", \App\Markdown::render($chapters[1]['content']));
    }

    public function test_a_book_from_anywhere_else_still_imports_one_chapter_per_document(): void
    {
        $this->member('realauthor');
        $epub = $this->importBook('plain.epub', ['chapters' => 2], [
            'OEBPS/Text/ch1.xhtml' => $this->page('<h2>Contents</h2><p>A chapter that happens to be called Contents.</p>'),
            'OEBPS/Text/ch2.xhtml' => $this->page('<h2>Morning</h2><p>First scene.</p><h2>Evening</h2><p>Second scene, with a nod to Project Gutenberg.</p>'),
        ]);
        $importer = new Epub($this->db, $this->uploads);
        $importer->importFile($epub, null, true);
        $rep = $importer->lastReport();
        $this->assertSame(2, $rep['chapters'], 'no splitting and no dropping without the Gutenberg header');
        $chapters = $this->db->all('SELECT title, content FROM chapters WHERE story_id = ? ORDER BY position', [$rep['storyId']]);
        $this->assertSame(['Contents', 'Morning'], array_column($chapters, 'title'));
        $this->assertStringContainsString('Evening', $chapters[1]['content']);
        $this->assertStringContainsString('Second scene', $chapters[1]['content']);
    }
}
