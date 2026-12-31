<?php // app/src/Repositories/SubscriptionRepository.php
namespace App\Repositories;
use Kip\Database;

/** Private work and series subscriptions. */
final class SubscriptionRepository
{
    /** The one rule for who hears about a story: its own subscribers plus the
     *  subscribers of every series it is confirmed in. */
    private const STORY_AUDIENCE = '(sb.story_id = ? OR sb.series_id IN
        (SELECT si.series_id FROM series_items si WHERE si.story_id = ? AND si.confirmed = 1))';

    public function __construct(private Database $db) {}

    /** True when subscribed, false when unsubscribed, null when there is
     *  nothing here to subscribe to. Your own work is not offered. */
    public function toggleStory(string $slug, int $userId): ?bool
    {
        $story = $this->db->one('SELECT id, author_id, validated FROM stories WHERE slug = ? AND deleted_at IS NULL', [$slug]);
        if ($story === null) return null;
        $gone = $this->db->query('DELETE FROM subscriptions WHERE user_id = ? AND story_id = ?', [$userId, $story['id']]);
        if ($gone->rowCount() > 0) return false;
        // letting go of a hidden work is fine; adding one would name it
        if ((int) $story['validated'] !== 1 || (int) $story['author_id'] === $userId) return null;
        $this->db->query('INSERT OR IGNORE INTO subscriptions (user_id, story_id) VALUES (?, ?)', [$userId, $story['id']]);
        return true;
    }

    public function toggleSeries(string $slug, int $userId): ?bool
    {
        $series = $this->db->one('SELECT id, owner_id FROM series WHERE slug = ?', [$slug]);
        if ($series === null) return null;
        $gone = $this->db->query('DELETE FROM subscriptions WHERE user_id = ? AND series_id = ?', [$userId, $series['id']]);
        if ($gone->rowCount() > 0) return false;
        if ((int) $series['owner_id'] === $userId) return null;
        $this->db->query('INSERT OR IGNORE INTO subscriptions (user_id, series_id) VALUES (?, ?)', [$userId, $series['id']]);
        return true;
    }

    /** ONE query: the member's own subscriptions, newest first. A work that is
     *  hidden or deleted is not named. */
    public function rows(int $userId): array
    {
        return $this->db->all(
            "SELECT sb.id, sb.notify_mode, CASE WHEN sb.series_id IS NULL THEN 'story' ELSE 'series' END AS kind,
                    COALESCE(s.slug, ser.slug) AS slug, COALESCE(s.title, ser.title) AS title
             FROM subscriptions sb
             LEFT JOIN stories s ON s.id = sb.story_id AND s.validated = 1 AND s.deleted_at IS NULL
             LEFT JOIN series ser ON ser.id = sb.series_id
             WHERE sb.user_id = ? AND (s.id IS NOT NULL OR ser.id IS NOT NULL)
             ORDER BY sb.created_at DESC LIMIT 1000", [$userId]);
    }

    /** site -> email -> digest -> site; false for a row that is not theirs. */
    public function cycleMode(int $id, int $userId): bool
    {
        return $this->db->query(
            "UPDATE subscriptions SET notify_mode = CASE notify_mode WHEN 'site' THEN 'email' WHEN 'email' THEN 'digest' ELSE 'site' END
             WHERE id = ? AND user_id = ?", [$id, $userId])->rowCount() === 1;
    }

    public function stop(int $id, int $userId): bool
    {
        return $this->db->query('DELETE FROM subscriptions WHERE id = ? AND user_id = ?', [$id, $userId])->rowCount() === 1;
    }

    /** @return array{0: int[], 1: array<int, string>} inbox ids and user_id => email (email mode only) */
    public function storySubscribersToNotify(int $storyId, int $authorId): array
    {
        return $this->audience($this->db->all(
            "SELECT sb.user_id, MAX(CASE WHEN sb.notify_mode = 'email' THEN u.email END) AS email
             FROM subscriptions sb JOIN users u ON u.id = sb.user_id
             WHERE " . self::STORY_AUDIENCE . ' AND sb.user_id != ? GROUP BY sb.user_id', [$storyId, $storyId, $authorId]));
    }

    /** A series' subscribers who have not yet heard that this work joined a
     *  series, so a remove and re-add stays quiet.
     *  @return array{0: int[], 1: array<int, string>} */
    public function seriesSubscribersToNotify(string $seriesSlug, int $storyId, int $authorId, int $actorId): array
    {
        return $this->audience($this->db->all(
            "SELECT sb.user_id, CASE WHEN sb.notify_mode = 'email' THEN u.email END AS email
             FROM subscriptions sb JOIN series ser ON ser.id = sb.series_id JOIN users u ON u.id = sb.user_id
             WHERE ser.slug = ? AND sb.user_id NOT IN (?, ?)
               AND NOT EXISTS (SELECT 1 FROM notifications n WHERE n.user_id = sb.user_id AND n.story_id = ? AND n.kind = 'series_work')",
            [$seriesSlug, $authorId, $actorId, $storyId]));
    }

    private function audience(array $rows): array
    {
        $ids = [];
        $emails = [];
        foreach ($rows as $r) {
            $ids[] = (int) $r['user_id'];
            if ($r['email'] !== null) $emails[(int) $r['user_id']] = (string) $r['email'];
        }
        return [$ids, $emails];
    }
}
