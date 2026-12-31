<?php // app/src/ProfileFields.php
namespace App;

use Kip\Database;

/** Author profile fields the owner defines and members fill in. Three types:
 *  one line of text, a web link (http or https only), and yes/no. Values are
 *  checked when saved and again when shown, so a bad row written by any other
 *  route still cannot become a clickable `javascript:` link.
 *
 *  A field can be marked staff only. Members never see it on their settings
 *  form and their saves neither change nor clear it; staff (and server
 *  scripts, through set()) write it. */
final class ProfileFields
{
    public const TYPES = ['text', 'url', 'yesno'];
    public const MAX_FIELDS = 20;
    public const MAX_LABEL = 60;
    public const MAX_TEXT = 200;
    public const MAX_URL = 500;

    public function __construct(private Database $db) {}

    /** @return list<array{id:int,label:string,type:string,position:int,staff_only:bool}> */
    public function all(): array
    {
        return array_map(self::row(...), $this->db->all('SELECT id, label, type, position, staff_only FROM profile_fields ORDER BY position, id'));
    }

    public function find(int $id): ?array
    {
        $r = $this->db->one('SELECT id, label, type, position, staff_only FROM profile_fields WHERE id = ?', [$id]);
        return $r === null ? null : self::row($r);
    }

    private static function row(array $r): array
    {
        return ['id' => (int) $r['id'], 'label' => (string) $r['label'], 'type' => (string) $r['type'],
            'position' => (int) $r['position'], 'staff_only' => (int) $r['staff_only'] === 1];
    }

    /** Add a field at the end. Returns a lang key of the refusal or null. */
    public function add(string $label, string $type, bool $staffOnly = false): ?string
    {
        $label = $this->cleanLabel($label);
        if ($label === '') return 'profilefields.err_label';
        if (!\in_array($type, self::TYPES, true)) return 'profilefields.err_type';
        if ((int) $this->db->one('SELECT COUNT(*) c FROM profile_fields')['c'] >= self::MAX_FIELDS) return 'profilefields.err_many';
        $this->db->query('INSERT INTO profile_fields (label, type, staff_only, position) VALUES (?, ?, ?, (SELECT COALESCE(MAX(position), 0) + 1 FROM profile_fields))', [$label, $type, (int) $staffOnly]);
        return null;
    }

    public function rename(int $id, string $label): ?string
    {
        $label = $this->cleanLabel($label);
        if ($label === '') return 'profilefields.err_label';
        return $this->db->query('UPDATE profile_fields SET label = ? WHERE id = ?', [$label, $id])->rowCount() === 1 ? null : 'profilefields.err_missing';
    }

    /** Turn "set by staff only" on or off. Answers already given stay. */
    public function setStaffOnly(int $id, bool $staffOnly): ?string
    {
        return $this->db->query('UPDATE profile_fields SET staff_only = ? WHERE id = ?', [(int) $staffOnly, $id])->rowCount() === 1 ? null : 'profilefields.err_missing';
    }

