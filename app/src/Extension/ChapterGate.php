<?php // app/src/Extension/ChapterGate.php
namespace App\Extension;

use Kip\Database;

/**
 * The chapter_gate extension point. An installation names a class in
 * config['chapter_gate'] to decide that some chapters are not ordinary ones;
 * with no class named, nothing here runs and every page is unchanged.
 *
 * The class is built once with the config array: __construct(array $config).
 * It must be autoloadable when the config names it.
 *
 * config['chapter_gate'] may also be a list of class names, composed in order
 * (GateChain says how each method combines). A gate is written the same way
 * either way.
 *
 * A "gated" chapter is one whose sql('chapter', ...) value is not NULL.
 * Its content column is shown to everyone (reader, whole work, downloads,
 * feeds, search), so it must hold only the teaser; keep the full text elsewhere.
 *
 * Pages stay at one content query: a gate never queries while rendering.
 * It hands over SQL expressions, which are folded into the page's own
 * statement, and gets the values back in mark(), slot(), and redirect().
 *
 * Optional: a gate that reviews an author's changes, but not those made by the
 * people who do the reviewing, may also declare
 *     writeAs(Database $db, int $actor, \Closure $write): mixed
 * A change of a story's cover or rating is then handed to it as $write, made on
 * behalf of user $actor. It must run $write and return what it returns.
 *
 * Optional: a gate that can give a new or draft chapter its own audience may
 * also declare
 *     audience(array $context): ?array
 * asked by the chapter editor and by its saves (slug, chapterId: null on New
 * Chapter, value: chapter, note: editor, query). Null means the chapter is
 * ordinary. Otherwise it returns
 *     ['label' => ..., 'hint' => ..., 'button' => ..., 'saved' => Closure]
 * The first three are plain text for the publish dialog, which then offers
 * this audience (the default) or everyone. While it stands, a save never
 * publishes: the chapter is kept as a draft, and its schedule and password
 * are ignored. saved(Database $db, int $chapterId, bool $held): string runs
 * inside the save's transaction; $held false means the author chose everyone.
 * The string is the local URL where an author who pressed publish finishes.
 */
interface ChapterGate
{
    /**
     * A SQL expression evaluated for the row under $alias, or '' for nothing.
     * No bound parameters and no trailing comma. It returns one scalar.
     *
     *   'chapter'  chapters row; NULL for an ordinary chapter
     *   'story'    stories row
     *   'profile'  users row on the author profile
     *   'queue'    users row of the signed-in moderator
     *   'queue_story'    stories row waiting in the queue
     *   'queue_chapter'  chapters row waiting in the queue
     *   'editor'   chapters row open in the editor; handed to slot('editor') as note
     *
     * For the last two, NULL means the queue may approve the row. Anything else
     * is handed to redirect() as 'approve_story' or 'approve_chapter'.
     */
    public function sql(string $slot, string $alias): string;

    /**
     * How a gated chapter shows in the story page and contents.
     *
     * @return array{badge: string, words: int} badge is plain text; words is
     *         the chapter's true word count
     */
    public function mark(string $value): array;

    /**
     * Trusted HTML for a named place (the gate escapes its own output), or ''.
     * The one exception is 'export_label': plain text, added to the title of a
     * free export when the story has a gated chapter.
     *
     *   'story'           story page, after the chapter list      (value: story)
     *   'profile'         author profile                          (value: profile)
     *   'menu'            the member menu, twice per page: an <a> tile for
     *                     place 'sheet', an <li> for place 'dropdown'  (place)
     *   'account'         account settings
     *   'your_stories'    the Your Stories section
     *   'editor'          beside the chapter editor, outside its form
     *                     (slug, position, chapterId, isDraft, csrf, value: chapter, note: editor)
     *   'story_settings'  the story edit page, outside its forms  (slug, csrf, value: story)
     *   'queue'           the moderator queue                     (value: queue)
     *   'follow'          the end of a comic episode           (slug, position, latest)
     *
     * @param array<string, mixed> $context
     */
    public function slot(string $name, array $context): string;

    /**
     * A local URL to send the person to instead, or null to carry on.
     *
     *   'edit'         a gated chapter's editor and its update (slug, position, value: chapter)
     *   'new_chapter'  before the New Chapter form and before its save (slug,
     *                  value: story, query); return null once the query shows the
     *                  question was answered. The form posts with the query it
     *                  was opened with. A refused save keeps the writer's text
     *                  and links to the URL instead of redirecting.
     *   'approve_story', 'approve_chapter'
     *                  a moderator is approving a held row (id, value:
     *                  queue_story or queue_chapter). The URL is where it is
     *                  reviewed instead: the queue links there in place of
     *                  its Approve button and sends an approval post there.
     *                  Scheduled releases do not ask.
     *
     * @param array<string, mixed> $context
     */
    public function redirect(string $slot, array $context): ?string;

    /**
     * Runs inside the delete or removal transaction, before the change, on the
     * same connection. $kind is 'account', 'story', or 'chapter'; $id is that
     * row's id. Throwing aborts the whole operation.
     */
    public function beforeDelete(Database $db, string $kind, int $id): void;
}
