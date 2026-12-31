<?php // app/src/PublishFanout.php
namespace App;

use Kip\Database;


/** The publish fan-out: one copy of what every publish path (queue approve,
 *  a live chapter's create or edit, the release:due arm) owes a story's
 *  audience. Extracted from the two controllers' identical privates so the
 *  CLI arm shares it too instead of growing a third copy. */
final class PublishFanout
{
    public function __construct(private Database $db, private \App\MailGuard $mailer, private string $baseUrl) {}

    public function publish(string $slug): void
    {
        $repo = new \App\Repositories\AuthoringRepository($this->db);
        $story = $repo->storyForNotify($slug);
        if ($story === null || (int) $story['live_chapters'] === 0) return;
        $engagement = new \App\Repositories\EngagementRepository($this->db);
        [$followerIds, $followerEmails] = $engagement->followersToNotify((int) $story['author_id']);
        [$favoriterIds, $favoriterEmails] = $engagement->favoritersToNotify((int) $story['story_id']);
        [$subscriberIds, $subscriberEmails] = (new \App\Repositories\SubscriptionRepository($this->db))
            ->storySubscribersToNotify((int) $story['story_id'], (int) $story['author_id']);
        // Union with dedupe by id: a member who follows the author, favorited the
        // story and subscribes to it gets ONE notification row, never three.
        $uniqueIds = [];
        foreach ($followerIds as $id) { $uniqueIds[$id] = true; }
        foreach ($favoriterIds as $id) { $uniqueIds[$id] = true; }
        foreach ($subscriberIds as $id) { $uniqueIds[$id] = true; }
        // One immediate email per member across the channels: merging the
        // user_id-keyed email maps dedupes by construction (entries are the same
        // users.email either way).
        $emails = $favoriterEmails;
        foreach ($followerEmails as $id => $email) { $emails[$id] = $email; }
        foreach ($subscriberEmails as $id => $email) { $emails[$id] = $email; }
        $notifications = new Notifications($this->db);
        foreach (array_keys($uniqueIds) as $memberId) {
            $notifications->create((int) $memberId, 'update', (int) $story['story_id'], (int) $story['author_id'], (string) $story['title']);
        }
        // One template fetch per publish, not per recipient (the plan's no-cache
        // ruling scopes to the send, never to a per-member query).
        [$subject, $body] = Templates::get($this->db, 'story_update', 'Story update: {title}',
            "A story you follow has a new chapter:\n\n{title}\n{url}");
        $pairs = [
            '{title}' => (string) $story['title'], '{slug}' => (string) $story['slug'],
            '{pos}' => (string) $story['latest_position'],
            '{url}' => "{$this->baseUrl}/story/read/{$story['slug']}/{$story['latest_position']}",
        ];
        $this->mail($emails, $subject, $body, $pairs);
    }

    /** A work joined a series. A work that is not live yet says nothing here:
     *  publish() reaches the series' subscribers when it goes live. */
    public function joinedSeries(string $storySlug, string $seriesSlug, int $actorId): void
    {
        $story = (new \App\Repositories\AuthoringRepository($this->db))->storyForNotify($storySlug);
        if ($story === null || (int) $story['live_chapters'] === 0) return;
        [$ids, $emails] = (new \App\Repositories\SubscriptionRepository($this->db))
            ->seriesSubscribersToNotify($seriesSlug, (int) $story['story_id'], (int) $story['author_id'], $actorId);
        if ($ids === []) return;
        $notifications = new Notifications($this->db);
        foreach ($ids as $memberId) {
            $notifications->create($memberId, 'series_work', (int) $story['story_id'], (int) $story['author_id'], (string) $story['title']);
        }
        [$subject, $body] = Templates::get($this->db, 'series_update', ...Templates::pair('series_update'));
        $this->mail($emails, $subject, $body, [
            '{title}' => (string) $story['title'], '{slug}' => (string) $story['slug'],
            '{url}' => "{$this->baseUrl}/story/view/{$story['slug']}",
        ]);
    }

    /** @param array<int,string> $emails */
    private function mail(array $emails, string $subject, string $body, array $pairs): void
    {
        $refused = 0;
        foreach ($emails as $memberId => $email) {
            try {
                if (!$this->mailer->send($email, strtr($subject, $pairs), strtr($body, $pairs))) {
                    // The cap dropped this member with no marker: the loss is
                    // accepted (the in-app notification exists and the next
                    // chapter re-reaches them), but it must be visible.
                    $refused++;
                    continue;
                }
            } catch (\Throwable $e) {
                error_log("subscriber mail failed for member {$memberId}: {$e->getMessage()}");
            }
        }
        // Never silent loss: a publish run can come from a cron or CLI path
        // with no session, so the row's actor is null, and plain record()
        // (never recordOnce) so two chapters in one window write two rows.
        if ($refused > 0) {
            ActivityLog::record($this->db, null, 'mail.skipped', "{$refused} emails skipped, sending limit reached");
        }
    }
}
