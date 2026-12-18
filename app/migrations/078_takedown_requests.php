<?php // app/migrations/078_takedown_requests.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // One row per public takedown request for an image hosted here. The
        // image is suspended in the same transaction that inserts the row, so
        // `suspended` is the moderation queue. `refs` is a JSON list of
        // [kind, id] pairs saying which columns pointed at the file (avatar,
        // cover, series_cover, author_image), so a restore can put each one
        // back; it is empty for an upload no column references.
        $db->query("CREATE TABLE IF NOT EXISTS takedown_requests (
            id INTEGER PRIMARY KEY,
            path TEXT NOT NULL,
            url TEXT NOT NULL,
            refs TEXT NOT NULL DEFAULT '[]',
            complainant_name TEXT NOT NULL,
            email TEXT NOT NULL,
            signature TEXT NOT NULL,
            statement TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'suspended' CHECK (status IN ('suspended', 'restored', 'upheld')),
            created_at TEXT NOT NULL,
            resolved_at TEXT,
            resolved_by INTEGER REFERENCES users(id) ON DELETE SET NULL
        )");
        // The queue's takedown arm (WHERE status = 'suspended' ORDER BY created_at)
        // and the chapter editor's "is this image suspended" probe.
        $db->query("CREATE INDEX IF NOT EXISTS idx_takedown_waiting ON takedown_requests (created_at) WHERE status = 'suspended'");
        $db->query("CREATE INDEX IF NOT EXISTS idx_takedown_suspended_path ON takedown_requests (path) WHERE status = 'suspended'");
        // The takedown form resolves an on-site URL to the rows that show the
        // file. author_images.path is already UNIQUE-indexed; the three other
        // columns were only ever read by row, so give each a partial index.
        $db->query('CREATE INDEX IF NOT EXISTS idx_users_avatar_path ON users (avatar_path) WHERE avatar_path IS NOT NULL');
        $db->query('CREATE INDEX IF NOT EXISTS idx_stories_cover_path ON stories (cover_path) WHERE cover_path IS NOT NULL');
        $db->query('CREATE INDEX IF NOT EXISTS idx_series_cover_path ON series (cover_path) WHERE cover_path IS NOT NULL');
    }

    public function down(Kip\Database $db): void
    {
        foreach (['idx_series_cover_path', 'idx_stories_cover_path', 'idx_users_avatar_path', 'idx_takedown_suspended_path', 'idx_takedown_waiting'] as $i) {
            $db->query('DROP INDEX IF EXISTS ' . $i);
        }
        $db->query('DROP TABLE IF EXISTS takedown_requests');
    }
};
