<?php
namespace App\Repositories;

use Kip\Database;

/** A member's pseuds: add, edit, delete, and which one a work is posted under. */
final class PseudRepository
{
    /** Imports may bring more; this only bounds what a form can create. */
    public const MAX_PER_MEMBER = 50;
    public const MAX_NAME = 40;
    public const MAX_DESCRIPTION = 500;

    public function __construct(private Database $db) {}

    /** The language key of the refusal, or null. $exceptId is the pseud being edited. */
    public function error(int $userId, string $name, string $description, ?int $exceptId = null): ?string
    {
        // the pen-name character set, one character allowed as on an OTW Archive
        if (mb_strlen($name) > self::MAX_NAME || preg_match('/^[\p{L}\p{M}0-9_.\'-]+(?: [\p{L}\p{M}0-9_.\'-]+)*$/u', $name) !== 1
            || preg_match('/[\p{L}0-9]/u', $name) !== 1) {
            return 'account.pseud_bad_name';
        }
        if (mb_strlen($description) > self::MAX_DESCRIPTION) return 'account.pseud_long_description';
        $row = $this->db->one('SELECT (SELECT penname FROM users WHERE id = ?) AS penname,
                EXISTS (SELECT 1 FROM pseuds WHERE user_id = ? AND name = ? AND id <> ?) AS taken,
                (SELECT COUNT(*) FROM pseuds WHERE user_id = ?) AS n',
            [$userId, $userId, $name, $exceptId ?? 0, $userId]);
        if ((int) $row['taken'] === 1 || mb_strtolower($name) === mb_strtolower((string) $row['penname'])) return 'account.pseud_taken';
        if ($exceptId === null && (int) $row['n'] >= self::MAX_PER_MEMBER) return 'account.pseud_limit';
        return null;
    }

    /** False when the name was taken between the check and the write. */
    public function add(int $userId, string $name, string $description): bool
    {
        return $this->db->query('INSERT OR IGNORE INTO pseuds (user_id, name, description, created_at) VALUES (?, ?, ?, ?)',
            [$userId, $name, $description, date('c')])->rowCount() === 1;
    }

    /** @return array{name: string, description: string}|null the member's own pseud */
    public function own(int $userId, int $id): ?array
    {
        return $this->db->one('SELECT name, description FROM pseuds WHERE id = ? AND user_id = ?', [$id, $userId]);
    }

    public function update(int $userId, int $id, string $name, string $description): bool
    {
        return $this->db->query('UPDATE OR IGNORE pseuds SET name = ?, description = ? WHERE id = ? AND user_id = ?',
            [$name, $description, $id, $userId])->rowCount() === 1;
    }

    /** Works posted under it go back to the pen name (ON DELETE SET NULL). */
    public function delete(int $userId, int $id): void
    {
        $this->db->query('DELETE FROM pseuds WHERE id = ? AND user_id = ?', [$id, $userId]);
    }

    /** Post a story under one of the actor's pseuds, as author or coauthor.
     *  0, or anyone else's pseud id, means the pen name. */
    public function assignStory(int $storyId, int $userId, int $pseudId): void
    {
        $own = '(SELECT id FROM pseuds WHERE id = ? AND user_id = ?)';
        $this->db->query("UPDATE stories SET pseud_id = {$own} WHERE id = ? AND author_id = ?", [$pseudId, $userId, $storyId, $userId]);
        $this->db->query("UPDATE coauthors SET pseud_id = {$own} WHERE story_id = ? AND user_id = ?", [$pseudId, $userId, $storyId, $userId]);
    }

    public function assignSeries(int $seriesId, int $userId, int $pseudId): void
    {
        $this->db->query('UPDATE series SET pseud_id = (SELECT id FROM pseuds WHERE id = ? AND user_id = ?) WHERE id = ? AND owner_id = ?',
            [$pseudId, $userId, $seriesId, $userId]);
    }
}
