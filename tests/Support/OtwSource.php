<?php // tests/Support/OtwSource.php
namespace App\Tests\Support;

/** A hand-written stand-in for an OTW Archive database: only the tables and
 *  columns the exporter reads, in SQLite, so the suite needs no MySQL. */
final class OtwSource
{
    private const TABLES = [
        'users' => 'id, email, login, confirmed_at, encrypted_password, password_salt, suspended, banned, suspended_until, created_at, reset_password_token, current_sign_in_ip',
        'pseuds' => 'id, user_id, name, is_default, description, icon_file_name',
        'profiles' => 'id, user_id, about_me',
        'languages' => 'id, short',
        'works' => 'id, title, summary, notes, endnotes, language_id, created_at, revised_at, posted, hidden_by_admin, restricted, complete, in_anon_collection, in_unrevealed_collection, spam, ip_address',
        'chapters' => 'id, work_id, position, title, summary, notes, endnotes, content, posted, hidden_by_admin, created_at',
        'creatorships' => 'id, creation_id, creation_type, pseud_id, approved',
        'tags' => 'id, name, type, canonical, merger_id',
        'taggings' => 'id, tagger_id, tagger_type, taggable_id, taggable_type',
        'common_taggings' => 'id, common_tag_id, filterable_id, filterable_type',
        'series' => 'id, title, summary, series_notes, hidden_by_admin, created_at',
        'serial_works' => 'id, series_id, work_id, position',
        'comments' => 'id, pseud_id, comment_content, is_deleted, name, email, ip_address, user_agent, commentable_id, commentable_type, parent_id, parent_type, thread, created_at, approved, hidden_by_admin, unreviewed, spam',
        'kudos' => 'id, commentable_id, commentable_type, user_id, ip_address, created_at',
        'bookmarks' => 'id, bookmarkable_type, bookmarkable_id, pseud_id, bookmarker_notes, private, hidden_by_admin, rec, created_at',
        'admin_posts' => 'id, title, content, created_at, translated_post_id',
        'collections' => 'id, name, title, description, created_at, icon_file_name', 'skins' => 'id, icon_file_name',
        'collection_items' => 'id, collection_id, item_id, item_type, user_approval_status, collection_approval_status',
        'collection_participants' => 'id, collection_id, pseud_id, participant_role',
        'gifts' => 'id, work_id, recipient_name, pseud_id, rejected',
        'subscriptions' => 'id, user_id, subscribable_id, subscribable_type, created_at',
        'gift_exchanges' => 'id', 'inbox_comments' => 'id',
    ];

    private const DEFAULTS = [
        'users' => ['suspended' => 0, 'banned' => 0, 'password_salt' => null, 'confirmed_at' => '2020-01-02 03:04:05', 'created_at' => '2020-01-01 00:00:00'],
        'works' => ['posted' => 1, 'hidden_by_admin' => 0, 'restricted' => 0, 'complete' => 1, 'in_anon_collection' => 0, 'in_unrevealed_collection' => 0, 'spam' => 0, 'language_id' => 1, 'created_at' => '2021-01-01 00:00:00'],
        'chapters' => ['posted' => 1, 'hidden_by_admin' => 0, 'position' => 1, 'created_at' => '2021-01-01 00:00:00'],
        'creatorships' => ['creation_type' => 'Work', 'approved' => 1],
        'taggings' => ['tagger_type' => 'Tag', 'taggable_type' => 'Work'],
        'tags' => ['canonical' => 1],
        'series' => ['hidden_by_admin' => 0, 'created_at' => '2021-01-01 00:00:00'],
        'comments' => ['is_deleted' => 0, 'approved' => 1, 'hidden_by_admin' => 0, 'unreviewed' => 0, 'spam' => 0, 'parent_type' => 'Chapter', 'commentable_type' => 'Chapter', 'created_at' => '2021-02-01 00:00:00'],
        'kudos' => ['commentable_type' => 'Work', 'created_at' => '2021-03-01 00:00:00'],
        'gifts' => ['rejected' => 0],
        'collection_items' => ['item_type' => 'Work', 'user_approval_status' => 1, 'collection_approval_status' => 1],
        'subscriptions' => ['subscribable_type' => 'User', 'created_at' => '2021-05-01 00:00:00'],
        'bookmarks' => ['bookmarkable_type' => 'Work', 'private' => 0, 'hidden_by_admin' => 0, 'rec' => 0, 'created_at' => '2021-04-01 00:00:00'],
    ];

    public \PDO $pdo;
    private int $auto = 1000;

    public function __construct()
    {
        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        foreach (self::TABLES as $t => $cols) $this->pdo->exec("CREATE TABLE {$t} ({$cols})");
        $this->add('languages', ['id' => 1, 'short' => 'en']);
    }

    public function add(string $table, array $row): int
    {
        $row += self::DEFAULTS[$table] ?? [];
        $row += ['id' => ++$this->auto];
        $cols = implode(', ', array_map(static fn($c) => "`{$c}`", array_keys($row)));
        $st = $this->pdo->prepare("INSERT INTO {$table} ({$cols}) VALUES (" . implode(', ', array_fill(0, count($row), '?')) . ')');
        // typed: these columns have no affinity, so a bound string '0' would not equal 0
        foreach (array_values($row) as $i => $v) $st->bindValue($i + 1, $v, is_int($v) ? \PDO::PARAM_INT : ($v === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR));
        $st->execute();
        return (int) $row['id'];
    }

    /** An account with its default pseud; returns [user id, pseud id]. */
    public function user(string $login, array $row = []): array
    {
        $id = $this->add('users', $row + ['login' => $login, 'email' => "{$login}@example.test",
            'encrypted_password' => password_hash('secret-' . $login, PASSWORD_BCRYPT, ['cost' => 4])]);
        return [$id, $this->add('pseuds', ['user_id' => $id, 'name' => $login, 'is_default' => 1])];
    }

    /** A work with one chapter, credited to the given pseuds. */
    public function work(string $title, array $pseuds, array $row = [], string $content = '<p>Body text.</p>'): array
    {
        $id = $this->add('works', $row + ['title' => $title]);
        $chapter = $this->add('chapters', ['work_id' => $id, 'content' => $content]);
        foreach ($pseuds as $p) {
            $this->add('creatorships', ['creation_id' => $id, 'pseud_id' => $p]);
            $this->add('creatorships', ['creation_id' => $chapter, 'creation_type' => 'Chapter', 'pseud_id' => $p]);
        }
        return [$id, $chapter];
    }

    /** Runs the shipped exporter over this database; returns the bundle path. */
    public function export(string $outDir, bool $peppered = false): string
    {
        require_once dirname(__DIR__, 2) . '/resources/otwarchive-export.php';
        \OtwArchiveExporter::export($this->pdo, $outDir, $peppered);
        return $outDir . '/otwarchive-export.tar.gz';
    }
}
