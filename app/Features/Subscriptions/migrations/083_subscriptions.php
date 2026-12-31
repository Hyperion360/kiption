<?php // app/Features/Subscriptions/migrations/083_subscriptions.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // private: no page ever counts or lists another member's rows
        $db->query("CREATE TABLE subscriptions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
            story_id INTEGER REFERENCES stories (id) ON DELETE CASCADE,
            series_id INTEGER REFERENCES series (id) ON DELETE CASCADE,
            notify_mode TEXT NOT NULL DEFAULT 'site' CHECK (notify_mode IN ('site', 'email', 'digest')),
            created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
            CHECK ((story_id IS NULL) != (series_id IS NULL))
        )");
        $db->query('CREATE INDEX idx_subscriptions_user ON subscriptions (user_id, created_at DESC)');
        $db->query('CREATE UNIQUE INDEX idx_subscriptions_story ON subscriptions (story_id, user_id) WHERE story_id IS NOT NULL');
        $db->query('CREATE UNIQUE INDEX idx_subscriptions_series ON subscriptions (series_id, user_id) WHERE series_id IS NOT NULL');

        $db->query("ALTER TABLE favorites ADD COLUMN note TEXT NOT NULL DEFAULT ''");

        // series in a reading list sit beside reading_list_items, which keeps
        // its story-only shape and positions
        $db->query("CREATE TABLE reading_list_series (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            list_id INTEGER NOT NULL REFERENCES reading_lists (id) ON DELETE CASCADE,
            series_id INTEGER NOT NULL REFERENCES series (id) ON DELETE CASCADE,
            note TEXT NOT NULL DEFAULT '',
            added_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
            UNIQUE (list_id, series_id)
        )");
        $db->query('CREATE INDEX idx_reading_list_series_series ON reading_list_series (series_id)');
    }
    public function down(Kip\Database $db): void
    {
        $db->query('DROP TABLE reading_list_series');
        $db->query('ALTER TABLE favorites DROP COLUMN note');
        $db->query('DROP TABLE subscriptions');
    }
};
