<?php // app/src/Repositories/AuthoringRepository.php
namespace App\Repositories;

use App\Extension\Gate;
use Kip\Database;

final class AuthoringRepository
{
    /** What is waiting for a moderator, written once: the queue lists by
     *  these, and the admin home and the settings board count by them.
     *  Aliases: stories s, chapters ch (joined to its story s), users us.
     *  A draft story (is_draft = 1) is stored with validated = 0 too, so it
     *  must never read as waiting, approvable or removable by staff. */
    public const WAITING_STORY = 's.validated = 0 AND s.is_draft = 0 AND s.deleted_at IS NULL';
    /** A draft (is_draft = 1) is stored with validated = 0, so it must never read as waiting, releasable, approvable or removable by staff. */
    public const WAITING_CHAPTER = 'ch.validated = 0 AND ch.is_draft = 0 AND s.deleted_at IS NULL AND s.validated = 1 AND NOT (ch.release_cleared = 2 AND ch.publish_at IS NOT NULL)';
    public const WAITING_MEMBER = 'us.approved_at IS NULL AND us.email_verified_at IS NOT NULL AND us.is_locked = 0';

    /** What is known about author au, packed for the queue row:
     *  joined|stories posted|removed while waiting|reports on their stories. */
    private const AUTHOR_FACTS = "au.created_at || '|' || (SELECT COUNT(*) FROM stories x WHERE x.author_id = au.id AND x.validated = 1 AND x.deleted_at IS NULL)
                 || '|' || (SELECT COUNT(*) FROM stories x WHERE x.author_id = au.id AND x.validated = 0 AND x.is_draft = 0 AND x.deleted_at IS NOT NULL)
                 || '|' || (SELECT COUNT(*) FROM reports r JOIN stories x ON x.id = r.story_id WHERE x.author_id = au.id)";

    /** What a waiting story's pane adds, as correlated subselects in the same
     *  statement (columns i-q): tags, tags suggested but not yet approved,
     *  rating label, completed flag, chapter count, genres, and the first
     *  chapter's title and opening. Every probe is a primary-key or
     *  (story_id, ...) index range, so a screenful costs a few dozen seeks. */
    private const STORY_PANE = "(SELECT GROUP_CONCAT(n, char(31)) FROM (SELECT t.name AS n FROM story_tags st JOIN tags t ON t.id = st.tag_id WHERE st.story_id = s.id ORDER BY t.name)),
                (SELECT GROUP_CONCAT(n, char(31)) FROM (SELECT ts.name AS n FROM tag_suggestions ts WHERE ts.story_id = s.id AND ts.status = 'pending' ORDER BY ts.name)),
                (SELECT r.label FROM ratings r WHERE r.id = s.rating_id), s.completed,
                (SELECT COUNT(*) FROM chapters c1 WHERE c1.story_id = s.id AND c1.is_draft = 0),
                (SELECT GROUP_CONCAT(n, char(31)) FROM (SELECT cg.name AS n FROM story_categories sc JOIN categories cg ON cg.id = sc.category_id WHERE sc.story_id = s.id ORDER BY cg.position, cg.name)),
                (SELECT c2.title || char(31) || substr(c2.content, 1, 500) FROM chapters c2 WHERE c2.story_id = s.id AND c2.is_draft = 0 ORDER BY c2.position LIMIT 1)";
    private const NO_PANE = 'NULL, NULL, NULL, NULL, NULL, NULL, NULL';
    /** A chapter row has no story pane; its p slot carries the story title so the detail pane links by title, not slug. */
    private const CHAPTER_PANE = 'NULL, NULL, NULL, NULL, NULL, s.title, NULL';

    public function __construct(private Database $db) {}

    /** ONE query for the story form: taxonomy rows for every caller, plus the
     *  story row (k='s') and its coauthors (k='co') when editing. Ownership
     *  (author, coauthor, or admin) is enforced in SQL. Output columns:
     *  k, a..j, n, o, p, q, l, m, r; d is the per-branch sort key (position).
     *  l/m ride only on the 's' branch: the story's author_id and a
     *  viewer-admin scalar, so the form can show coauthor management to the
     *  owner/admin alone. n/o/p/q ride the 's' branch only too: the
     *  syndication pair (canonical_url, crosspost_url) the edit form
     *  prefills, then round_robin + gift_to. r rides the 's' branch only
     *  as well: the original-work attestation (is_original).
     *  The 'r' (rating) branch carries is_adult in e and warning_text in f, so
     *  the new-story popover can show an adult rating's own warning.
     *  The 'tag' branch (appended LAST, so its bind lands at the array's
     *  end) carries every tag with its type and canonical_id plus the
     *  story's selected tag ids as the same per-row GROUP_CONCAT on every
     *  row (the categories 'e' idiom; the selected ids cannot ride the 's'
     *  branch, all seventeen columns there are occupied). On the create
     *  path the NULL slug bind makes the concat yield NULL: no selection.
     *  The 'ch' branch (appended after 'tag', so its slug bind is the very
     *  last) carries every character the same way: f is its category_id (NULL
     *  = any category), c the category name, e the story's selected ids.
     *  Compound SELECTs may only ORDER BY output columns. */
    public function formData(?string $slug, int $userId): array
    {
        $taxonomy = "SELECT 'cat' AS k, c.id AS a, c.name AS b, c.slug AS c, c.position AS d, c.locked AS e,
                            (SELECT COUNT(*) FROM users cadm WHERE cadm.id = ? AND cadm.role = 'admin') AS f, NULL AS g, NULL AS h, NULL AS i, NULL AS j, NULL AS n, NULL AS o, NULL AS p, NULL AS q, NULL AS l, NULL AS m, NULL AS r
                     FROM categories c
                     UNION ALL
                     SELECT 'r', r.id, r.label, NULL, r.position, r.is_adult, r.warning_text, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL
                     FROM ratings r";
        $tags = " UNION ALL
                     SELECT 'tag' AS k, t.id AS a, t.name AS b, tt.name AS c, tt.id AS d,
                            (SELECT GROUP_CONCAT(st2.tag_id) FROM story_tags st2
                             JOIN stories s3 ON s3.id = st2.story_id WHERE s3.slug = ?) AS e,
                            t.canonical_id AS f,
                            tt.position AS g, NULL AS h, NULL AS i, NULL AS j, NULL AS n, NULL AS o, NULL AS p, NULL AS q, NULL AS l, NULL AS m, NULL AS r
                     FROM tag_types tt LEFT JOIN tags t ON t.tag_type_id = tt.id";
        // The 'ch' branch is appended after 'tag' (its slug bind is the LAST
        // bind): every character with its category_id (f), category name (c)
        // and the story's selected character ids as the per-row concat (e).
        $characters = " UNION ALL
                     SELECT 'ch' AS k, ch.id AS a, ch.name AS b, cc.name AS c, COALESCE(ch.category_id, 0) AS d,
                            (SELECT GROUP_CONCAT(sc2.character_id) FROM story_characters sc2
                             JOIN stories s4 ON s4.id = sc2.story_id WHERE s4.slug = ?) AS e,
                            ch.category_id AS f,
                            NULL AS g, NULL AS h, NULL AS i, NULL AS j, NULL AS n, NULL AS o, NULL AS p, NULL AS q, NULL AS l, NULL AS m, NULL AS r
                     FROM characters ch LEFT JOIN categories cc ON cc.id = ch.category_id";
        // The 'sug' branch rides last (its three binds are the last three):
        // this viewer's own pending and rejected suggestions for the story,
        // or every row of the story when the viewer is an admin. Pending
        // names live only in tag_suggestions, so a coauthor sees their own
        // rows and nobody else's, and no reader of tags ever sees one.
        $suggestions = " UNION ALL
                     SELECT 'sug' AS k, ts.id AS a, ts.name AS b, tt.name AS c, tt.id AS d, ts.status AS e,
                            NULL AS f, NULL AS g, NULL AS h, NULL AS i, NULL AS j, NULL AS n, NULL AS o, NULL AS p, NULL AS q, NULL AS l, NULL AS m, NULL AS r
                     FROM tag_suggestions ts
                     JOIN tag_types tt ON tt.id = ts.tag_type_id
                     JOIN stories s5 ON s5.id = ts.story_id
                     WHERE s5.slug = ?
                       AND (ts.suggested_by = ?
                            OR (SELECT COUNT(*) FROM users sadm WHERE sadm.id = ? AND sadm.role = 'admin') = 1)";
        // 'ps': the viewer's pseuds for the "Post As" choice, e = 1 on the one
        // this story is posted under. None for someone who did not write it.
        $pseudColumns = 'NULL AS f, NULL AS g, NULL AS h, NULL AS i, NULL AS j, NULL AS n, NULL AS o, NULL AS p, NULL AS q, NULL AS l, NULL AS m, NULL AS r';
        if ($slug === null) {
            // The NULL slug binds make the selected concats yield NULL.
            $own = " UNION ALL SELECT 'ps' AS k, ps.id AS a, ps.name AS b, NULL AS c, ps.name AS d, 0 AS e, {$pseudColumns}
                     FROM pseuds ps WHERE ps.user_id = ?";
            return $this->db->all($taxonomy . $tags . $characters . $suggestions . $own . ' ORDER BY k, d', [$userId, null, null, null, $userId, $userId, $userId]);
        }
        $pseuds = " UNION ALL
                     SELECT 'ps' AS k, ps.id AS a, ps.name AS b, NULL AS c, ps.name AS d,
                            CASE WHEN s6.author_id = ps.user_id THEN s6.pseud_id IS ps.id ELSE c6.pseud_id IS ps.id END AS e, {$pseudColumns}
                     FROM stories s6 JOIN pseuds ps LEFT JOIN coauthors c6 ON c6.story_id = s6.id AND c6.user_id = ps.user_id
                     WHERE s6.slug = ? AND ps.user_id = ? AND (s6.author_id = ps.user_id OR c6.user_id IS NOT NULL)";
        // A gate's story value rides as one more branch, with its own slug bind
        // appended last; without a gate the statement is unchanged.
        $value = Gate::expr('story', 's6');
        $gate = $value === '' ? '' : "
             UNION ALL
             SELECT 'gate' AS k, s6.id AS a, ({$value}) AS b" . str_repeat(', NULL', 15) . "
             FROM stories s6 WHERE s6.slug = ?";
        // A comic's view rides the same way, so the story form can show the choice.
        $comic = \App\Settings::on('chapter_images_on') ? "
             UNION ALL
             SELECT 'comic' AS k, s7.id AS a, s7.comic_view AS b" . str_repeat(', NULL', 15) . "
             FROM stories s7 WHERE s7.slug = ?" : '';
        return $this->db->all(
            "SELECT 's' AS k, s.id AS a, s.title AS b, s.summary AS c, s.notes AS d,
                    (SELECT GROUP_CONCAT(sc.category_id) FROM story_categories sc WHERE sc.story_id = s.id) AS e,
                    s.rating_id AS f, s.completed AS g,
                    (SELECT json_group_array(json_object('position', ch.position, 'title', ch.title, 'validated', ch.validated, 'is_draft', ch.is_draft))
                     FROM chapters ch WHERE ch.story_id = s.id) AS h,
                    s.is_restricted AS i, s.language AS j,
                    s.canonical_url AS n, s.crosspost_url AS o, s.round_robin AS p, s.gift_to AS q,
                    s.author_id AS l,
                    (SELECT COUNT(*) FROM users adm WHERE adm.id = ? AND adm.role = 'admin') AS m,
                    s.is_original AS r
             FROM stories s
             WHERE s.slug = ? AND s.deleted_at IS NULL
               AND (s.author_id = ?
                    OR EXISTS (SELECT 1 FROM coauthors ca WHERE ca.story_id = s.id AND ca.user_id = ?)
                    OR EXISTS (SELECT 1 FROM users u WHERE u.id = ? AND u.role = 'admin'))
             UNION ALL " . $taxonomy . "
             UNION ALL
             SELECT 'co' AS k, cu.id AS a, cu.penname AS b, NULL AS c, cu.id AS d,
                     NULL AS e, NULL AS f, NULL AS g, NULL AS h, NULL AS i, NULL AS j, NULL AS n, NULL AS o, NULL AS p, NULL AS q, NULL AS l, NULL AS m, NULL AS r
             FROM coauthors c2 JOIN stories s2 ON s2.id = c2.story_id JOIN users cu ON cu.id = c2.user_id
             WHERE s2.slug = ?" . $tags . $characters . $suggestions . $pseuds . $gate . $comic . "
             ORDER BY k, d",
            // TWELVE binds in text order: the 's' branch's SELECT-list admin scalar
            // first (SELECT-list binds precede WHERE binds), then the 's' WHERE
            // (slug + three gate binds), then the 'cat' branch's admin scalar, then the 'co' branch's slug, then the
            // 'tag' branch's slug, then the 'ch' branch's slug, then the 'sug'
            // branch's slug, viewer and admin probe (appended LAST).
            // Count the ?s before touching this array.
            [$userId, $slug, $userId, $userId, $userId, $userId, $slug, $slug, $slug, $slug, $userId, $userId, $slug, $userId,
                ...($gate === '' ? [] : [$slug]), ...($comic === '' ? [] : [$slug])]);
    }

