<?php // app/migrations/081_comics.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // NULL is an ordinary story. Otherwise the story is a comic, and the value is the view its creator chose.
        $db->query("ALTER TABLE stories ADD COLUMN comic_view TEXT CHECK (comic_view IN ('scroll', 'ltr', 'rtl'))");
        // Recorded at upload; NULL on rows stored before this.
        $db->query('ALTER TABLE author_images ADD COLUMN bytes INTEGER');
        $db->query('ALTER TABLE author_images ADD COLUMN width INTEGER');
        $db->query('ALTER TABLE author_images ADD COLUMN height INTEGER');
    }
    public function down(Kip\Database $db): void
    {
        $db->query('ALTER TABLE stories DROP COLUMN comic_view');
        foreach (['bytes', 'width', 'height'] as $column) $db->query('ALTER TABLE author_images DROP COLUMN ' . $column);
    }
};
