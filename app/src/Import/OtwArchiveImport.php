<?php // app/src/Import/OtwArchiveImport.php
namespace App\Import;
use Kip\Database;

/** Imports a bundle written by resources/otwarchive-export.php. One
 *  transaction wraps the whole pass (dry-run rolls it back), and a second run
 *  is idempotent through import_map.
 *
 *  The privacy rules are enforced here as well as in the exporter: an
 *  anonymous work belongs to a locked placeholder account and nothing on it
 *  points back to its creators, withheld comments are refused whatever
 *  the bundle holds, and a private bookmark never becomes a public favorite. */
final class OtwArchiveImport
{
    private const ANONYMOUS_COMMENTER = 'Anonymous Creator';

    /** manifest table => [import_map table, report label] */
    private const VERIFY = [
        'users' => 'otw_user', 'works' => 'otw_work', 'chapters' => 'otw_chapter', 'creatorships' => null, 'taggings' => null,
        'series' => 'otw_series', 'serial_works' => 'otw_serial_work', 'comments' => 'otw_comment', 'kudos' => 'otw_kudo',
        'bookmarks' => 'otw_favorite', 'admin_posts' => 'otw_post',
        'gifts' => null, 'private_bookmarks' => 'otw_private_bookmark', 'collection_items' => 'otw_collection_item',
        'subscriptions' => ['otw_follow', 'otw_subscription'], // members; works and series
    ];

    private Report $report;
    private int $runId = 0;
    private int $placeholder = 0;
    private int $passwordsMaybe = 0;
    /** @var array<string, int> */
    private array $counts = [];
    /** @var array<int, true> anonymous work ids */
    private array $anonWorks = [];
    /** @var array<int, list<int>> source work id => approved creator user ids */
    private array $workCreators = [];
    /** @var array<int, list<int>> source series id => approved creator user ids */
    private array $seriesCreators = [];
    /** @var array<string, array<int, array<int, string>>> 'Work'|'Series' => source id => source user id => pseud credited */
    private array $credited = [];
    /** @var array<int, int> source user id => users.id */
    private array $users = [];
    /** @var array<int, int> source work id => stories.id */
    private array $stories = [];
    /** @var array<int, int> source series id => series.id */
    private array $series = [];
    /** @var array<int, array{public: bool, hidden: bool, endnotes: string}> stories created by this run, by source work id */
    private array $created = [];
    /** @var array<int, int> source chapter id => chapters.id */
    private array $chapters = [];

    public function __construct(
        private Database $db,
        private BundleReader $reader,
        private string $mode, // 'dry-run' | 'commit'
        private array $config = [],
    ) {}

    public function run(): string
    {
        if (($this->reader->manifest()['source'] ?? null) !== 'otwarchive') {
            throw new \RuntimeException('not an otwarchive export: build the bundle with resources/otwarchive-export.php');
        }
        // Source ids are local to one archive. Only the same bundle can
        // safely reuse this import's identity and ownership mappings.
        $optionsHash = sha1('otwarchive-v1:' . hash_file('sha256', $this->reader->bundlePath()));
        Runs::assertMigrated($this->db);
        // Every run saves a copy, and only the one from just before the first
        // successful import is free of it without losing more than needed.
        // Copies are named in local time; started_at is UTC.
        $first = $this->db->one("SELECT started_at FROM import_runs WHERE importer = 'otwarchive' AND status = 'committed' ORDER BY id LIMIT 1");
        $stamp = date('Ymd-His', (int) strtotime((string) ($first['started_at'] ?? 'now')));
        Runs::assertOptionsCompatible($this->db, 'otwarchive', $optionsHash,
            "this site already holds an import from a different export file; refusing to mix the two. To use a newer export, import it into a fresh site, or put this site back to how it was before that import: keep a copy of the current database, then restore the pre-import-*.sqlite copy dated {$stamp} or just before, saved beside the bundle you imported. Anything added since then is lost");
        $this->report = new Report();
        $sync = null;
        if ($this->mode === 'commit') {
            $snapshot = dirname($this->reader->bundlePath()) . '/pre-import-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.sqlite';
            $this->db->query('VACUUM INTO ?', [$snapshot]);
            $sync = (int) $this->db->one('PRAGMA synchronous')['synchronous'];
            $this->db->exec('PRAGMA synchronous = OFF');
        }
        $this->db->begin();
        try {
            $this->runId = Runs::newRun($this->db, 'otwarchive', $optionsHash);
            $this->readCreators();
            $this->passUsers();
            $this->passWorks();
            $this->passChapters();
            $this->finishStories();
            $this->passSeries();
            $this->passComments();
            $this->passKudosAndBookmarks();
            $this->passNews();
            $this->passGifts();
            $this->passPrivateBookmarks();
            $this->passRecommendations();
            $this->passCollections();
            $this->passSubscriptions();
            if ($this->mode === 'dry-run') {
                $out = $this->renderReport() . $this->verify();
                $this->db->rollBack();
                return $out . "dry-run: nothing written\n";
            }
            $this->db->commit();
            if ($sync !== null) $this->db->exec("PRAGMA synchronous = {$sync}");
            Runs::finishRun($this->db, $this->runId);
            \App\StaticCache\Builder::build($this->config, $this->config['static_cache']['dir'] ?? dirname(__DIR__, 3) . '/public/cache');
            return $this->renderReport() . $this->verify()
                . "snapshot: see pre-import-*.sqlite next to the export; restore = copy it over the DB\n";
        } catch (\Throwable $e) {
            if ($this->db->transactionDepth() > 0) $this->db->rollBack();
            if ($sync !== null) $this->db->exec("PRAGMA synchronous = {$sync}");
            throw $e;
        }
    }

    /** @return \Generator<int, array> */
    private function rows(string $table): \Generator
    {
        foreach ($this->reader->rows() as $r) {
            if ($r['table'] === $table) yield $r['row'];
        }
    }

