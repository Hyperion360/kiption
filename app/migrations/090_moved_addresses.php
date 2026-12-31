<?php // app/migrations/090_moved_addresses.php
/** Addresses that now live on another site. 'story' and 'author' rows name the
 *  local slug and keep the other site's base URL and slug; a 'path' row sends
 *  one local path to one full URL. */
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        $db->query("CREATE TABLE IF NOT EXISTS moved_addresses (
            kind TEXT NOT NULL CHECK (kind IN ('story', 'author', 'path')),
            source TEXT NOT NULL,
            target TEXT NOT NULL,
            slug TEXT NOT NULL DEFAULT '',
            moved_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
            PRIMARY KEY (kind, source)
        ) WITHOUT ROWID");
    }

    public function down(Kip\Database $db): void
    {
        $db->query('DROP TABLE IF EXISTS moved_addresses');
    }
};
