<?php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        $db->query('ALTER TABLE nav_links ADD COLUMN show_in_header INTEGER NOT NULL DEFAULT 0');
    }

    public function down(Kip\Database $db): void
    {
        $db->query('ALTER TABLE nav_links DROP COLUMN show_in_header');
    }
};