    private function readCreators(): void
    {
        foreach ($this->rows('work') as $w) {
            if (!empty($w['anon'])) $this->anonWorks[(int) $w['id']] = true;
        }
        foreach ($this->rows('creator') as $c) {
            if (array_key_exists('approved', $c) && empty($c['approved'])) continue;
            if (isset($c['pseud'])) $this->credited[(string) $c['creation_type']][(int) $c['creation_id']][(int) $c['user_id']] ??= (string) $c['pseud'];
            if ($c['creation_type'] === 'Work') $this->workCreators[(int) $c['creation_id']][] = (int) $c['user_id'];
            elseif ($c['creation_type'] === 'Series') $this->seriesCreators[(int) $c['creation_id']][] = (int) $c['user_id'];
        }
    }

    private function isOwnAnonymousWork(int $workId, int $userId): bool
    {
        return isset($this->anonWorks[$workId]) && in_array($userId, $this->workCreators[$workId] ?? [], true);
    }

    private function passUsers(): void
    {
        $this->placeholder = $this->placeholder();
        // an account that wrote something signed and public may post again
        $hidden = $named = [];
        foreach ($this->rows('work') as $w) {
            if (!empty($w['anon'])) continue;
            $id = (int) $w['id'];
            foreach ($this->workCreators[$id] ?? [] as $u) {
                if (!empty($w['hidden_by_admin'])) $hidden[$u] = true;
                elseif (!empty($w['posted']) && empty($w['unrevealed'])) $named[$u] = true;
            }
        }
        foreach ($this->rows('user') as $u) {
            $source = (int) $u['id'];
            if (($mapped = $this->mappedId('otw_user', (string) $source)) !== null) {
                $this->users[$source] = $mapped;
                $this->report->alreadyMapped++;
                continue;
            }
            $login = (string) $u['login'];
            $email = strtolower(trim((string) $u['email']));
            $existing = $email === '' ? null : $this->db->one('SELECT id, penname FROM users WHERE lower(email) = lower(?)', [$email]);
            if ($existing !== null) {
                $id = (int) $existing['id'];
                $this->report->drop('duplicate email (merged into the existing account)');
            } else {
                if ($email === '') {
                    $email = "otw-{$source}@otw-import.invalid";
                    $this->report->drop('account without an email (placeholder address, fix it)');
                }
                $id = $this->insertUser($u, $email, isset($named[$source]) && !isset($hidden[$source]));
            }
            $this->users[$source] = $id;
            $this->record('otw_user', (string) $source, 'users', $id);
            $extra = array_map('strval', (array) ($u['pseuds'] ?? []));
            // A new account already answers to the source pen name; an existing
            // one keeps its own, so every source name it lacks becomes a pseud.
            $this->addPseuds($id, $extra, (array) ($u['pseud_about'] ?? []),
                (string) ($existing !== null ? $existing['penname'] : $u['penname']));
            if ($login !== '') {
                $this->redirect('/users/' . rawurlencode($login), 'user', $id);
                foreach (array_unique([...$extra, (string) $u['penname']]) as $pseud) {
                    $this->redirect('/users/' . rawurlencode($login) . '/pseuds/' . rawurlencode((string) $pseud), 'user', $id);
                }
            }
        }
    }

    /** Imported names skip the settings form's limits: the source already published them. */
    private function addPseuds(int $userId, array $names, array $about, string $penname): void
    {
        foreach ($names as $name) {
            if (trim($name) === '' || mb_strtolower($name) === mb_strtolower($penname)) continue;
            $this->db->query('INSERT OR IGNORE INTO pseuds (user_id, name, description, created_at) VALUES (?, ?, ?, ?)',
                [$userId, $name, OtwArchiveMapper::plain($about[$name] ?? ''), gmdate('c')]);
        }
    }

    /** The pseud a work or series was credited to; null means the pen name. */
    private function pseudId(int $userId, ?string $name): ?int
    {
        if ($name === null) return null;
        $row = $this->db->one('SELECT id FROM pseuds WHERE user_id = ? AND name = ?', [$userId, $name]);
        return $row === null ? null : (int) $row['id'];
    }

