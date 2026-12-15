<?php // app/migrations/077_coauthors_user_index.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // The primary key leads with story_id, so a lookup by member (the
        // profile card's story count and the profile shelf, both through
        // UserRepository::WRITTEN_BY_U) scanned every coauthor row.
        $db->query('CREATE INDEX idx_coauthors_user ON coauthors (user_id, story_id)');
    }
    public function down(Kip\Database $db): void { $db->query('DROP INDEX idx_coauthors_user'); }
};