    /** Swap a field with its neighbour above or below. Positions are
     *  renumbered 1..n first so ties and gaps can never leave a move stuck. */
    public function move(int $id, string $dir): ?string
    {
        if ($dir !== 'up' && $dir !== 'down') return 'profilefields.err_missing';
        $ids = array_column($this->all(), 'id');
        $i = array_search($id, $ids, true);
        if ($i === false) return 'profilefields.err_missing';
        $j = $dir === 'up' ? $i - 1 : $i + 1;
        if ($j >= 0 && $j < \count($ids)) [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
        $this->db->begin();
        try {
            foreach ($ids as $pos => $fid) $this->db->query('UPDATE profile_fields SET position = ? WHERE id = ?', [$pos + 1, $fid]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return null;
    }

    /** Delete a field; every member's answer to it goes with it (cascade). */
    public function delete(int $id): bool
    {
        return $this->db->query('DELETE FROM profile_fields WHERE id = ?', [$id])->rowCount() === 1;
    }

    /** Save a member's answers. $input maps field id => submitted string; a
     *  yes/no field is off when '' or '0' and on otherwise. Empty clears an
     *  answer; a field missing from $input was not on the form and is left
     *  alone. One bad value refuses the whole save, so nothing is half-saved. Staff-only
     *  fields are not part of this form: whatever $input holds for them is
     *  ignored and their stored values stay.
     *  @return ?array{0:string,1:string} [lang key, field label] of the refusal, or null */
    public function save(int $userId, array $input): ?array
    {
        return $this->write($userId, array_filter($this->all(), static fn(array $f): bool => !$f['staff_only']), $input, false);
    }

    /** The staff form's counterpart to save(): the staff-only fields and no
     *  others, under the same rules. The caller checks who is asking.
     *  @return ?array{0:string,1:string} */
    public function saveStaff(int $userId, array $input): ?array
    {
        return $this->write($userId, array_filter($this->all(), static fn(array $f): bool => $f['staff_only']), $input, true);
    }

    /** Set one field for one member, staff-only or not, and leave the rest
     *  alone. An empty value clears it; for a yes/no field so does '0', and
     *  anything else turns it on. For server scripts: it checks the value but
     *  not who is asking, and it does not purge cached pages (run
     *  `php bin/kip cache:clear` afterwards, and purge the CDN too if the site
     *  is behind one: cache:clear is local only) or write the activity log.
     *  @return ?string lang key of the refusal, or null */
    public function set(int $userId, int $fieldId, string $value): ?string
    {
        $field = $this->find($fieldId);
        if ($field === null) return 'profilefields.err_missing';
        $member = $this->db->one('SELECT email FROM users WHERE id = ?', [$userId]);
        if ($member === null || AccountSecurity::isDeletedEmail((string) $member['email'])) return 'profilefields.err_member';
        return $this->write($userId, [$field], [$fieldId => trim($value)], true, true)[0] ?? null;
    }

    /** Check every value for the given fields, then store them all or none.
     *  Each write re-checks the staff-only flag the field list was read with,
     *  so a switch made in between skips that field. $anyFlag (set()) writes
     *  either way and reports a field that vanished instead.
     *  @return ?array{0:string,1:string} */
    private function write(int $userId, array $fields, array $input, bool $byStaff, bool $anyFlag = false): ?array
    {
        $clean = [];
        foreach ($fields as $f) {
            if (!\array_key_exists($f['id'], $input)) continue; // not on the form that was sent
            $raw = \is_string($input[$f['id']]) ? $input[$f['id']] : '';
            $v = match ($f['type']) {
                'yesno' => $raw !== '' && $raw !== '0' ? '1' : '',
                'url' => $this->cleanUrl($raw),
                default => $this->cleanText($raw),
            };
            if ($v === null) return ['profilefields.err_url', $f['label']];
            $clean[] = [$f, $v, $anyFlag ? null : (int) $f['staff_only']];
        }
        $refused = null;
        $this->db->begin();
        try {
            foreach ($clean as [$f, $v, $flag]) {
                if ($v === '') {
                    $this->db->query('DELETE FROM profile_field_values WHERE user_id = ? AND field_id = (SELECT id FROM profile_fields WHERE id = ? AND staff_only = COALESCE(?, staff_only))', [$userId, $f['id'], $flag]);
                    continue;
                }
                $written = $this->db->query('INSERT INTO profile_field_values (user_id, field_id, value, staff_set)
                    SELECT ?, id, ?, ? FROM profile_fields WHERE id = ? AND staff_only = COALESCE(?, staff_only)
                    ON CONFLICT(user_id, field_id) DO UPDATE SET value = excluded.value, staff_set = excluded.staff_set', [$userId, $v, (int) $byStaff, $f['id'], $flag])->rowCount();
                if ($anyFlag && $written === 0) $refused = ['profilefields.err_missing', $f['label']];
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $refused;
    }

    /** The name a web link shows as: its host, without a leading "www." when a
     *  domain is left after it. */
    public static function hostLabel(string $url): string
    {
        return preg_replace('/^www\.(?=[^.]+\.[^.])/', '', mb_strtolower((string) parse_url($url, PHP_URL_HOST))) ?? '';
    }

    /** A link safe to put in an href, or null. http and https only, a real
     *  host, no spaces or control characters. */
    public static function safeUrl(string $url): ?string
    {
        $url = trim($url);
        if ($url === '' || \strlen($url) > self::MAX_URL || preg_match('/[\x00-\x20\x7f"<>\\\\]/', $url) === 1) return null;
        $p = parse_url($url);
        if ($p === false || !isset($p['scheme'], $p['host']) || !\in_array(strtolower($p['scheme']), ['http', 'https'], true)) return null;
        return filter_var($url, FILTER_VALIDATE_URL) === false ? null : $url;
    }

    /** '' for empty, the URL when safe, null when not. */
    private function cleanUrl(string $raw): ?string
    {
        $raw = trim($raw);
        return $raw === '' ? '' : self::safeUrl($raw);
    }

    private function cleanText(string $raw): string
    {
        // A bad byte would make preg_replace return null, which clears the answer.
        $raw = mb_scrub($raw, 'UTF-8');
        return mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $raw) ?? ''), 0, self::MAX_TEXT);
    }

    private function cleanLabel(string $raw): string
    {
        return mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $raw) ?? ''), 0, self::MAX_LABEL);
    }
}