    private function insertUser(array $u, string $email, bool $author): int
    {
        $base = trim((string) $u['penname']) !== '' ? trim((string) $u['penname']) : (string) $u['login'];
        $penname = $this->freePenname($base);
        if ($penname !== $base) $this->report->drop('penname already taken (numbered; the owner can rename it)');
        // the shared account every deleted OTW user's works move to
        $orphan = $u['login'] === 'orphan_account';
        $locked = !empty($u['banned']) || $orphan;
        $hash = $locked ? null : ($u['bcrypt'] ?? null);
        if ($hash !== null) {
            $this->report->passwordBcrypt++;
            if (($u['password_state'] ?? '') === 'maybe') $this->passwordsMaybe++;
        } else {
            $this->report->passwordOther++;
        }
        $confirmed = OtwArchiveMapper::date($u['confirmed_at'] ?? null);
        $created = OtwArchiveMapper::date($u['created_at'] ?? null, gmdate('c'));
        // '!' matches no password; the carried hash upgrades at first sign-in
        $this->db->query('INSERT INTO users (email, password_hash, penname, legacy_bcrypt, role, bio, is_locked, created_at, email_verified_at, approved_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$email, '!' . bin2hex(random_bytes(24)), $penname, $hash, $author && !$locked ? 'validated_author' : 'member',
             OtwArchiveMapper::prose($u['about'] ?? ''), $locked ? 1 : 0, $created, $confirmed, $confirmed ?? $created]);
        $id = (int) $this->db->lastInsertId();
        $this->profileSlug($id, $penname);
        $this->counts['users'] = ($this->counts['users'] ?? 0) + 1;
        if ($locked) $this->report->drop('sign-in rights for banned, suspended, or orphan account (imported locked)');
        return $id;
    }

    private function freePenname(string $base): string
    {
        $penname = $base;
        for ($n = 2; $this->db->one('SELECT 1 AS x FROM users WHERE penname = ? COLLATE NOCASE', [$penname]) !== null; $n++) {
            $penname = "{$base} ({$n})";
        }
        return $penname;
    }

    /** Not UserRepository::backfillProfileSlug: pennames in non-Latin scripts
     *  all reduce to the same slug, past its 50 tries. */
    private function profileSlug(int $userId, string $penname): void
    {
        $this->db->query('UPDATE users SET profile_slug = ? WHERE id = ?',
            [$this->slug('users', 'profile_slug', \App\Slug::make($penname, 'member'), $userId), $userId]);
    }

    private function slug(string $table, string $column, string $base, int $suffix): string
    {
        // A moved author's address redirects away, so no imported member takes it.
        $taken = fn(string $s): bool => $this->db->one("SELECT 1 AS x FROM {$table} WHERE {$column} = ?", [$s]) !== null
            || ($table === 'users' && $this->db->one("SELECT 1 AS x FROM moved_addresses WHERE kind = 'author' AND source = ?", [$s]) !== null);
        if (!$taken($base)) return $base;
        $slug = "{$base}-{$suffix}";
        for ($n = 2; $taken($slug); $n++) $slug = "{$base}-{$suffix}-{$n}";
        return $slug;
    }

    /** The owner of anonymous and unclaimed works: locked, so it has no
     *  profile page and nobody can sign in to it. Found again through
     *  import_map, never by name: a real member may be called Anonymous. */
    private function placeholder(): int
    {
        if (($id = $this->mappedId('otw_placeholder', '1')) !== null) return $id;
        $penname = $this->freePenname('Anonymous');
        $now = gmdate('c');
        $this->db->query("INSERT INTO users (email, password_hash, penname, role, is_locked, created_at, email_verified_at, approved_at)
            VALUES (?, ?, ?, 'member', 1, ?, ?, ?)",
            ['otw-anonymous@otw-import.invalid', '!' . bin2hex(random_bytes(24)), $penname, $now, $now, $now]);
        $id = (int) $this->db->lastInsertId();
        $this->profileSlug($id, $penname);
        $this->record('otw_placeholder', '1', 'users', $id);
        return $id;
    }

    private function passWorks(): void
    {
        $tags = [];
        foreach ($this->rows('tag') as $t) $tags[(int) $t['id']] = $t;
        $fandoms = [];
        foreach ($this->rows('tag_fandom') as $f) $fandoms[(int) $f['tag_id']] ??= (int) $f['fandom_id'];
        $taggings = [];
        foreach ($this->rows('tagging') as $g) $taggings[(int) $g['work_id']][] = (int) $g['tag_id'];

        foreach ($this->rows('work') as $w) {
            $source = (int) $w['id'];
            if (!empty($w['spam'])) { $this->report->reject('spam work'); continue; }
            $mapped = $this->mappedId('otw_work', (string) $source);
            $anon = isset($this->anonWorks[$source]);
            $creators = $credit = [];
            if (!$anon) {
                foreach ($this->workCreators[$source] ?? [] as $u) {
                    if (!isset($this->users[$u])) continue;
                    $creators[$this->users[$u]] = true;
                    $credit[$this->users[$u]] ??= $this->credited['Work'][$source][$u] ?? null;
                }
                $this->counts['creatorships'] = ($this->counts['creatorships'] ?? 0) + count($this->workCreators[$source] ?? []);
            }
            $this->counts['taggings'] = ($this->counts['taggings'] ?? 0) + count($taggings[$source] ?? []);
            if ($mapped !== null) {
                $this->stories[$source] = $mapped;
                $this->report->alreadyMapped++;
                continue;
            }
            $creators = array_keys($creators);
            if ($anon) $this->report->drop('creator credits on anonymous work (owned by the locked Anonymous account)');
            elseif ($creators === []) $this->report->drop('credit on work without approved creators (owned by the locked Anonymous account)');

            $hidden = !empty($w['hidden_by_admin']);
            $public = !$hidden && !empty($w['posted']) && empty($w['unrevealed']);
            if ($hidden) $this->report->drop('public access to work hidden by an admin (in the moderation queue)');
            elseif (!empty($w['unrevealed'])) $this->report->drop('public access to unrevealed work (imported as a draft)');
            elseif (!$public) $this->report->drop('public access to unposted work (imported as a draft)');

            $mine = [];
            foreach ($taggings[$source] ?? [] as $tagId) {
                // a synonym lands on the tag it was merged into
                for ($seen = []; isset($tags[$tagId]['merger_id'], $tags[(int) $tags[$tagId]['merger_id']]) && !isset($seen[$tagId]);) {
                    $seen[$tagId] = true;
                    $tagId = (int) $tags[$tagId]['merger_id'];
                }
                if (isset($tags[$tagId])) $mine[$tagId] = $tags[$tagId];
            }
            $names = static fn(string $type): array => array_values(array_map(static fn($t) => (string) $t['name'],
                array_filter($mine, static fn($t) => $t['type'] === $type)));

            $title = OtwArchiveMapper::plain($w['title'] ?? null, 'Untitled');
            $createdAt = OtwArchiveMapper::date($w['created_at'] ?? null, gmdate('c'));
            $pseud = isset($creators[0]) ? $this->pseudId($creators[0], $credit[$creators[0]]) : null;
            $this->db->query('INSERT INTO stories (title, slug, summary, notes, author_id, rating_id, completed, validated, is_draft, is_restricted, language, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
                $title, $this->slug('stories', 'slug', \App\Slug::make($title), $source),
                OtwArchiveMapper::plain($w['summary'] ?? ''), OtwArchiveMapper::prose($w['notes'] ?? ''),
                $creators[0] ?? $this->placeholder, $this->ratingId(OtwArchiveMapper::rating($names('Rating'))),
                empty($w['complete']) ? 0 : 1, $public ? 1 : 0, $public || $hidden ? 0 : 1, empty($w['restricted']) ? 0 : 1,
                OtwArchiveMapper::language($w['language'] ?? null), $createdAt, OtwArchiveMapper::date($w['revised_at'] ?? null, $createdAt),
            ]);
            $story = (int) $this->db->lastInsertId();
            $this->stories[$source] = $story;
            if ($pseud !== null) $this->db->query('UPDATE stories SET pseud_id = ? WHERE id = ?', [$pseud, $story]);
            $this->record('otw_work', (string) $source, 'stories', $story);
            $this->created[$source] = ['public' => $public, 'hidden' => $hidden, 'endnotes' => OtwArchiveMapper::prose($w['endnotes'] ?? '')];
            $this->counts['works'] = ($this->counts['works'] ?? 0) + 1;
            $this->redirect("/works/{$source}", 'story', $story);
            foreach (array_slice($creators, 1) as $u) {
                $this->db->query('INSERT OR IGNORE INTO coauthors (story_id, user_id, pseud_id) VALUES (?, ?, ?)', [$story, $u, $this->pseudId($u, $credit[$u])]);
            }

            foreach ($mine as $tag) {
                $type = OtwArchiveMapper::tagType((string) $tag['type']);
                if ($type !== null) $this->db->query('INSERT OR IGNORE INTO story_tags (story_id, tag_id) VALUES (?, ?)', [$story, $this->tagId($type, (string) $tag['name'])]);
            }
            $first = null;
            foreach ($names('Fandom') as $name) {
                $category = $this->categoryId($name);
                $first ??= $category;
                $this->db->query('INSERT OR IGNORE INTO story_categories (story_id, category_id) VALUES (?, ?)', [$story, $category]);
            }
            foreach ($mine as $tagId => $tag) {
                if ($tag['type'] !== 'Character') continue;
                $fandom = $tags[$fandoms[$tagId] ?? 0]['name'] ?? null;
                $category = $fandom !== null ? $this->categoryId((string) $fandom) : ($first ?? $this->categoryId('Uncategorized'));
                $this->db->query('INSERT OR IGNORE INTO story_characters (story_id, character_id) VALUES (?, ?)', [$story, $this->characterId($category, (string) $tag['name'])]);
            }
        }
    }

    private function passChapters(): void
    {
        foreach ($this->rows('chapter') as $c) {
            $source = (int) $c['id'];
            $work = (int) $c['work_id'];
            if (($story = $this->stories[$work] ?? null) === null) { $this->report->drop('chapter of a work that did not import'); continue; }
            if (($mapped = $this->mappedId('otw_chapter', (string) $source)) !== null) {
                $this->chapters[$source] = $mapped;
                $this->report->alreadyMapped++;
                continue;
            }
            $html = $this->reader->storyFile($work, $source);
            if ($html === null) throw new \RuntimeException("missing text for chapter {$source}");
            $parent = $this->created[$work] ?? null;
            $public = $parent['public'] ?? ($this->db->one('SELECT validated FROM stories WHERE id = ?', [$story])['validated'] == 1);
            $hidden = !empty($c['hidden_by_admin']);
            // an unrevealed or unposted work: every chapter is a draft, so
            // publishing one is what publishes the story
            $draftStory = $parent !== null && !$parent['public'] && !$parent['hidden'];
            $draft = $draftStory || empty($c['posted']) || ($hidden && !$public);
            $position = (int) $this->db->one('SELECT COALESCE(MAX(position), 0) + 1 p FROM chapters WHERE story_id = ?', [$story])['p'];
            $content = OtwArchiveMapper::prose($html);
            $created = OtwArchiveMapper::date($c['created_at'] ?? null, gmdate('c'));
            // publish_at stays NULL: a date there releases the chapter by itself
            $this->db->query('INSERT INTO chapters (story_id, position, title, notes_before, content, notes_after, validated, is_draft, word_count, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
                $story, $position, OtwArchiveMapper::plain($c['title'] ?? null, "Chapter {$position}"),
                implode("\n\n", array_filter([OtwArchiveMapper::prose($c['summary'] ?? ''), OtwArchiveMapper::prose($c['notes'] ?? '')])),
                $content, OtwArchiveMapper::prose($c['endnotes'] ?? ''),
                $public && !$draft && !$hidden ? 1 : 0, $draft ? 1 : 0, \App\Markdown::wordCount($content), $created, $created,
            ]);
            $id = (int) $this->db->lastInsertId();
            $this->chapters[$source] = $id;
            $this->record('otw_chapter', (string) $source, 'chapters', $id);
            $this->counts['chapters'] = ($this->counts['chapters'] ?? 0) + 1;
            $this->redirect("/works/{$work}/chapters/{$source}", 'story', $story);
        }
    }

    private function finishStories(): void
    {
        foreach ($this->stories as $work => $story) {
            $new = $this->created[$work] ?? null;
            if ($new !== null && $new['public']
                && $this->db->one('SELECT 1 AS x FROM chapters WHERE story_id = ? AND validated = 1', [$story]) === null) {
                $this->db->query('UPDATE stories SET validated = 0, is_draft = 1 WHERE id = ?', [$story]);
                $this->db->query('UPDATE chapters SET is_draft = 1 WHERE story_id = ?', [$story]);
                $this->report->drop('public access to work with no visible chapter (imported as a draft)');
            }
            if ($new !== null && $new['endnotes'] !== '') {
                $last = $this->db->one('SELECT id, notes_after FROM chapters WHERE story_id = ? ORDER BY validated DESC, position DESC LIMIT 1', [$story]);
                if ($last !== null) {
                    $this->db->query('UPDATE chapters SET notes_after = ? WHERE id = ?',
                        [trim($last['notes_after'] . "\n\n" . $new['endnotes']), $last['id']]);
                }
            }
            $this->db->query('UPDATE stories SET word_count = (SELECT COALESCE(SUM(word_count), 0) FROM chapters WHERE story_id = ? AND is_draft = 0) WHERE id = ?', [$story, $story]);
        }
    }

    private function passSeries(): void
    {
        $members = $anonymousSeries = [];
        foreach ($this->rows('serial_work') as $m) {
            // an anonymous work in a series would take the series creator's name
            if (isset($this->anonWorks[(int) $m['work_id']])) {
                $anonymousSeries[(int) $m['series_id']] = true;
                continue;
            }
            if (isset($this->stories[(int) $m['work_id']])) $members[(int) $m['series_id']][] = $m;
        }
        foreach ($this->rows('series') as $s) {
            $source = (int) $s['id'];
            $mine = $members[$source] ?? [];
            $id = $this->mappedId('otw_series', (string) $source);
            if ($id === null) {
                if (!empty($s['hidden_by_admin'])) { $this->report->drop('series hidden by an admin'); continue; }
                if (!$this->anyPublic($mine)) { $this->report->drop('series with no public, signed work'); continue; }
                $owner = $pseud = null;
                if (empty($s['has_anon']) && !isset($anonymousSeries[$source])) {
                    foreach ($this->seriesCreators[$source] ?? [] as $u) {
                        if (!isset($this->users[$u])) continue;
                        $owner = $this->users[$u];
                        $pseud = $this->pseudId($owner, $this->credited['Series'][$source][$u] ?? null);
                        break;
                    }
                }
                $title = OtwArchiveMapper::plain($s['title'] ?? null, 'Untitled Series');
                $summary = implode("\n\n", array_filter([OtwArchiveMapper::plain($s['summary'] ?? ''), OtwArchiveMapper::plain($s['notes'] ?? '')]));
                $this->db->query("INSERT INTO series (title, slug, summary, owner_id, membership, created_at) VALUES (?, ?, ?, ?, 'closed', ?)",
                    [$title, $this->slug('series', 'slug', \App\Slug::make($title, 'series'), $source), $summary,
                     $owner ?? $this->placeholder, OtwArchiveMapper::date($s['created_at'] ?? null, gmdate('c'))]);
                $id = (int) $this->db->lastInsertId();
                if ($pseud !== null) $this->db->query('UPDATE series SET pseud_id = ? WHERE id = ?', [$pseud, $id]);
                $this->record('otw_series', (string) $source, 'series', $id);
                $this->redirect("/series/{$source}", 'series', $id);
            }
            $this->series[$source] = $id;
            $creators = count($this->seriesCreators[$source] ?? []);
            $this->counts['creatorships'] = ($this->counts['creatorships'] ?? 0) + min(1, $creators);
            if ($creators > 1) $this->report->drop('series co-creator (a series has one owner here)', $creators - 1);
            foreach ($mine as $m) {
                $key = $source . ':' . (int) $m['work_id'];
                if ($this->mappedId('otw_serial_work', $key) !== null) continue;
                $this->db->query('INSERT INTO series_items (series_id, story_id, position, confirmed) VALUES (?, ?, ?, 1)',
                    [$id, $this->stories[(int) $m['work_id']], (int) $m['position']]);
                $this->record('otw_serial_work', $key, 'series_items', (int) $this->db->lastInsertId());
            }
        }
    }

    private function anyPublic(array $members): bool
    {
        foreach ($members as $m) {
            if ($this->db->one('SELECT 1 AS x FROM stories WHERE id = ? AND validated = 1 AND is_restricted = 0 AND deleted_at IS NULL',
                [$this->stories[(int) $m['work_id']]]) !== null) return true;
        }
        return false;
    }

    private function passComments(): void
    {
        $replyTo = [];
        $landed = [];
        foreach ($this->rows('comment') as $c) {
            $source = (int) $c['id'];
            $replyTo[$source] = isset($c['reply_to']) ? (int) $c['reply_to'] : null;
            if (!empty($c['is_deleted']) || !empty($c['unreviewed']) || !empty($c['spam']) || !empty($c['hidden_by_admin'])
                || (array_key_exists('approved', $c) && empty($c['approved']))) {
                $this->report->drop('withheld comment');
                continue;
            }
            if (($mapped = $this->mappedId('otw_comment', (string) $source)) !== null) { $landed[$source] = $mapped; continue; }
            $work = (int) $c['work_id'];
            $story = $this->stories[$work] ?? null;
            $chapter = $this->chapters[(int) $c['chapter_id']] ?? null;
            if ($story === null || $chapter === null) { $this->report->drop('comment on a chapter that did not import'); continue; }
            $sourceUser = isset($c['user_id']) ? (int) $c['user_id'] : null;
            $user = null;
            $guest = null;
            if (!empty($c['anon_creator']) || ($sourceUser !== null && $this->isOwnAnonymousWork($work, $sourceUser))) {
                $guest = self::ANONYMOUS_COMMENTER;
            } elseif ($sourceUser !== null) {
                $user = $this->users[$sourceUser] ?? null;
                if ($user === null) $guest = 'Deleted account';
            } else {
                $guest = trim((string) ($c['name'] ?? '')) !== '' ? mb_substr(trim((string) $c['name']), 0, 60) : 'Deleted account';
            }
            // replies sit one level under their thread's first visible comment
            $parent = null;
            $up = $replyTo[$source];
            for ($hops = 0; $up !== null && !isset($landed[$up]) && $hops < 100; $hops++) $up = $replyTo[$up] ?? null;
            if ($up === null && $replyTo[$source] !== null && (int) ($c['thread'] ?? 0) !== $source) $up = (int) ($c['thread'] ?? 0);
            if ($up !== null && isset($landed[$up])) {
                $above = $this->db->one('SELECT parent_id FROM reviews WHERE id = ?', [$landed[$up]]);
                $parent = $above['parent_id'] ?? $landed[$up];
                if (($above['parent_id'] ?? null) !== null) $this->report->drop('nested reply (kept, moved up to one level)');
            }
            $this->db->query("INSERT INTO reviews (story_id, chapter_id, user_id, guest_name, body, rating, created_at, parent_id, ip)
                VALUES (?, ?, ?, ?, ?, NULL, ?, ?, '')",
                [$story, $chapter, $user, $guest, OtwArchiveMapper::prose($c['content'] ?? ''),
                 OtwArchiveMapper::date($c['created_at'] ?? null, gmdate('c')), $parent]);
            $landed[$source] = (int) $this->db->lastInsertId();
            $this->record('otw_comment', (string) $source, 'reviews', $landed[$source]);
        }
    }

    private function passKudosAndBookmarks(): void
    {
        foreach ($this->rows('kudo') as $k) {
            $source = (string) (int) $k['id'];
            if ($this->mappedId('otw_kudo', $source) !== null) continue;
            $work = (int) $k['work_id'];
            $sourceUser = isset($k['user_id']) ? (int) $k['user_id'] : null;
            if (($story = $this->stories[$work] ?? null) === null) { $this->report->drop('kudos on a work that did not import'); continue; }
            if ($sourceUser !== null && $this->isOwnAnonymousWork($work, $sourceUser)) continue;
            $user = $sourceUser === null ? null : ($this->users[$sourceUser] ?? null);
            // a guest kudos is unique per (story, ip): the source id stands in
            $added = $this->db->query('INSERT OR IGNORE INTO story_kudos (story_id, user_id, ip, created_at) VALUES (?, ?, ?, ?)',
                [$story, $user, $user === null ? "otw:{$source}" : '', OtwArchiveMapper::date($k['created_at'] ?? null, gmdate('c'))])->rowCount();
            if ($added === 0) { $this->report->drop('repeat kudos from one member'); continue; }
            $this->record('otw_kudo', $source, 'story_kudos', (int) $this->db->lastInsertId());
        }
        $seen = [];
        foreach ($this->rows('favorite') as $f) {
            if (!empty($f['private']) || !empty($f['hidden_by_admin'])) { $this->report->drop('private or hidden bookmark'); continue; }
            $sourceUser = (int) $f['user_id'];
            $target = (int) $f['target_id'];
            $key = "{$sourceUser}:{$f['type']}:{$target}";
            if (isset($seen[$key])) { $this->report->drop('second bookmark of one thing by one member'); continue; }
            if ($this->mappedId('otw_favorite', $key) !== null) continue;
            if ($f['type'] === 'Work' && $this->isOwnAnonymousWork($target, $sourceUser)) continue;
            $column = $f['type'] === 'Series' ? 'series_id' : 'story_id';
            $id = $f['type'] === 'Series' ? ($this->series[$target] ?? null) : ($this->stories[$target] ?? null);
            $user = $this->users[$sourceUser] ?? null;
            if ($id === null || $user === null) { $this->report->drop('bookmark of something that did not import'); continue; }
            $added = $this->db->query("INSERT OR IGNORE INTO favorites (user_id, {$column}, note, created_at) VALUES (?, ?, ?, ?)",
                [$user, $id, OtwArchiveMapper::plain($f['notes'] ?? ''), OtwArchiveMapper::date($f['created_at'] ?? null, gmdate('c'))])->rowCount();
            if ($added === 0) { $this->report->drop('second bookmark of one thing by one member'); continue; }
            $seen[$key] = true;
            $this->record('otw_favorite', $key, 'favorites', (int) $this->db->lastInsertId());
        }
    }

    private function passNews(): void
    {
        foreach ($this->rows('admin_post') as $p) {
            $source = (string) (int) $p['id'];
            if ($this->mappedId('otw_post', $source) !== null) continue;
            $this->db->query('INSERT INTO news (author_id, title, body, published_at) VALUES (NULL, ?, ?, ?)',
                [OtwArchiveMapper::plain($p['title'] ?? null), OtwArchiveMapper::prose($p['content'] ?? ''), OtwArchiveMapper::date($p['created_at'] ?? null, gmdate('c'))]);
            $this->record('otw_post', $source, 'news', (int) $this->db->lastInsertId());
        }
    }

    /** Only stories this run created: a rerun must not undo a later edit. */
    private function passGifts(): void
    {
        $names = [];
        foreach ($this->rows('gift') as $g) {
            $work = (int) $g['work_id'];
            if (!isset($this->stories[$work])) { $this->report->drop('gift on a work that did not import'); continue; }
            $this->counts['gifts'] = ($this->counts['gifts'] ?? 0) + 1;
            $name = OtwArchiveMapper::plain($g['name'] ?? null);
            if ($name !== '' && isset($this->created[$work])) $names[$work][] = $name;
        }
        foreach ($names as $work => $list) {
            $line = implode(', ', $list);
            if (mb_strlen($line) > 120) $this->report->drop('gift recipients past 120 characters (line shortened)');
            $this->db->query('UPDATE stories SET gift_to = ? WHERE id = ?', [mb_substr($line, 0, 120), $this->stories[$work]]);
        }
    }

    /** One private reading list per member: favorites show on public profiles. */
    private function passPrivateBookmarks(): void
    {
        foreach ($this->rows('private_bookmark') as $b) {
            $sourceUser = (int) $b['user_id'];
            $target = (int) $b['target_id'];
            $series = ($b['type'] ?? 'Work') === 'Series';
            $key = $series ? "{$sourceUser}:Series:{$target}" : "{$sourceUser}:{$target}";
            if ($this->mappedId('otw_private_bookmark', $key) !== null) continue;
            if (!$series && $this->isOwnAnonymousWork($target, $sourceUser)) continue;
            $id = $series ? ($this->series[$target] ?? null) : ($this->stories[$target] ?? null);
            $user = $this->users[$sourceUser] ?? null;
            if ($id === null || $user === null) { $this->report->drop('private bookmark of something that did not import'); continue; }
            $list = $this->mappedId('otw_private_list', (string) $sourceUser);
            if ($list === null) {
                $this->db->query('INSERT INTO reading_lists (owner_id, title, slug, is_public) VALUES (?, ?, ?, 0)',
                    [$user, 'Private Bookmarks', $this->slug('reading_lists', 'slug', 'private-bookmarks', $user)]);
                $list = (int) $this->db->lastInsertId();
                $this->record('otw_private_list', (string) $sourceUser, 'reading_lists', $list);
            }
            $note = OtwArchiveMapper::plain($b['notes'] ?? '');
            $at = OtwArchiveMapper::date($b['created_at'] ?? null, gmdate('c'));
            $added = $series
                ? $this->db->query('INSERT OR IGNORE INTO reading_list_series (list_id, series_id, note, added_at) VALUES (?, ?, ?, ?)',
                    [$list, $id, $note, $at])->rowCount()
                : $this->db->query('INSERT OR IGNORE INTO reading_list_items (list_id, story_id, position, note, added_at)
                    VALUES (?, ?, (SELECT COALESCE(MAX(position), 0) + 1 FROM reading_list_items WHERE list_id = ?), ?, ?)',
                    [$list, $id, $list, $note, $at])->rowCount();
            if ($added === 0) { $this->report->drop('second bookmark of one thing by one member'); continue; }
            $this->record('otw_private_bookmark', $key, $series ? 'reading_list_series' : 'reading_list_items', (int) $this->db->lastInsertId());
        }
    }

    /** A public bookmark its owner marked "Rec" is a recommendation, note and all. */
    private function passRecommendations(): void
    {
        foreach ($this->rows('favorite') as $b) {
            if ((int) ($b['rec'] ?? 0) !== 1 || ($b['type'] ?? '') !== 'Work') continue;
            // a recommendation is public: the same refusals as the bookmark pass
            if (!empty($b['private']) || !empty($b['hidden_by_admin'])) continue;
            if ($this->isOwnAnonymousWork((int) $b['target_id'], (int) $b['user_id'])) continue;
            $key = (int) $b['user_id'] . ':' . (int) $b['target_id'];
            if ($this->mappedId('otw_recommendation', $key) !== null) continue;
            $story = $this->stories[(int) $b['target_id']] ?? null;
            $user = $this->users[(int) $b['user_id']] ?? null;
            if ($story === null || $user === null) continue; // the bookmark pass reported it
            $added = $this->db->query('INSERT OR IGNORE INTO recommendations (user_id, story_id, note, created_at) VALUES (?, ?, ?, ?)',
                [$user, $story, OtwArchiveMapper::plain($b['notes'] ?? ''), OtwArchiveMapper::date($b['created_at'] ?? null, gmdate('c'))])->rowCount();
            if ($added === 1) $this->record('otw_recommendation', $key, 'recommendations', (int) $this->db->lastInsertId());
        }
    }

    /** A collection becomes a closed challenge: a public, curated set with an owner. */
    private function passCollections(): void
    {
        $items = [];
        foreach ($this->rows('collection_item') as $i) {
            if (!isset($this->stories[(int) $i['work_id']])) { $this->report->drop('collection entry that did not import'); continue; }
            $items[(int) $i['collection_id']][] = (int) $i['work_id'];
        }
        foreach ($this->rows('collection') as $c) {
            $source = (int) $c['id'];
            if (!isset($items[$source])) { $this->report->drop('collection with no imported work'); continue; }
            $id = $this->mappedId('otw_collection', (string) $source);
            if ($id === null) {
                $title = OtwArchiveMapper::plain($c['title'] ?? null, (string) ($c['name'] ?? 'Collection'));
                $created = OtwArchiveMapper::date($c['created_at'] ?? null, gmdate('c'));
                $owner = $this->users[(int) ($c['owner_id'] ?? 0)] ?? $this->placeholder;
                $this->db->query("INSERT INTO challenges (title, slug, summary, owner_id, membership, created_at, updated_at) VALUES (?, ?, ?, ?, 'closed', ?, ?)",
                    [$title, $this->slug('challenges', 'slug', \App\Slug::make($title, 'collection'), $source),
                     OtwArchiveMapper::plain($c['description'] ?? ''), $owner, $created, $created]);
                $id = (int) $this->db->lastInsertId();
                $this->record('otw_collection', (string) $source, 'challenges', $id);
            }
            foreach ($items[$source] as $position => $work) {
                $key = "{$source}:{$work}";
                if ($this->mappedId('otw_collection_item', $key) !== null) continue;
                $added = $this->db->query('INSERT OR IGNORE INTO challenge_items (challenge_id, story_id, position, confirmed) VALUES (?, ?, ?, 1)',
                    [$id, $this->stories[$work], $position + 1])->rowCount();
                if ($added === 1) $this->record('otw_collection_item', $key, 'challenge_items', (int) $this->db->lastInsertId());
            }
        }
    }

    private function passSubscriptions(): void
    {
        foreach ($this->rows('subscription') as $s) {
            $source = (string) (int) $s['id'];
            if (($s['type'] ?? 'User') !== 'User') { $this->subscribeTo($source, $s); continue; }
            if ($this->mappedId('otw_follow', $source) !== null) continue;
            $follower = $this->users[(int) $s['user_id']] ?? null;
            $author = $this->users[(int) $s['author_id']] ?? null;
            if ($follower === null || $author === null || $follower === $author) { $this->report->drop('subscription without both accounts'); continue; }
            $added = $this->db->query('INSERT OR IGNORE INTO follows (follower_id, author_id, created_at) VALUES (?, ?, ?)',
                [$follower, $author, OtwArchiveMapper::date($s['created_at'] ?? null, gmdate('c'))])->rowCount();
            if ($added === 0) { $this->report->drop('repeat subscription'); continue; }
            $this->record('otw_follow', $source, 'follows', (int) $this->db->lastInsertId());
        }
    }

    /** A work or series subscription; private here, as on the source. */
    private function subscribeTo(string $source, array $s): void
    {
        if ($this->mappedId('otw_subscription', $source) !== null) return;
        $series = $s['type'] === 'Series';
        $target = (int) $s['target_id'];
        if (!$series && $this->isOwnAnonymousWork($target, (int) $s['user_id'])) return;
        $id = $series ? ($this->series[$target] ?? null) : ($this->stories[$target] ?? null);
        $user = $this->users[(int) $s['user_id']] ?? null;
        if ($id === null || $user === null) { $this->report->drop('subscription to something that did not import'); return; }
        $column = $series ? 'series_id' : 'story_id';
        $added = $this->db->query("INSERT OR IGNORE INTO subscriptions (user_id, {$column}, created_at) VALUES (?, ?, ?)",
            [$user, $id, OtwArchiveMapper::date($s['created_at'] ?? null, gmdate('c'))])->rowCount();
        if ($added === 0) { $this->report->drop('repeat subscription'); return; }
        $this->record('otw_subscription', $source, 'subscriptions', (int) $this->db->lastInsertId());
    }

    private function ratingId(string $label): int
    {
        if (($row = $this->db->one('SELECT id FROM ratings WHERE label = ?', [$label])) !== null) return (int) $row['id'];
        // a work that does not say its rating is treated as adult
        $this->db->query('INSERT INTO ratings (label, is_adult, warning_text, position) VALUES (?, ?, ?, ?)',
            [$label, in_array($label, ['General', 'Teen'], true) ? 0 : 1, '', 9]);
        return (int) $this->db->lastInsertId();
    }

    private function tagId(string $type, string $name): int
    {
        $this->db->query('INSERT OR IGNORE INTO tag_types (name) VALUES (?)', [$type]);
        $typeId = (int) $this->db->one('SELECT id FROM tag_types WHERE name = ?', [$type])['id'];
        if (($row = $this->db->one('SELECT id FROM tags WHERE tag_type_id = ? AND name = ?', [$typeId, $name])) !== null) return (int) $row['id'];
        $this->db->query('INSERT INTO tags (tag_type_id, name) VALUES (?, ?)', [$typeId, $name]);
        return (int) $this->db->lastInsertId();
    }

    /** Matched by name: fandoms in non-Latin scripts all reduce to one slug. */
    private function categoryId(string $name): int
    {
        if (($row = $this->db->one('SELECT id FROM categories WHERE name = ?', [$name])) !== null) return (int) $row['id'];
        $next = (int) $this->db->one('SELECT COALESCE(MAX(id), 0) + 1 n FROM categories')['n'];
        $this->db->query('INSERT INTO categories (name, slug) VALUES (?, ?)',
            [$name, $this->slug('categories', 'slug', \App\Slug::make($name, 'fandom'), $next)]);
        return (int) $this->db->lastInsertId();
    }

    private function characterId(int $category, string $name): int
    {
        if (($row = $this->db->one('SELECT id FROM characters WHERE category_id = ? AND name = ?', [$category, $name])) !== null) return (int) $row['id'];
        $next = (int) $this->db->one('SELECT COALESCE(MAX(id), 0) + 1 n FROM characters')['n'];
        $this->db->query('INSERT INTO characters (category_id, name, slug) VALUES (?, ?, ?)',
            [$category, $name, $this->slug('characters', 'slug', \App\Slug::make($name, 'character'), $next)]);
        return (int) $this->db->lastInsertId();
    }

    /** The old address; LegacyRedirects answers it only while the target is public. */
    private function redirect(string $path, string $type, int $id): void
    {
        $this->db->query("INSERT OR IGNORE INTO legacy_urls (legacy_path, params, target_type, target_id) VALUES (?, '', ?, ?)", [$path, $type, $id]);
    }

    private function mappedId(string $legacyTable, string $legacyId): ?int
    {
        $row = $this->db->one('SELECT new_id FROM import_map WHERE legacy_table = ? AND legacy_id = ?', [$legacyTable, $legacyId]);
        return $row === null ? null : (int) $row['new_id'];
    }

    private function record(string $legacyTable, string $legacyId, string $newTable, int $newId): void
    {
        $this->db->query('INSERT OR REPLACE INTO import_map (legacy_table, legacy_id, new_table, new_id, run_id) VALUES (?, ?, ?, ?, ?)',
            [$legacyTable, $legacyId, $newTable, $newId, $this->runId]);
    }

    private function renderReport(): string
    {
        foreach (['users' => 'new accounts', 'works' => 'new stories', 'chapters' => 'new chapters'] as $key => $label) {
            $this->report->table($label, $this->counts[$key] ?? 0);
        }
        $extra = "passwords carried over: {$this->report->passwordBcrypt}\n"
            . "  of those, may still need a reset (set before the old site's 2018-era password change): {$this->passwordsMaybe}\n"
            . "passwords needing a reset: {$this->report->passwordOther}\n";
        foreach ((array) ($this->reader->manifest()['not_carried'] ?? []) as $what => $n) {
            if ((int) $n > 0) $extra .= "not carried, {$what}: " . (int) $n . "\n";
        }
        $extra .= "Tag hierarchies beyond a character's fandom stay on the old site.\n";
        return $this->report->render() . "\n" . $extra;
    }

    /** Source rows, rows the exporter let out, and rows now here (this run and earlier ones). */
    private function verify(): string
    {
        $lines = ['verification', '------------'];
        foreach ((array) ($this->reader->manifest()['counts'] ?? []) as $table => $c) {
            if (!array_key_exists($table, self::VERIFY)) continue;
            $imported = self::VERIFY[$table] === null ? ($this->counts[$table] ?? 0)
                : array_sum(array_map(fn (string $map): int => (int) $this->db->one('SELECT COUNT(*) c FROM import_map WHERE legacy_table = ?', [$map])['c'],
                    (array) self::VERIFY[$table]));
            $exported = (int) $c['exported'];
            $flag = $imported > $exported ? ' MISMATCH' : ($imported < $exported ? ' (short by ' . ($exported - $imported) . ', see the dropped lines)' : '');
            $lines[] = sprintf('%-14s source %d, exported %d, imported %d%s', $table, (int) $c['source'], $exported, $imported, $flag);
        }
        $lines[] = 'Rows the exporter left on the source: spam and deleted content, admin-hidden bookmarks, unapproved';
        $lines[] = 'creatorships, chapter creatorships, anonymous creators, translated admin posts.';
        return implode("\n", $lines) . "\n";
    }
}