    /** The story form's category choices: a locked category (eFiction: admins
     *  file there only) is hidden from non-admins unless the story already sits
     *  in it. The 'cat' rows carry locked in e and the viewer-admin scalar in f. */
    public static function visibleCategories(array $rows, array $selected): array
    {
        $selected = array_map('strval', $selected);
        $out = [];
        foreach ($rows as $r) {
            if ($r['k'] !== 'cat') continue;
            if ((int) $r['e'] === 1 && (int) $r['f'] !== 1 && !in_array((string) $r['a'], $selected, true)) continue;
            $out[] = $r;
        }
        return $out;
    }

    /** True when a non-admin names a locked category the story is not already in. */
    public function lockedViolation(int $userId, array $categoryIds, ?string $slug): bool
    {
        $ids = array_values(array_filter(array_map('intval', $categoryIds), static fn (int $i): bool => $i > 0));
        if ($ids === []) return false;
        if (($this->db->one('SELECT role FROM users WHERE id = ?', [$userId])['role'] ?? '') === 'admin') return false;
        return $this->db->one(
            'SELECT 1 AS x FROM categories c WHERE c.locked = 1 AND c.id IN (' . implode(',', $ids) . ')
             AND c.id NOT IN (SELECT sc.category_id FROM story_categories sc JOIN stories s ON s.id = sc.story_id WHERE s.slug = ?)',
            [$slug ?? '']) !== null;
    }

    public function slugTaken(string $slug): bool
    {
        return $this->db->one('SELECT 1 AS x FROM stories WHERE slug = ?', [$slug]) !== null;
    }

