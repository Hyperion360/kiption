<?php // app/src/Notifications.php
namespace App;

use Kip\Database;

final class Notifications
{
    public function __construct(private Database $db) {}

    /** One notification. $storyTitle is denormalized so the inbox never joins stories
     *  (titles survive story renames as they were at event time; deletions cascade the row). */
    public function create(int $userId, string $kind, ?int $storyId, ?int $actorId, ?string $storyTitle): void
    {
        $this->db->query(
            'INSERT INTO notifications (user_id, kind, story_id, actor_id, story_title) VALUES (?, ?, ?, ?, ?)',
            [$userId, $kind, $storyId, $actorId, $storyTitle]);
    }

    public function markAllRead(int $userId): void
    {
        $this->db->query('UPDATE notifications SET read_at = ? WHERE user_id = ? AND read_at IS NULL', [date('c'), $userId]);
    }

    /** SQL that is true when the notifications row aliased n may still name
     *  its story. New-chapter and submission notices reach people who need not
     *  be able to open it, and their stored title outlives a story that was
     *  never published or has been pulled. */
    public static function mayName(): string
    {
        return "(n.kind NOT IN ('update', 'series_work', 'series_submit', 'challenge_submit') OR EXISTS (SELECT 1 FROM stories sg
                 WHERE sg.id = n.story_id AND sg.deleted_at IS NULL AND " . Repositories\StoryGate::visible('sg', 'n.user_id') . '))';
    }

    /** ONE query: newest 50 with actor penname, actor profile slug, and story
     *  slug folded in via scalar subqueries. The actor_slug fold (finding 5)
     *  is param-free and serves the 'pm' kind's thread link; it changes
     *  nothing for the story-bound kinds. */
    public function inboxRows(int $userId): array
    {
        $named = self::mayName();
        return $this->db->all(
            "SELECT n.kind, n.story_id, n.read_at, n.created_at,
                    CASE WHEN {$named} THEN n.story_title END AS story_title,
                    CASE WHEN {$named} THEN 0 ELSE 1 END AS unnamed,
                    (SELECT penname FROM users u WHERE u.id = n.actor_id) AS actor,
                    (SELECT profile_slug FROM users us WHERE us.id = n.actor_id) AS actor_slug,
                    CASE WHEN {$named} THEN (SELECT slug FROM stories st WHERE st.id = n.story_id) END AS story_slug,
                    (SELECT title FROM stories st2 WHERE st2.id = n.story_id) AS story_name
             FROM notifications n WHERE n.user_id = ?
             ORDER BY n.created_at DESC LIMIT 50", [$userId]);
    }
}
