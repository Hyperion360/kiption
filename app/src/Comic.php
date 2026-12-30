<?php // app/src/Comic.php
namespace App;

use Kip\Database;

/** A comic is a story whose stories.comic_view is set; its episodes are ordinary chapters whose pages are Markdown
 *  images. This reads those pages back out of the chapter text and picks the view a reader sees. */
final class Comic
{
    public const VIEWS = ['scroll', 'ltr', 'rtl'];
    /** The reader's own choice, kept apart from the text settings cookie. */
    public const COOKIE = 'comic';

    private function __construct() {}

    /** A comic reads as one only while chapter images are switched on; without them there is nothing to lay out. */
    public static function active(?string $view): bool
    {
        return in_array($view, self::VIEWS, true) && Settings::on('chapter_images_on');
    }

    /** The view asked for in the address, else the one this device kept, else the creator's. */
    public static function view(mixed $asked, mixed $kept, string $default): string
    {
        foreach ([$asked, $kept, $default] as $view) {
            if (in_array($view, self::VIEWS, true)) return $view;
        }
        return 'scroll';
    }

    /** Chapter text as pages and the text between them: a line holding only images gives one page per image.
     *  @return list<array{text: string}|array{src: string, alt: string}> */
    public static function blocks(string $md): array
    {
        $image = '!\[([^\]\n]*)\]\((' . Markdown::WEB_URL . '|' . Markdown::LOCAL_IMAGE . ')\)';
        $out = [];
        $text = [];
        $flush = static function () use (&$out, &$text): void {
            $joined = trim(implode("\n", $text));
            if ($joined !== '') $out[] = ['text' => $joined];
            $text = [];
        };
        foreach (preg_split('/\r\n|\n|\r/', $md) ?: [] as $line) {
            if (preg_match('/^\s*(?:' . $image . '\s*+)++$/', $line) !== 1) {
                $text[] = $line;
                continue;
            }
            $flush();
            preg_match_all('/' . $image . '/', $line, $found, PREG_SET_ORDER);
            foreach ($found as $m) $out[] = ['src' => $m[2], 'alt' => $m[1]];
        }
        $flush();
        return $out;
    }

    /** One episode ready to print. Page items carry their number, anchor, size (local files only) and whether the file
     *  is gone; text items carry rendered HTML. The size is read from the file, so images stored before sizes were
     *  recorded are sized too and the page needs no second query.
     *  @return array{items: list<array<string, mixed>>, total: int} */
    public static function episode(string $md, int $episode, string $uploadsDir): array
    {
        $blocks = self::blocks($md);
        $total = count(array_filter($blocks, static fn(array $b): bool => isset($b['src'])));
        $items = [];
        $n = 0;
        $t = 0;
        foreach ($blocks as $b) {
            if (!isset($b['src'])) {
                $items[] = ['id' => 'e' . $episode . 't' . ++$t, 'html' => Markdown::render($b['text'], false, true)];
                continue;
            }
            $n++;
            $size = null;
            $missing = false;
            if ($b['src'][0] === '/') {
                $file = rtrim($uploadsDir, '/') . '/' . basename($b['src']);
                $missing = !is_file($file);
                if (!$missing) $size = @getimagesize($file) ?: null;
            }
            $items[] = [
                'id' => 'e' . $episode . 'p' . $n, 'n' => $n, 'src' => $b['src'],
                'alt' => trim($b['alt']) !== '' ? $b['alt'] : Lang::t('comic.page_alt', ['e' => $episode, 'n' => $n, 'total' => $total]),
                'width' => $size[0] ?? null, 'height' => $size[1] ?? null, 'missing' => $missing,
            ];
        }
        return ['items' => $items, 'total' => $total];
    }

    /** An episode's heading; an untitled one goes by its number. */
    public static function name(string $title, int $episode): string
    {
        return trim($title) !== '' ? trim($title) : Lang::t('comic.episode', ['n' => $episode]);
    }

    /** "Episode 3: Low Water"; a title that already opens with its own label stands as written. */
    public static function line(string $title, int $episode): string
    {
        $title = trim($title);
        if ($title === '') return Lang::t('comic.episode', ['n' => $episode]);
        return \App\Features\Reader\ChapterLabel::hasLabel($title) ? $title : Lang::t('comic.episode_title', ['n' => $episode, 'title' => $title]);
    }

    /** The close of an episode: its number, then its title when it has one. */
    public static function endLabel(string $title, int $episode): string
    {
        $title = trim($title);
        return $title === '' ? Lang::t('comic.end', ['n' => $episode]) : Lang::t('comic.end_title', ['n' => $episode, 'title' => $title]);
    }

    /** SQL for a chapter's page count: its Markdown images, hosted here or elsewhere. $content is a column the caller
     *  wrote. Listings and the reader share it, so their percentages agree. */
    public static function pagesSql(string $content): string
    {
        return "(LENGTH({$content}) - LENGTH(REPLACE({$content}, '![', ''))) / 2";
    }

    /** Progress as a whole percentage. It reads 100 only when nothing is left: rounding never finishes a story. */
    public static function percent(int $through, int $total): int
    {
        if ($total <= 0) return 0;
        return $through >= $total ? 100 : min(99, (int) round(100 * $through / $total));
    }

    /** SQL for what one chapter weighs in a story's progress: its words, or for a comic its pages. $chapter and
     *  $story are table aliases the caller wrote. A gated comic episode weighs at least one page, as in the reader. */
    public static function weightSql(string $chapter, string $story): string
    {
        if (!Settings::on('chapter_images_on')) return "{$chapter}.word_count";
        $pages = self::pagesSql("{$chapter}.content");
        if (($gate = \App\Extension\Gate::expr('chapter', $chapter)) !== '') $pages = "MAX({$pages}, ({$gate}) IS NOT NULL)";
        return "CASE WHEN {$story}.comic_view IS NULL THEN {$chapter}.word_count ELSE {$pages} END";
    }

    public static function is(Database $db, string $slug): bool
    {
        return ($db->one('SELECT comic_view FROM stories WHERE slug = ?', [$slug])['comic_view'] ?? null) !== null;
    }

    /** The story form's posted choice, or null when the form did not offer it (chapter images off, an old page). */
    public static function posted(array $post): ?string
    {
        return is_string($post['comic_view'] ?? null) ? $post['comic_view'] : null;
    }

    /** Whether this save writes a comic: the posted choice decides, else what the story already is. */
    public static function writing(Database $db, string $slug, array $post): bool
    {
        if (!Settings::on('chapter_images_on')) return false;
        $posted = self::posted($post);
        return $posted === null ? self::is($db, $slug) : in_array($posted, self::VIEWS, true);
    }

    /** Run a write to an existing story and store its comic choice in the same transaction. The choice goes first, by
     *  the slug the story still has, so a rename cannot lose it and the transaction opens on a write. A refused or
     *  failed write takes the choice back with it. $view is null when the form did not offer it. */
    public static function savingView(Database $db, string $slug, ?string $view, callable $write): mixed
    {
        if ($view === null) return $write();
        $db->begin();
        try {
            self::save($db, $slug, $view);
            $result = $write();
            $db->commit();
            return $result;
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /** Store the story form's answer; anything that is not a view makes the story ordinary again. */
    public static function save(Database $db, string $slug, mixed $view): void
    {
        $db->query('UPDATE stories SET comic_view = ? WHERE slug = ?', [in_array($view, self::VIEWS, true) ? $view : null, $slug]);
    }
}