    /** @return array{0: int, 1: string, 2: array, 3: array, 4: string, 5: array, 6: array} id,
     *  slug, category slugs, series slugs, author and coauthor profile slugs, challenge slugs
     *  (purge coordinates), the suggest outcome (empty when nothing was
     *  suggested). $accessHash arrives pre-hashed (the controller
     *  hashes the form's raw input; a NULL means open). */
    public function createStory(int $userId, string $title, string $summary, string $notes, int $ratingId,
                                array $categoryIds, bool $validated, bool $restricted, string $language,
                                bool $roundRobin = false, string $giftTo = '', bool $isOriginal = false,
                                array $tagIds = [], ?string $accessHash = null, ?array $characterIds = null,
                                bool $completed = false, array $suggest = [], array $withdraw = [], ?int $postAs = null): array
    {
        $slug = \App\Slug::unique(fn(string $s): bool => $this->slugTaken($s), \App\Slug::make($title));
        $this->db->begin();
        try {
            [$storyId, $suggestOut] = $this->insertStory($userId, $slug, $title, $summary, $notes, $ratingId, $categoryIds, $validated, false,
                $restricted, $language, $roundRobin, $giftTo, $isOriginal, $tagIds, $accessHash, $characterIds, $completed, $suggest, $withdraw);
            $this->assignPseud($storyId, $userId, $postAs);
            $this->db->commit();
            [$seriesSlugs, $authorSlug, $challengeSlugs] = $this->purgeData($storyId, $userId);
            return [$storyId, $slug, $this->categorySlugs($storyId), $seriesSlugs, $authorSlug, $challengeSlugs, $suggestOut];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Null when the form offered no "Post As" choice: leave the byline alone. */
    private function assignPseud(int $storyId, int $userId, ?int $pseudId): void
    {
        if ($pseudId !== null) (new PseudRepository($this->db))->assignStory($storyId, $userId, $pseudId);
    }

    /** The story row and its category, tag, character and suggestion rows,
     *  inside the caller's transaction (no begin or commit here).
     *  @return array{0: int, 1: array} new story id, the suggest outcome */
    private function insertStory(int $userId, string $slug, string $title, string $summary, string $notes, int $ratingId,
                                 array $categoryIds, bool $validated, bool $draft, bool $restricted, string $language,
                                 bool $roundRobin, string $giftTo, bool $isOriginal, array $tagIds, ?string $accessHash,
                                 ?array $characterIds, bool $completed, array $suggest, array $withdraw): array
    {
        $this->db->query(
            'INSERT INTO stories (title, slug, summary, notes, author_id, rating_id, validated, is_draft, is_restricted, language, round_robin, gift_to, is_original, access_hash, completed) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$title, $slug, $summary, $notes, $userId, $ratingId, $validated ? 1 : 0, $draft ? 1 : 0, $restricted ? 1 : 0, $language, $roundRobin ? 1 : 0, $giftTo, $isOriginal ? 1 : 0, $accessHash, $completed ? 1 : 0]);
        $storyId = (int) $this->db->lastInsertId();
        $this->writeCategories($storyId, $categoryIds);
        $this->writeTags($storyId, $tagIds);
        $this->writeCharacters($storyId, $characterIds);
        return [$storyId, $this->writeSuggestions($storyId, $userId, $suggest, $withdraw)];
    }

    /** The new-story editor's one write: the story and its chapter 1 in ONE
     *  transaction, so there is never a story without its chapter or a
     *  chapter without its story. $s holds the story answers (the keys
     *  storyAnswers() on the controller builds, access_hash pre-hashed),
     *  $chapter the chapter's title, content, before, after, publish_at and
     *  draft flag. $hook runs inside the transaction with the new chapter id
     *  and position (the save-key record). Visibility follows one table:
     *  a draft or a scheduled auto-validated story waits as is_draft = 1
     *  (hidden, not in the queue); a live one is validated; a held one waits
     *  in the story queue.
     *  @return array{0: int, 1: string, 2: array, 3: array, 4: string, 5: array, 6: array, 7: int} id, slug,
     *  category slugs, series slugs, author and coauthor profile slugs, challenge slugs, the suggest outcome, chapter position */
    public function createStoryWithChapter(int $userId, array $s, bool $auto, array $chapter, ?callable $hook = null): array
    {
        $slug = \App\Slug::unique(fn(string $x): bool => $this->slugTaken($x), \App\Slug::make($s['title']));
        $draft = (bool) $chapter['draft'];
        $scheduled = $chapter['publish_at'] !== null;
        $live = !$draft && $auto && !$scheduled;
        $storyDraft = $draft || ($auto && $scheduled);
        $this->db->begin();
        try {
            [$storyId, $suggestOut] = $this->insertStory($userId, $slug, $s['title'], $s['summary'], $s['notes'], $s['rating_id'], $s['category_ids'],
                $live, $storyDraft, $s['restricted'], $s['language'], $s['round_robin'], $s['gift_to'], $s['is_original'], $s['tag_ids'],
                $s['access_hash'], $s['character_ids'], $s['completed'], $s['suggest'], $s['withdraw']);
            $this->assignPseud($storyId, $userId, $s['post_as'] ?? null);
            [$chapterId, $position] = $this->insertChapter($storyId, $chapter['title'], $chapter['content'], $chapter['before'], $chapter['after'],
                $live, $chapter['publish_at'], null, $draft, $auto);
            $this->touchStory($storyId);
            if ($hook !== null) $hook($chapterId, $position, $slug);
            $this->db->commit();
            [$seriesSlugs, $authorSlug, $challengeSlugs] = $this->purgeData($storyId, $userId);
            return [$storyId, $slug, $this->categorySlugs($storyId), $seriesSlugs, $authorSlug, $challengeSlugs, $suggestOut, $position];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** @return array{0: string, 1: array, 2: array, 3: string, 4: array, 5: array} new slug,
     *  category slugs before+after, series slugs, author profile slug, challenge
     *  slugs (purge coordinates), the suggest outcome (empty when nothing was
     *  suggested). The syndication pair arrives pre-validated by
     *  the controller (http(s) only, 200 chars max, never both set); empty
     *  strings clear the state. The post-password trio (Fictioneer parity):
     *  the clear checkbox wins; a non-empty password is hashed here (raw
     *  input is never stored, never passed through); otherwise unchanged. */
    public function updateStory(string $slug, int $userId, string $title, string $summary, string $notes,
                                int $ratingId, array $categoryIds, bool $completed, bool $restricted, string $language,
                                bool $roundRobin = false, string $giftTo = '',
                                string $canonicalUrl = '', string $crosspostUrl = '', bool $isOriginal = false,
                                array $tagIds = [], ?string $accessPassword = null, bool $accessClear = false,
                                ?array $characterIds = null, array $suggest = [], array $withdraw = [], ?int $postAs = null): array
    {
        $story = $this->ownStory($slug, $userId);
        $accessValue = $this->accessValue($accessClear, $accessPassword, $story['access_hash'] ?? null);
        $newSlug = $slug;
        if (\App\Slug::make($title) !== \App\Slug::make($story['title'])) {
            $newSlug = \App\Slug::unique(fn(string $s): bool => $this->slugTaken($s), \App\Slug::make($title));
        }
        $oldCats = $this->categorySlugs((int) $story['id']);
        $this->db->begin();
        try {
            $suggestOut = $this->writeStory((int) $story['id'], $newSlug, $accessValue, [
                'title' => $title, 'summary' => $summary, 'notes' => $notes, 'rating_id' => $ratingId, 'category_ids' => $categoryIds,
                'completed' => $completed, 'restricted' => $restricted, 'language' => $language, 'round_robin' => $roundRobin,
                'gift_to' => $giftTo, 'is_original' => $isOriginal, 'tag_ids' => $tagIds, 'character_ids' => $characterIds,
                'suggest' => $suggest, 'withdraw' => $withdraw, 'userId' => $userId, 'post_as' => $postAs], $canonicalUrl, $crosspostUrl);
            $this->db->commit();
            [$seriesSlugs, $authorSlug, $challengeSlugs] = $this->purgeData((int) $story['id'], (int) $story['author_id']);
            return [$newSlug, array_values(array_unique(array_merge($oldCats, $this->categorySlugs((int) $story['id'])))), $seriesSlugs, $authorSlug, $challengeSlugs, $suggestOut];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** The story half of a save, inside the caller's transaction (no begin or
     *  commit here): the row's fields, then categories, tags, characters and
     *  suggestions. $canonicalUrl and $crosspostUrl are null when the caller
     *  does not own them (the chapter editor), which leaves both untouched.
     *  @return array the suggest outcome */
    private function writeStory(int $storyId, string $newSlug, ?string $accessValue, array $s, ?string $canonicalUrl = null, ?string $crosspostUrl = null): array
    {
        $sets = ['title = ?', 'slug = ?', 'summary = ?', 'notes = ?', 'rating_id = ?', 'completed = ?', 'is_restricted = ?', 'language = ?',
                 'round_robin = ?', 'gift_to = ?', 'is_original = ?', 'access_hash = ?', 'updated_at = ?'];
        $args = [$s['title'], $newSlug, $s['summary'], $s['notes'], $s['rating_id'], $s['completed'] ? 1 : 0, $s['restricted'] ? 1 : 0, $s['language'],
                 $s['round_robin'] ? 1 : 0, $s['gift_to'], $s['is_original'] ? 1 : 0, $accessValue, date('c')];
        if ($canonicalUrl !== null) { $sets[] = 'canonical_url = ?'; $args[] = $canonicalUrl === '' ? null : $canonicalUrl; }
        if ($crosspostUrl !== null) { $sets[] = 'crosspost_url = ?'; $args[] = $crosspostUrl === '' ? null : $crosspostUrl; }
        $args[] = $storyId;
        // The pen name is a column of the same row, so it is written as the writer too.
        Gate::writeAs($this->db, (int) $s['userId'], function () use ($storyId, $s, $sets, $args): void {
            $this->db->query('UPDATE stories SET ' . implode(', ', $sets) . ' WHERE id = ?', $args);
            $this->assignPseud($storyId, $s['userId'], $s['post_as'] ?? null);
        });
        // With Categories switched off the form never posts them: leave the stored rows alone.
        if (\App\Settings::on('categories_on')) $this->writeCategories($storyId, $s['category_ids']);
        $this->writeTags($storyId, $s['tag_ids']);
        $this->writeCharacters($storyId, $s['character_ids']);
        return $this->writeSuggestions($storyId, $s['userId'], $s['suggest'], $s['withdraw']);
    }

    /** @return array{0: string, 1: array, 2: array, 3: string, 4: array}|null slug,
     *  category slugs, series slugs, author and coauthor profile slugs, challenge slugs
     *  (purge coordinates) */
    public function deleteStory(string $slug, int $userId): ?array
    {
        $story = $this->ownStory($slug, $userId);
        $cats = $this->categorySlugs((int) $story['id']);
        $this->db->begin();
        try {
            Gate::beforeDelete($this->db, 'story', (int) $story['id']);
            $this->db->query('UPDATE stories SET deleted_at = ? WHERE id = ? AND deleted_at IS NULL', [date('c'), $story['id']]);
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
        [$seriesSlugs, $authorSlug, $challengeSlugs] = $this->purgeData((int) $story['id'], (int) $story['author_id']);
        return [$slug, $cats, $seriesSlugs, $authorSlug, $challengeSlugs];
    }

    /** Author, coauthor, or admin (admin resolved SQL-side; a bound-bool admin
     *  param would silently revoke admin access at the ($slug, $userId)-only
     *  call sites, plan review finding 7). With $rr (the roundrobin flag the
     *  chapter surface passes), a FULL member also passes on stories marked
     *  round_robin: the directory gate (approved + verified + unlocked), the
     *  same member quality addCoauthor demands. The flag rides the FIRST
     *  appended bind (CAST'd: PDO sends strings, and TEXT '1' = 1 is false
     *  without affinity), the actor the second; positional binds cannot be
     *  reused, so every extended site carries both at the array's end. With
     *  the flag bind 0 the clause is inert, so every default-off caller keeps
     *  the exact pre-rr gate. */
    public function ownStory(string $slug, int $userId, bool $rr = false): array
    {
        $story = $this->db->one(
            "SELECT id, title, author_id, access_hash, is_draft FROM stories WHERE slug = ? AND deleted_at IS NULL
              AND (author_id = ?
                   OR EXISTS (SELECT 1 FROM coauthors ca WHERE ca.story_id = stories.id AND ca.user_id = ?)
                   OR EXISTS (SELECT 1 FROM users u WHERE u.id = ? AND u.role = 'admin')
                   OR (CAST(? AS INTEGER) = 1 AND stories.round_robin = 1 AND stories.is_draft = 0
                       AND EXISTS (SELECT 1 FROM users m WHERE m.id = CAST(? AS INTEGER)
                            AND m.approved_at IS NOT NULL AND m.email_verified_at IS NOT NULL AND m.is_locked = 0)))",
            [$slug, $userId, $userId, $userId, $rr ? 1 : 0, $userId]);
        if ($story === null) throw new \RuntimeException('not found');
        return $story;
    }

    private function writeCategories(int $storyId, array $categoryIds): void
    {
        $this->db->query('DELETE FROM story_categories WHERE story_id = ?', [$storyId]);
        foreach (array_unique(array_map('intval', $categoryIds)) as $cid) {
            if ($cid > 0) {
                // INSERT ... SELECT drops unknown ids (forged or stale input) instead of
                // tripping the FK constraint, mirroring the non-numeric filter upstream.
                $this->db->query('INSERT INTO story_categories (story_id, category_id) SELECT ?, id FROM categories WHERE id = ?',
                    [$storyId, $cid]);
            }
        }
    }

    /** Replace the story's tag rows: ONE DELETE plus ONE INSERT..SELECT whose
     *  id IN list is validated numeric (the writeCategories idiom, so a forged
     *  or stale id drops instead of tripping the FK) and whose SELECT
     *  normalizes synonyms on write: COALESCE(canonical_id, id) means a
     *  retired synonym id posted today lands as its canonical row. INSERT OR
     *  IGNORE because two synonyms of one canonical collapse onto the same
     *  (story_id, tag_id) PK row. Called inside the caller's transaction. */
    private function writeTags(int $storyId, array $tagIds): void
    {
        $this->db->query('DELETE FROM story_tags WHERE story_id = ?', [$storyId]);
        $ids = [];
        foreach ($tagIds as $tid) {
            $tid = (int) $tid;
            if ($tid > 0) $ids[$tid] = $tid;
        }
        if ($ids === []) return;
        $this->db->query(
            'INSERT OR IGNORE INTO story_tags (story_id, tag_id) SELECT ?, COALESCE(t.canonical_id, t.id) FROM tags t WHERE t.id IN (' . implode(',', $ids) . ')',
            [$storyId]);
    }

    /** The suggest/withdraw half of a story save, inside the save's own
     *  transaction. Policy off ignores both entirely (the form never offers
     *  the inputs); empty input costs nothing. The outcome rides back to the
     *  controller so it can tell the author what was not added.
     *  @return array{attached: list<string>, pending: list<string>, created: list<string>, refused: array<string, string>} */
    private function writeSuggestions(int $storyId, int $userId, array $suggest, array $withdraw): array
    {
        if ($suggest === [] && $withdraw === []) {
            return ['attached' => [], 'pending' => [], 'created' => [], 'refused' => []];
        }
        $repo = new \App\Repositories\TagSuggestionRepository($this->db);
        $out = $repo->submit($storyId, $userId, $suggest, \App\Settings::get('tag_policy'));
        $repo->withdraw($userId, $withdraw);
        return $out;
    }

    /** Replace the story's character rows. NULL means the form did not offer
     *  the picker (an old form, a script): leave the links alone. Otherwise
     *  ONE DELETE plus ONE INSERT..SELECT with a numeric-only id list, so an
     *  unknown id drops. A character is kept only when it is "any category"
     *  (category_id NULL) or belongs to a category the story has chosen: the
     *  story_categories rows were just written in the same transaction. */
    private function writeCharacters(int $storyId, ?array $characterIds): void
    {
        if ($characterIds === null) return;
        $this->db->query('DELETE FROM story_characters WHERE story_id = ?', [$storyId]);
        $ids = [];
        foreach ($characterIds as $cid) {
            $cid = (int) $cid;
            if ($cid > 0) $ids[$cid] = $cid;
        }
        if ($ids === []) return;
        $this->db->query(
            'INSERT OR IGNORE INTO story_characters (story_id, character_id)
             SELECT ?, ch.id FROM characters ch
             WHERE ch.id IN (' . implode(',', $ids) . ')
               AND (ch.category_id IS NULL OR CAST(? AS INTEGER) = 0 OR ch.category_id IN (SELECT category_id FROM story_categories WHERE story_id = ?))',
            [$storyId, \App\Settings::on('categories_on') ? 1 : 0, $storyId]);
    }

    /** Fold formData's 'ch' rows into [groups, selected ids]: groups keyed by
     *  category id (0 = any category) with the category name and the
     *  characters, categories name-sorted, "any category" last.
     *  @return array{0: array<int, array{name: string, characters: array<int, string>}>, 1: string[]} */
    public static function characterGroups(array $rows): array
    {
        $groups = [];
        $selected = [];
        foreach ($rows as $r) {
            if ($r['k'] !== 'ch') continue;
            if ($selected === []) {
                $selected = array_filter(explode(',', (string) ($r['e'] ?? '')), 'strlen');
            }
            $cat = (int) ($r['f'] ?? 0);
            $groups[$cat] ??= ['name' => $cat === 0 ? '' : (string) $r['c'], 'characters' => []];
            $groups[$cat]['characters'][(int) $r['a']] = (string) $r['b'];
        }
        foreach ($groups as &$g) {
            asort($g['characters'], SORT_STRING);
        }
        unset($g);
        uksort($groups, static fn (int $a, int $b): int => $a === 0 ? 1 : ($b === 0 ? -1 : strcasecmp($groups[$a]['name'], $groups[$b]['name'])));
        return [$groups, array_values($selected)];
    }

    /** View-shaping fold over formData's 'tag' rows, shared by every renderer
     *  of the story form: ACTIVE tags grouped under their type (id-keyed,
     *  name-sorted, type-sorted: the SQL's compound ORDER BY cannot carry a
     *  per-branch tertiary key without disturbing the category ordering)
     *  plus the story's selected tag ids off the per-row concat. Types sort by the owner's tag_types.position (it rides column g). Retired
     *  synonyms never offer as checkboxes: wrangling is the taxonomy
     *  control point, and a synonym checked today would silently store its
     *  canonical. @return array{0: array<int, array{name: string, pos: int, tags: array<int, string>}>, 1: string[]} */
    public static function tagGroups(array $rows): array
    {
        $groups = [];
        $selected = [];
        foreach ($rows as $r) {
            if ($r['k'] !== 'tag') continue;
            if ($selected === []) {
                $selected = array_filter(explode(',', (string) ($r['e'] ?? '')), 'strlen');
            }
            $typeId = (int) $r['d'];
            $groups[$typeId] ??= ['name' => (string) $r['c'], 'pos' => (int) ($r['g'] ?? 0), 'tags' => []];
            if ($r['a'] === null || $r['f'] !== null) continue; // empty type or retired synonym
            $groups[$typeId]['tags'][(int) $r['a']] = (string) $r['b'];
        }
        foreach ($groups as &$g) {
            asort($g['tags'], SORT_STRING);
        }
        unset($g);
        // The owner's tag type order (position), then id for a stable tie.
        uksort($groups, static fn (int $a, int $b): int => [$groups[$a]['pos'], $a] <=> [$groups[$b]['pos'], $b]);
        return [$groups, array_values($selected)];
    }

    /** View-shaping fold over formData's 'sug' rows: this viewer's pending
     *  and rejected suggestions for the story, keyed by tag type id so the
     *  view can look a type's rows up beside its tagGroups checkboxes.
     *  @return array<int, array{pending: list<array{id: int, name: string}>, rejected: list<array{id: int, name: string}>}> */
    public static function suggestionGroups(array $rows): array
    {
        $groups = [];
        foreach ($rows as $r) {
            if ($r['k'] !== 'sug') continue;
            $typeId = (int) $r['d'];
            $groups[$typeId] ??= ['pending' => [], 'rejected' => []];
            $row = ['id' => (int) $r['a'], 'name' => (string) $r['b']];
            $groups[$typeId][$r['e'] === 'rejected' ? 'rejected' : 'pending'][] = $row;
        }
        return $groups;
    }

    /** @return string[] */
    public function categorySlugs(int $storyId): array
    {
        return array_column($this->db->all(
            'SELECT c.slug FROM story_categories sc JOIN categories c ON c.id = sc.category_id WHERE sc.story_id = ?',
            [$storyId]), 'slug');
    }

    /** Purge coordinates shared by every write return (plan review finding 18):
     *  the confirmed series slugs containing the story plus the profile slugs
     *  of the author and every coauthor. Cache::purgeStory consumes both, so a member story
     *  changing refreshes its series pages and the author's profile pages. */
    public function purgeData(int $storyId, int $authorId): array
    {
        return [
            (new SeriesRepository($this->db))->seriesSlugsForStory($storyId),
            // The author first, then every coauthor: a coauthored story sits on
            // each coauthor's profile shelf too, so their pages go stale with it.
            // So does every favorite shelf that holds it.
            array_values(array_unique(array_filter(array_column($this->db->all(
                'SELECT profile_slug FROM users WHERE id = ?
                 UNION ALL
                 SELECT u.profile_slug FROM coauthors ca JOIN users u ON u.id = ca.user_id WHERE ca.story_id = ?
                 UNION ALL
                 SELECT u.profile_slug FROM favorites f JOIN users u ON u.id = f.user_id WHERE f.story_id = ?',
                [$authorId, $storyId, $storyId]), 'profile_slug'), fn ($s) => (string) $s !== ''))),
            (new \App\Repositories\ChallengesRepository($this->db))->slugsForStory($storyId),
        ];
    }

    /** Story owner or admin STRICTLY (NOT the coauthor-inclusive story gate:
     *  coauthors gain editing rights, not coauthor-management rights, matching
     *  the owner/admin-only form section) adds; the coauthor must be a full
     *  member, not the author, not already attached. Returns the attached id. */
    public function addCoauthor(string $slug, string $penname, int $actorId): int
    {
        $story = $this->db->one(
            "SELECT s.id, s.author_id, (SELECT COUNT(*) FROM users v WHERE v.id = ? AND v.role = 'admin') is_admin
             FROM stories s WHERE s.slug = ?", [$actorId, $slug]);
        if ($story === null
            || ((int) $story['author_id'] !== $actorId && (int) $story['is_admin'] === 0)) {
            throw new \RuntimeException('not found');
        }
        $user = $this->db->one("SELECT id, email, penname, profile_slug FROM users WHERE penname = ? COLLATE NOCASE AND approved_at IS NOT NULL AND email_verified_at IS NOT NULL AND is_locked = 0", [$penname]);
        if ($user === null) throw new \RuntimeException('member not found');
        if ((int) $user['id'] === (int) $story['author_id']) throw new \RuntimeException('already the author');
        $guard = $this->db->query('INSERT OR IGNORE INTO coauthors (story_id, user_id) VALUES (?, ?)', [$story['id'], $user['id']]);
        if ($guard->rowCount() === 0) throw new \RuntimeException('already a coauthor');
        return (int) $user['id'];
    }

    /** Owner/admin may remove anyone; anyone may remove themselves (leave). */
    public function removeCoauthor(string $slug, int $targetId, int $actorId): bool
    {
        $story = $this->db->one(
            'SELECT s.id, s.author_id, (SELECT COUNT(*) FROM users v WHERE v.id = ? AND v.role = \'admin\') is_admin
             FROM stories s WHERE s.slug = ?', [$actorId, $slug]);
        if ($story === null) return false;
        if ($targetId !== $actorId && (int) $story['author_id'] !== $actorId && (int) $story['is_admin'] === 0) return false;
        $guard = $this->db->query('DELETE FROM coauthors WHERE story_id = ? AND user_id = ?', [$story['id'], $targetId]);
        return $guard->rowCount() > 0;
    }

    /** Chapter row + story context, owner/coauthor/admin gated; one query.
     *  For NEW chapters ($position null) the next position rides along
     *  (NULL row). With $rr, the NEW-chapter branch additionally admits FULL
     *  members on round-robin stories (the ownStory clause, s.round_robin
     *  here because this FROM is aliased): contributors reach the add-chapter
     *  form directly at /chapter/new/{slug}. The EDIT branch never carries
     *  the clause: chapters record no contributor, so a member editing their
     *  own chapter cannot be told apart from one editing a stranger's, and
     *  the edit surface stays story-side exactly like the update/delete
     *  writes it feeds. */
    public function chapterFormData(string $slug, ?int $position, int $userId, bool $rr = false): ?array
    {
        $chapterJoin = $position === null
            ? 'LEFT JOIN chapters ch ON ch.story_id = s.id AND ch.position = (SELECT COALESCE(MAX(position), 0) + 1 FROM chapters WHERE story_id = s.id)'
            : 'LEFT JOIN chapters ch ON ch.story_id = s.id AND ch.position = ' . (int) $position;
        $rrClause = $rr && $position === null
            ? " OR (CAST(? AS INTEGER) = 1 AND s.round_robin = 1 AND s.is_draft = 0
                       AND EXISTS (SELECT 1 FROM users m WHERE m.id = CAST(? AS INTEGER)
                            AND m.approved_at IS NOT NULL AND m.email_verified_at IS NOT NULL AND m.is_locked = 0))"
            : '';
        return $this->db->one(
            "SELECT s.id AS story_id, s.title AS story_title, s.slug, s.comic_view, ch.title, ch.notes_before, ch.content, ch.notes_after, ch.publish_at, ch.position,
                    ch.id AS chapter_id, ch.access_hash, ch.is_draft, ch.validated AS chapter_validated, s.is_draft AS story_draft, ch.updated_at AS saved_at,
                    CASE WHEN s.access_hash IS NOT NULL OR ch.access_hash IS NOT NULL THEN 1 ELSE 0 END AS recovery_protected,
                    CASE WHEN s.is_draft = 1 THEN " . $this->draftStoryJson($userId) . " END AS story_json" . Gate::column('chapter', 'ch', 'gate') . Gate::column('story', 's', 'gate_story') . Gate::column('editor', 'ch', 'gate_editor') . ",
                    (SELECT json_group_array(json_object('position', c.position, 'title', c.title, 'words', c.word_count, 'publish_at', c.publish_at, 'draft', c.is_draft, 'pages', c.pages))
                     FROM (SELECT position, title, word_count, publish_at, is_draft,
                                  CASE WHEN s.comic_view IS NULL THEN 0 ELSE " . \App\Comic::pagesSql('content') . " END AS pages
                           FROM chapters WHERE story_id = s.id ORDER BY position) c) AS contents_json
             FROM stories s {$chapterJoin}
             WHERE s.slug = ? AND s.deleted_at IS NULL
               AND (s.author_id = ?
                    OR EXISTS (SELECT 1 FROM coauthors ca WHERE ca.story_id = s.id AND ca.user_id = ?)
                    OR EXISTS (SELECT 1 FROM users u WHERE u.id = ? AND u.role = 'admin')" . $rrClause . ")" . ($position === null ? '' : ' AND ch.id IS NOT NULL'),
            $rr && $position === null
                ? [$slug, $userId, $userId, $userId, 1, $userId]
                : [$slug, $userId, $userId, $userId]);
    }

    /** The story-form answers of a DRAFT story as one JSON column of the
     *  chapter editor's single statement (the CASE around it keeps every other
     *  chapter page from paying for it). It carries the story's own fields,
     *  its selected id lists and the whole taxonomy, so the editor can show
     *  the story rows without a second query; storyFormRows() turns it back
     *  into formData's row shape. $userId is cast to int and inlined only
     *  because this SQL text is built once per call and never concatenates
     *  anything else the caller controls. */
    private function draftStoryJson(int $userId): string
    {
        $u = (int) $userId;
        return "json_object(
            'title', s.title, 'summary', s.summary, 'notes', s.notes, 'rating_id', s.rating_id, 'completed', s.completed,
            'restricted', s.is_restricted, 'language', s.language, 'round_robin', s.round_robin, 'gift_to', s.gift_to,
            'is_original', s.is_original, 'comic_view', s.comic_view, 'has_password', CASE WHEN s.access_hash IS NOT NULL THEN 1 ELSE 0 END,
            'admin', (SELECT COUNT(*) FROM users va WHERE va.id = {$u} AND va.role = 'admin'),
            'pseuds', (SELECT json_group_array(json_array(ps.id, ps.name,
                        CASE WHEN s.author_id = ps.user_id THEN s.pseud_id IS ps.id
                             ELSE EXISTS (SELECT 1 FROM coauthors c6 WHERE c6.story_id = s.id AND c6.user_id = ps.user_id AND c6.pseud_id = ps.id) END))
                      FROM pseuds ps WHERE ps.user_id = {$u}
                        AND (s.author_id = ps.user_id OR EXISTS (SELECT 1 FROM coauthors c7 WHERE c7.story_id = s.id AND c7.user_id = ps.user_id))),
            'cat_ids', (SELECT GROUP_CONCAT(sc.category_id) FROM story_categories sc WHERE sc.story_id = s.id),
            'tag_ids', (SELECT GROUP_CONCAT(st.tag_id) FROM story_tags st WHERE st.story_id = s.id),
            'char_ids', (SELECT GROUP_CONCAT(sh.character_id) FROM story_characters sh WHERE sh.story_id = s.id),
            'cats', (SELECT json_group_array(json_array(c.id, c.name, c.slug, c.position, c.locked)) FROM categories c),
            'ratings', (SELECT json_group_array(json_array(r.id, r.label, r.position, r.is_adult, r.warning_text)) FROM ratings r),
            'tags', (SELECT json_group_array(json_array(t.id, t.name, tt.name, tt.id, t.canonical_id, tt.position)) FROM tag_types tt LEFT JOIN tags t ON t.tag_type_id = tt.id),
            'chars', (SELECT json_group_array(json_array(ch2.id, ch2.name, cc.name, ch2.category_id)) FROM characters ch2 LEFT JOIN categories cc ON cc.id = ch2.category_id),
            'sugs', (SELECT json_group_array(json_array(ts.id, ts.name, tt2.name, tt2.id, ts.status))
                     FROM tag_suggestions ts JOIN tag_types tt2 ON tt2.id = ts.tag_type_id
                     WHERE ts.story_id = s.id AND (ts.suggested_by = {$u} OR (SELECT COUNT(*) FROM users sa WHERE sa.id = {$u} AND sa.role = 'admin') = 1))
        )";
    }

    /** formData-shaped rows ('cat', 'r', 'tag', 'ch', 'sug') from a draft
     *  story's story_json, so the same static folds and the same field partial
     *  serve both editors. @return array[] */
    public static function storyFormRows(?string $json): array
    {
        $j = json_decode((string) $json, true);
        if (!is_array($j)) return [];
        $rows = [];
        $blank = ['g' => null, 'h' => null, 'i' => null, 'j' => null, 'n' => null, 'o' => null, 'p' => null, 'q' => null, 'l' => null, 'm' => null, 'r' => null];
        // SQLite hands a nested json_group_array back as text or as a decoded array, depending on subtype survival.
        $list = static fn ($v): array => is_string($v) ? (json_decode($v, true) ?: []) : (is_array($v) ? $v : []);
        foreach ($list($j['cats'] ?? null) as $c) {
            $rows[] = ['k' => 'cat', 'a' => $c[0], 'b' => $c[1], 'c' => $c[2], 'd' => $c[3], 'e' => $c[4], 'f' => (int) ($j['admin'] ?? 0)] + $blank;
        }
        foreach ($list($j['ratings'] ?? null) as $r) {
            $rows[] = ['k' => 'r', 'a' => $r[0], 'b' => $r[1], 'c' => null, 'd' => $r[2], 'e' => $r[3], 'f' => $r[4]] + $blank;
        }
        $tagSel = (string) ($j['tag_ids'] ?? '');
        foreach ($list($j['tags'] ?? null) as $t) {
            $rows[] = ['k' => 'tag', 'a' => $t[0], 'b' => $t[1], 'c' => $t[2], 'd' => $t[3], 'e' => $tagSel, 'f' => $t[4]] + array_merge($blank, ['g' => $t[5]]);
        }
        $charSel = (string) ($j['char_ids'] ?? '');
        foreach ($list($j['chars'] ?? null) as $c) {
            $rows[] = ['k' => 'ch', 'a' => $c[0], 'b' => $c[1], 'c' => $c[2], 'd' => $c[3] ?? 0, 'e' => $charSel, 'f' => $c[3]] + $blank;
        }
        foreach ($list($j['sugs'] ?? null) as $x) {
            $rows[] = ['k' => 'sug', 'a' => $x[0], 'b' => $x[1], 'c' => $x[2], 'd' => $x[3], 'e' => $x[4], 'f' => null] + $blank;
        }
        foreach ($list($j['pseuds'] ?? null) as $x) {
            $rows[] = ['k' => 'ps', 'a' => $x[0], 'b' => $x[1], 'c' => null, 'd' => $x[1], 'e' => $x[2], 'f' => null] + $blank;
        }
        return $rows;
    }

    /** @return array{0: array, 1: array, 2: string, 3: array} category slugs,
     *  series slugs, author profile slug, challenge slugs (purge coordinates).
     *  $rr is the roundrobin flag: the only write the rr expansion opens
     *  (update/delete stay story-side; chapters record no contributor to gate
     *  edits by). $accessHash arrives pre-hashed (the controller hashes the
     *  form's raw input; a NULL means open). */
    public function createChapter(string $slug, int $userId, string $title, string $content, string $before, string $after, bool $validated, ?string $publishAt = null, bool $rr = false, ?string $accessHash = null, ?callable $inTransaction = null, bool $draft = false, ?array $storyAnswers = null): array
    {
        $story = $this->ownStory($slug, $userId, $rr);
        $newSlug = $slug;
        if ($storyAnswers !== null && \App\Slug::make($storyAnswers['title']) !== \App\Slug::make($story['title'])) {
            $newSlug = \App\Slug::unique(fn(string $x): bool => $this->slugTaken($x), \App\Slug::make($storyAnswers['title']));
        }
        $words = \App\Markdown::wordCount($content);
        // Scheduling is explicit: a publish_at holds the chapter at validated = 0
        // regardless of the author's auto-validate standing (it goes live when
        // releaseDue fires, not before).
        // A draft is never live and never waits in the moderation queue.
        $live = (!$draft && $validated && $publishAt === null);
        $this->db->begin();
        try {
            [$newId, $newPosition] = $this->insertChapter((int) $story['id'], $title, $content, $before, $after, (bool) $live, $publishAt, $accessHash, $draft, $validated);
            $this->touchStory($story['id']);
            $suggestOut = [];
            if ((int) $story['is_draft'] === 1) {
                // A chapter going out on a draft story promotes it (see promoteStory); a
                // draft chapter leaves it waiting. The answers ride along when the form had them.
                if ($storyAnswers !== null) {
                    $suggestOut = $this->writeStory((int) $story['id'], $newSlug, $this->accessValue($storyAnswers['access_clear'], $storyAnswers['access_password'], $story['access_hash'] ?? null), $storyAnswers + ['userId' => $userId]);
                } else {
                    $newSlug = $slug;
                }
                if (!$draft) $this->promoteStory((int) $story['id'], $validated, $publishAt !== null);
            } else {
                $newSlug = $slug;
            }
            // The hook gets the new position too: a draft save lands on its own editor page.
            if ($inTransaction !== null) $inTransaction($newId, $newPosition, $newSlug); // rides the chapter's own commit (the JSON save key)
            $this->db->commit();
            [$seriesSlugs, $authorSlug, $challengeSlugs] = $this->purgeData((int) $story['id'], (int) $story['author_id']);
            return [$this->categorySlugs((int) $story['id']), $seriesSlugs, $authorSlug, $challengeSlugs, $newSlug, $suggestOut];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** The chapter row at the story's next position, inside the caller's
     *  transaction (no begin or commit here). @return array{0: int, 1: int} id, position */
    private function insertChapter(int $storyId, string $title, string $content, string $before, string $after, bool $live,
                                   ?string $publishAt, ?string $accessHash, bool $draft, bool $auto): array
    {
        $this->db->query(
            'INSERT INTO chapters (story_id, position, title, notes_before, content, notes_after, validated, word_count, publish_at, access_hash, is_draft, release_cleared)
             SELECT ?, COALESCE(MAX(position), 0) + 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ? FROM chapters WHERE story_id = ?',
            [$storyId, $title, $before, $content, $after, $live ? 1 : 0, \App\Markdown::wordCount($content), $publishAt, $accessHash, $draft ? 1 : 0,
             $this->clearance($auto, $publishAt, $draft), $storyId]);
        $id = (int) $this->db->lastInsertId();
        return [$id, (int) $this->db->one('SELECT position FROM chapters WHERE id = ?', [$id])['position']];
    }

    /** This instant in the canonical publish_at form, so strings compare as times. */
    private function now(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }

    /** chapters.release_cleared, what lets a scheduled chapter go out: 0 not
     *  yet, 1 scheduled by a writer who publishes without review, 2 approved by
     *  a moderator (so it also leaves the queue). Only a schedule holds it. */
    private function clearance(bool $auto, ?string $publishAt, bool $draft, int $earned = 0): int
    {
        return $publishAt === null || $draft ? 0 : max($earned, $auto ? 1 : 0);
    }

    /** @return array{0: array, 1: array, 2: string, 3: array} */
    public function updateChapter(string $slug, int $position, int $userId, string $title, string $content, string $before, string $after, ?string $publishAt = null, ?string $accessPassword = null, bool $accessClear = false, ?string $expectedRevision = null, ?callable $inTransaction = null, bool $draft = false, bool $autoValidate = false, ?array $storyAnswers = null): array
    {
        $story = $this->ownStory($slug, $userId);
        $newSlug = $slug;
        if ($storyAnswers !== null && \App\Slug::make($storyAnswers['title']) !== \App\Slug::make($story['title'])) {
            $newSlug = \App\Slug::unique(fn(string $x): bool => $this->slugTaken($x), \App\Slug::make($storyAnswers['title']));
        }
        $this->db->begin();
        try {
            // Keep the version read and write in one transaction. A competing
            // WAL writer after this read makes the write fail, never overwrite.
            $current = $this->db->one(
                'SELECT ch.id AS chapter_id, ch.title, ch.content, ch.notes_before, ch.notes_after,
                        ch.publish_at, ch.access_hash, ch.is_draft, ch.release_cleared, s.is_draft AS story_draft,
                        CASE WHEN s.access_hash IS NOT NULL OR ch.access_hash IS NOT NULL THEN 1 ELSE 0 END AS recovery_protected'
                   . Gate::column('chapter', 'ch', 'gate') . '
                   FROM chapters ch JOIN stories s ON s.id = ch.story_id
                   WHERE ch.story_id = ? AND ch.position = ?', [$story['id'], $position]
            );
            if ($current === null) throw new \RuntimeException('not found');
            if ($expectedRevision !== null && !hash_equals(\App\ChapterRevision::of($current), $expectedRevision)) {
                throw new \App\ChapterChanged($current);
            }
            // A gated row holds only its teaser. The caller's earlier look can be stale: ask again where the write is.
            if (($current['gate'] ?? null) !== null
                    && ($to = Gate::redirect('edit', ['slug' => $slug, 'position' => $position, 'value' => (string) $current['gate']])) !== null) {
                throw new \App\ChapterGated($to);
            }
            $accessValue = $this->accessValue($accessClear, $accessPassword, $current['access_hash']);
            // The schedule follows the form: the input repopulates from the row
            // (chapterFormData selects publish_at), so an untouched schedule
            // round-trips and an emptied field clears it. A live chapter with a
            // stray publish_at is inert: releaseDue's WHERE demands validated = 0.
            // Draft state: saving as a draft hides the chapter (validated = 0,
            // is_draft = 1). Publishing a draft clears the flag and goes live
            // the way a new chapter would: validated only for an auto-validating
            // author with no schedule, otherwise it waits (queue or release).
            // A chapter that was never a draft keeps its validated state.
            $wasDraft = (int) $current['is_draft'] === 1;
            // Clearance belongs to the text: a new time keeps it, new words earn it again.
            $sameText = [$title, $before, $content, $after] === [(string) $current['title'], (string) $current['notes_before'], (string) $current['content'], (string) $current['notes_after']];
            $cleared = $this->clearance($autoValidate, $publishAt, $draft, $sameText ? (int) $current['release_cleared'] : 0);
            $this->db->query('UPDATE chapters SET title = ?, notes_before = ?, content = ?, notes_after = ?,
                              word_count = ?, publish_at = ?, access_hash = ?, updated_at = ?, is_draft = ?, release_cleared = ?,
                              validated = CASE WHEN CAST(? AS INTEGER) = 1 THEN 0 WHEN CAST(? AS INTEGER) = 1 OR (validated = 0 AND publish_at IS NOT NULL) THEN CAST(? AS INTEGER) ELSE validated END
                              WHERE story_id = ? AND position = ?',
                [$title, $before, $content, $after, \App\Markdown::wordCount($content), $publishAt, $accessValue, date('c'), $draft ? 1 : 0, $cleared,
                 $draft ? 1 : 0, $wasDraft ? 1 : 0, ($autoValidate && $publishAt === null) ? 1 : 0, $story['id'], $position]);
            $this->touchStory($story['id']);
            $suggestOut = [];
            if ((int) $current['story_draft'] === 1) {
                // The story still waits as a draft: its answers (when the form
                // carried them) ride this save, and publishing a chapter
                // promotes it in the same transaction. Once promoted it is
                // never a draft again.
                if ($storyAnswers !== null) {
                    $suggestOut = $this->writeStory((int) $story['id'], $newSlug, $this->accessValue($storyAnswers['access_clear'], $storyAnswers['access_password'], $story['access_hash'] ?? null), $storyAnswers + ['userId' => $userId]);
                } else {
                    $newSlug = $slug;
                }
                if (!$draft) $this->promoteStory((int) $story['id'], $autoValidate, $publishAt !== null);
            } else {
                $newSlug = $slug;
            }
            if ($inTransaction !== null) $inTransaction((int) $current['chapter_id'], $position, $newSlug);
            $this->db->commit();
            [$seriesSlugs, $authorSlug, $challengeSlugs] = $this->purgeData((int) $story['id'], (int) $story['author_id']);
            return [$this->categorySlugs((int) $story['id']), $seriesSlugs, $authorSlug, $challengeSlugs, $newSlug, $suggestOut];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }


    /** The post-password trio both save paths share: the clear checkbox
     *  wins; a non-empty password is hashed here (raw input is never
     *  stored, never passed through); otherwise unchanged. */
    private function accessValue(bool $clear, ?string $password, ?string $current): ?string
    {
        return $clear
            ? null
            : ($password !== '' && $password !== null ? password_hash($password, PASSWORD_DEFAULT) : $current);
    }

    /** @return array{0: array, 1: array, 2: string, 3: array} */
    public function deleteChapter(string $slug, int $position, int $userId): array
    {
        $story = $this->ownStory($slug, $userId);
        $this->db->begin();
        try {
            if (Gate::current() !== null) {
                $doomed = $this->db->one('SELECT id FROM chapters WHERE story_id = ? AND position = ?', [$story['id'], $position]);
                if ($doomed !== null) Gate::beforeDelete($this->db, 'chapter', (int) $doomed['id']);
            }
            // Bookmarks go first, inside the same transaction: a bare chapter
            // delete would strand member rows whose fold LEFT JOIN then
            // yields a null position (un-removable; bookmarkRemove cannot
            // resolve the chapter). Review CRITICAL.
            $this->db->query('DELETE FROM bookmarks WHERE chapter_id IN (SELECT id FROM chapters WHERE story_id = ? AND position = ?)', [$story['id'], $position]);
            $this->db->query('DELETE FROM chapters WHERE story_id = ? AND position = ?', [$story['id'], $position]);
            $this->db->query('UPDATE chapters SET position = position - 1 WHERE story_id = ? AND position > ?', [$story['id'], $position]);
            $this->touchStory($story['id']);
            $this->db->commit();
            [$seriesSlugs, $authorSlug, $challengeSlugs] = $this->purgeData((int) $story['id'], (int) $story['author_id']);
            return [$this->categorySlugs((int) $story['id']), $seriesSlugs, $authorSlug, $challengeSlugs];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** A draft story leaves draft state when its first chapter is published,
     *  inside the caller's transaction. An auto-validating author with no
     *  schedule goes live; a scheduled one stays hidden (is_draft = 1) until
     *  releaseDue approves the chapter; anyone else waits in the story queue
     *  (validated = 0, is_draft = 0). Never moves a story back to a draft. */
    private function promoteStory(int $storyId, bool $auto, bool $scheduled): void
    {
        if ($auto && $scheduled) return;
        $this->db->query('UPDATE stories SET validated = ?, is_draft = 0, updated_at = ? WHERE id = ? AND is_draft = 1',
            [$auto ? 1 : 0, date('c'), $storyId]);
    }

    /** Updated-at + live word-count rollup, called inside the caller's transaction. */
    private function touchStory(int $storyId): void
    {
        $this->db->query('UPDATE stories SET updated_at = ?,
                          word_count = (SELECT COALESCE(SUM(word_count), 0) FROM chapters WHERE story_id = ? AND is_draft = 0)
                          WHERE id = ?', [date('c'), $storyId, $storyId]);
    }

    /** Queue page in ONE query: the moderator gate is the zeroth branch.
     *  k='0gate' sorts ahead of every content row, so the LIMIT window can
     *  never cut it (a missing gate row reads as non-moderator = 403).
     *  No 'gate' row in the result = caller is not a moderator (403).
     *  Story and chapter rows carry what is known about the author in f:
     *  joined|stories posted|removed while waiting|reports on their stories.
     *  g is the opening the decision reads (a story's summary, a chapter's
     *  first lines) and h its word count; both ride the same statement. */
    public function queueRows(int $userId): array
    {
        // A gate's hold on a waiting story or chapter rides the same statement, as r.
        $story = Gate::expr('queue_story', 's');
        $chapter = Gate::expr('queue_chapter', 'ch');
        $held = fn (string $expr, string $as = ''): string => $story . $chapter === '' ? '' : ', ' . ($expr === '' ? 'NULL' : "({$expr})") . $as;
        return $this->db->all(
            "SELECT '0gate' AS k, u.id AS a, u.penname AS b, u.role AS c, " . (Gate::expr('queue', 'u') === '' ? 'NULL' : '(' . Gate::expr('queue', 'u') . ')') . " AS d, NULL AS e, NULL AS f, NULL AS g, NULL AS h, NULL AS i, NULL AS j, NULL AS m, NULL AS n, NULL AS o, NULL AS p, NULL AS q" . $held('', ' AS r') . "
             FROM users u WHERE u.id = ? AND u.role IN ('moderator', 'admin')
             UNION ALL
             SELECT 'story', s.id, s.title, s.slug, " . \App\Pseud::byline('au', 's.pseud_id') . ", s.updated_at, " . self::AUTHOR_FACTS . ", substr(s.summary, 1, 600) || CASE WHEN length(s.summary) > 600 THEN '...' ELSE '' END, s.word_count, " . self::STORY_PANE . $held($story) . "
             FROM stories s JOIN users au ON au.id = s.author_id
             WHERE " . self::WAITING_STORY . "
             UNION ALL
             SELECT 'chapter', ch.id, ch.title, s.slug, " . \App\Pseud::byline('au', 's.pseud_id') . ", ch.updated_at, " . self::AUTHOR_FACTS . ", substr(ch.content, 1, 600) || CASE WHEN length(ch.content) > 600 THEN '...' ELSE '' END, ch.word_count, " . self::CHAPTER_PANE . $held($chapter) . "
             FROM chapters ch JOIN stories s ON s.id = ch.story_id JOIN users au ON au.id = s.author_id
             WHERE " . self::WAITING_CHAPTER . "
             UNION ALL
             SELECT 'member', us.id, us.penname, us.email, NULL, us.created_at, NULL, NULL, NULL, " . self::NO_PANE . $held('') . "
             FROM users us WHERE " . self::WAITING_MEMBER . "
             UNION ALL
             SELECT 'report', rp.id, rp.reason, COALESCE(st.slug, ''), (SELECT body FROM reviews rb WHERE rb.id = rp.review_id), rp.created_at, NULL, NULL, NULL, " . self::NO_PANE . $held('') . "
             FROM reports rp LEFT JOIN stories st ON st.id = rp.story_id
             WHERE rp.resolved_at IS NULL
             UNION ALL
             SELECT '1takedown', td.id, td.path, td.complainant_name, td.email, td.created_at, td.signature, NULL, NULL, " . self::NO_PANE . $held('') . "
             FROM takedown_requests td WHERE td.status = 'suspended'
             ORDER BY k, e LIMIT 151", [$userId]);
    }

    /** Where a waiting row is reviewed instead of approved from the queue, or null. */
    public function reviewElsewhere(string $kind, int $id): ?string
    {
        [$table, $alias] = $kind === 'story' ? ['stories', 's'] : ['chapters', 'ch'];
        $expr = Gate::expr('queue_' . $kind, $alias);
        if ($expr === '') return null;
        $row = $this->db->one("SELECT ({$expr}) AS held FROM {$table} {$alias} WHERE {$alias}.id = ?", [$id]);
        return Gate::approval($kind, $id, $row['held'] ?? null);
    }

    /** Approve a story and every chapter under it; a chapter scheduled for
     *  later keeps its time (see approveChapter). Returns [slug, cats,
     *  seriesSlugs, authorSlug, challengeSlugs] (purge coordinates) or null. */
    public function approveStory(int $storyId): ?array
    {
        $story = $this->db->one('SELECT id, slug, author_id FROM stories WHERE id = ? AND validated = 0 AND is_draft = 0 AND deleted_at IS NULL', [$storyId]);
        if ($story === null) return null;
        $cats = $this->categorySlugs((int) $story['id']);
        $this->db->begin();
        try {
            $this->db->query('UPDATE stories SET validated = 1, updated_at = ? WHERE id = ?', [date('c'), $story['id']]);
            if (\App\Features::on('releases')) {
                $this->db->query('UPDATE chapters SET release_cleared = 2 WHERE story_id = ? AND is_draft = 0 AND validated = 0 AND publish_at > ?', [$story['id'], $this->now()]);
            }
            $this->db->query('UPDATE chapters SET validated = 1 WHERE story_id = ? AND is_draft = 0 AND NOT (release_cleared = 2 AND publish_at IS NOT NULL)', [$story['id']]);
            $this->db->commit();
            [$seriesSlugs, $authorSlug, $challengeSlugs] = $this->purgeData((int) $story['id'], (int) $story['author_id']);
            return [(string) $story['slug'], $cats, $seriesSlugs, $authorSlug, $challengeSlugs];
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
    }

    /** Approval of a chapter scheduled for later clears it and leaves it for
     *  releaseDue; the sixth element says so, and nothing is announced yet. With
     *  releases off nothing would ever release it, so it publishes at once.
     *  @return array{0: string, 1: array, 2: array, 3: string, 4: array, 5?: bool}|null */
    public function approveChapter(int $chapterId): ?array
    {
        $ch = $this->db->one(
            'SELECT ch.id, ch.story_id, ch.publish_at, s.slug, s.author_id FROM chapters ch JOIN stories s ON s.id = ch.story_id
             WHERE ch.id = ? AND ch.validated = 0 AND ch.is_draft = 0 AND s.deleted_at IS NULL', [$chapterId]);
        if ($ch === null) return null;
        $cats = $this->categorySlugs((int) $ch['story_id']);
        if ($ch['publish_at'] !== null && $ch['publish_at'] > $this->now() && \App\Features::on('releases')) {
            $this->db->query('UPDATE chapters SET release_cleared = 2 WHERE id = ?', [$ch['id']]);
            [$seriesSlugs, $authorSlug, $challengeSlugs] = $this->purgeData((int) $ch['story_id'], (int) $ch['author_id']);
            return [(string) $ch['slug'], $cats, $seriesSlugs, $authorSlug, $challengeSlugs, true];
        }
        $this->db->begin();
        try {
            // The publish_at clear is a no-op on the queue path (it is already
            // NULL there) and the release path's exit: an approved chapter
            // holds no schedule left to honor.
            $this->db->query('UPDATE chapters SET validated = 1, publish_at = NULL, updated_at = ? WHERE id = ?', [date('c'), $ch['id']]);
            $this->db->query('UPDATE stories SET updated_at = ? WHERE id = ?', [date('c'), $ch['story_id']]);
            // A scheduled first chapter releasing is what takes a draft story live.
            $this->db->query('UPDATE stories SET validated = 1, is_draft = 0 WHERE id = ? AND is_draft = 1', [$ch['story_id']]);
            $this->db->commit();
            [$seriesSlugs, $authorSlug, $challengeSlugs] = $this->purgeData((int) $ch['story_id'], (int) $ch['author_id']);
            return [(string) $ch['slug'], $cats, $seriesSlugs, $authorSlug, $challengeSlugs];
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
    }

    /** Release every due scheduled chapter through the queue's own
     *  approveChapter, so the notify hooks and the purge coordinates ride
     *  the same flip the moderation queue uses. Idempotent by construction:
     *  the WHERE demands validated = 0 plus a due publish_at, and
     *  approveChapter clears both. Where the site reviews submissions, only a
     *  cleared chapter is due; the rest wait in the queue. The canonical Y-m-d\TH:i:s\Z storage makes
     *  the lexicographic compare against strftime's %f-instant exact.
     *  @return array<int, array{0: string, 1: array, 2: array, 3: string, 4: int}>
     *  per row: story slug, category slugs, series slugs, author profile
     *  slug, story id (the arm's purge + fan-out coordinates) */
    public function releaseDue(bool $reviewRequired = true): array
    {
        $due = $this->db->all(
            "SELECT ch.id, ch.story_id FROM chapters ch JOIN stories s ON s.id = ch.story_id
             WHERE ch.validated = 0 AND ch.is_draft = 0 AND ch.publish_at IS NOT NULL
               AND ch.publish_at <= strftime('%Y-%m-%dT%H:%M:%fZ', 'now')
               AND s.deleted_at IS NULL
               AND NOT EXISTS (SELECT 1 FROM moved_addresses m WHERE m.kind = 'story' AND m.source = s.slug)" . ($reviewRequired ? ' AND ch.release_cleared > 0' : ''));
        $released = [];
        foreach ($due as $row) {
            $coords = $this->approveChapter((int) $row['id']);
            if ($coords === null) continue; // raced to approved or vanished between the two queries
            // The database may hold it again (an installation's own rule): then nothing went live to announce.
            if ($this->db->one('SELECT 1 FROM chapters WHERE id = ? AND validated = 1', [(int) $row['id']]) === null) continue;
            $released[] = [$coords[0], $coords[1], $coords[2], $coords[3], $coords[4], (int) $row['story_id']];
        }
        return $released;
    }

    /** @return array{0: string, 1: array, 2: array, 3: string, 4: array}|null */
    public function removeStory(int $storyId): ?array
    {
        $story = $this->db->one('SELECT id, slug, author_id FROM stories WHERE id = ? AND deleted_at IS NULL AND validated = 0 AND is_draft = 0', [$storyId]);
        if ($story === null) return null;
        $cats = $this->categorySlugs((int) $story['id']);
        $this->db->begin();
        try {
            Gate::beforeDelete($this->db, 'story', (int) $story['id']);
            // The conditions ride the write too: a second moderator removing the same story at the same moment changes no row, so only one caller mails the author.
            $changed = $this->db->query('UPDATE stories SET deleted_at = ? WHERE id = ? AND validated = 0 AND is_draft = 0 AND deleted_at IS NULL', [date('c'), $story['id']])->rowCount();
            if ($changed !== 1) {
                $this->db->rollBack();
                return null;
            }
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
        [$seriesSlugs, $authorSlug, $challengeSlugs] = $this->purgeData((int) $story['id'], (int) $story['author_id']);
        return [(string) $story['slug'], $cats, $seriesSlugs, $authorSlug, $challengeSlugs];
    }

    /** @return array{0: string, 1: array, 2: array, 3: string, 4: array}|null */
    public function removeChapter(int $chapterId): ?array
    {
        $ch = $this->db->one(
            'SELECT ch.id, ch.story_id, ch.position, s.slug, s.author_id FROM chapters ch JOIN stories s ON s.id = ch.story_id
             WHERE ch.id = ? AND ch.validated = 0 AND ch.is_draft = 0 AND s.deleted_at IS NULL', [$chapterId]);
        if ($ch === null) return null;
        $cats = $this->categorySlugs((int) $ch['story_id']);
        $this->db->begin();
        try {
            Gate::beforeDelete($this->db, 'chapter', (int) $ch['id']);
            // Same stranding guard as deleteChapter (review CRITICAL); the
            // chapter here is unvalidated so bookmarks on it should not
            // exist, but validation states can flip.
            $this->db->query('DELETE FROM bookmarks WHERE chapter_id = ?', [$ch['id']]);
            // A queue page loaded before another moderator approved the
            // schedule must not delete it, so the delete itself checks.
            $gone = $this->db->query('DELETE FROM chapters WHERE id = ? AND validated = 0 AND NOT (release_cleared = 2 AND publish_at IS NOT NULL)', [$ch['id']]);
            if ($gone->rowCount() === 0) {
                $this->db->rollBack();
                return null;
            }
            $this->db->query('UPDATE chapters SET position = position - 1 WHERE story_id = ? AND position > ?',
                [$ch['story_id'], $ch['position']]);
            $this->db->commit();
            [$seriesSlugs, $authorSlug, $challengeSlugs] = $this->purgeData((int) $ch['story_id'], (int) $ch['author_id']);
            return [(string) $ch['slug'], $cats, $seriesSlugs, $authorSlug, $challengeSlugs];
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
    }

    /** Post-commit lookup for the notify hooks: story coordinates + the latest
     *  VALIDATED chapter (the thing followers can actually read). Null for a
     *  story the public cannot open: nobody is told about it. */
    public function storyForNotify(string $slug): ?array
    {
        return $this->db->one(
            "SELECT s.id AS story_id, s.author_id, s.title, s.slug,
                    COALESCE((SELECT c.position FROM chapters c WHERE c.story_id = s.id AND c.validated = 1
                              ORDER BY c.position DESC LIMIT 1), 0) AS latest_position,
                    (SELECT COUNT(*) FROM chapters c2 WHERE c2.story_id = s.id AND c2.validated = 1) AS live_chapters
             FROM stories s WHERE s.slug = ? AND s.deleted_at IS NULL AND s.validated = 1
               AND NOT EXISTS (SELECT 1 FROM moved_addresses m WHERE m.kind = 'story' AND m.source = s.slug)", [$slug]);
    }
}
