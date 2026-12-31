<?php // app/migrations/091_profile_field_staff_only.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // A profile field only staff may set (App\ProfileFields). Off for every
        // field that already exists, so members keep editing what they could.
        $db->query('ALTER TABLE profile_fields ADD COLUMN staff_only INTEGER NOT NULL DEFAULT 0');
        // Who wrote each answer: a link a member typed stays nofollow after
        // its field becomes staff only, until staff save it.
        $db->query('ALTER TABLE profile_field_values ADD COLUMN staff_set INTEGER NOT NULL DEFAULT 0');
    }
    public function down(Kip\Database $db): void
    {
        if (version_compare((string) $db->one('SELECT sqlite_version() v')['v'], '3.35', '<')) {
            throw new RuntimeException('DROP COLUMN needs SQLite >= 3.35, drop profile_field_values.staff_set and profile_fields.staff_only manually on this host');
        }
        $db->query('ALTER TABLE profile_field_values DROP COLUMN staff_set');
        $db->query('ALTER TABLE profile_fields DROP COLUMN staff_only');
    }
};
