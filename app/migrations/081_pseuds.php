<?php
/** Pseuds: extra pen names on one account, as on an OTW Archive. The account's
 *  pen name stays the default and has no row, so a NULL pseud_id means "the
 *  pen name" and existing installs read exactly as before. */
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        $db->query("CREATE TABLE pseuds (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            name TEXT NOT NULL COLLATE NOCASE,
            description TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL,
            UNIQUE (user_id, name)
        )");
        foreach (['stories', 'coauthors', 'series'] as $table) {
            $db->query("ALTER TABLE {$table} ADD COLUMN pseud_id INTEGER REFERENCES pseuds(id) ON DELETE SET NULL");
            // the SET NULL above searches by this column on every pseud delete
            $db->query("CREATE INDEX idx_{$table}_pseud ON {$table}(pseud_id) WHERE pseud_id IS NOT NULL");
        }
    }

    public function down(Kip\Database $db): void
    {
        foreach (['stories', 'coauthors', 'series'] as $table) {
            $db->query("DROP INDEX idx_{$table}_pseud");
            $db->query("ALTER TABLE {$table} DROP COLUMN pseud_id");
        }
        $db->query('DROP TABLE pseuds');
    }
};
