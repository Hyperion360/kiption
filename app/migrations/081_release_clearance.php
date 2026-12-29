<?php // app/migrations/081_release_clearance.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // What lets a scheduled chapter go out: 0 not yet, 1 scheduled by a
        // writer who publishes without review, 2 approved by a moderator.
        $db->query('ALTER TABLE chapters ADD COLUMN release_cleared INTEGER NOT NULL DEFAULT 0');
        // Schedules already waiting. Chapters record no contributor, so one is
        // carried over only where nobody who needs review could have written
        // it: the story is still an unpublished draft (only a direct-publish
        // save leaves a scheduled chapter on one), or its author publishes
        // directly, it is not a round robin and no co-author is a plain member.
        // Everything else waits for a moderator.
        $db->query("UPDATE chapters SET release_cleared = 1
             WHERE validated = 0 AND is_draft = 0 AND publish_at IS NOT NULL AND story_id IN (
                 SELECT s.id FROM stories s JOIN users au ON au.id = s.author_id
                  WHERE s.is_draft = 1 OR (au.role IN ('validated_author', 'moderator', 'admin') AND s.round_robin = 0
                        AND NOT EXISTS (SELECT 1 FROM coauthors ca JOIN users cu ON cu.id = ca.user_id
                                         WHERE ca.story_id = s.id AND cu.role = 'member')))");
    }
    public function down(Kip\Database $db): void
    {
        if (version_compare($db->one('SELECT sqlite_version() AS v')['v'] ?? '0', '3.35', '<')) {
            throw new RuntimeException('DROP COLUMN needs SQLite >= 3.35, drop chapters.release_cleared manually on this host');
        }
        $db->query('ALTER TABLE chapters DROP COLUMN release_cleared');
    }
};
