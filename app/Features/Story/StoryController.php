<?php // app/Features/Story/StoryController.php
namespace App\Features\Story;
use App\Extension\Gate;
use Kip\{App, Database, Http\Request, Http\Response, Session, Storage, View};
use Kip\Routing\{Auth as AuthAttr, Post};
use App\Repositories\StoryRepository;

final class StoryController
{
    /** Cover uploads per member per AttemptLimiter window (and per IP), the
     *  profile_save numbers: covers are open-signup surface, so the byte
     *  churn stays scarce like renames and avatar posts. */
    private const COVER_MAX_PER_MEMBER = 10;
    private const COVER_MAX_PER_IP = 30;

    public function __construct(
        private View $view,
        private Request $request,
        private StoryRepository $repo,
        private App $app,
        private Database $db,
        private Session $session,
        private Storage $storage,
    ) {}

    public function view(string $slug): Response|string
    {
        $me = $this->viewerId();
        $story = $this->repo->findStoryBySlug($slug, $me);
        if ($story === null) return new Response(\App\Lang::t('error.not_found'), 404);
        // The post-password gate (Fictioneer parity): the pass form is the
        // crawler's view of a locked work; the TOC never renders under it.
        if (\App\Access::locked($story, 'story', $this->session)) return $this->passGate($story, 'story');
        $chapters = [];
        foreach (json_decode((string) $story['chapters_blob'], true) ?: [] as $c) {
            $chapters[(int) $c['position']] = self::chapterRow($c);
        }
        ksort($chapters);
        unset($story['chapters_blob']);
        $story = self::withTrueTotal($story, $chapters);
        $comic = self::asComic($story, $chapters);
        $progress = $this->progressOf($story, $chapters);
        if ($comic && $progress !== null) $progress['minutes_left'] = null;
        $bookmarks = $this->bookmarksOf($story);
        $seriesLinks = json_decode((string) $story['series_blob'], true) ?: [];
        unset($story['series_blob']);
        $coauthors = json_decode((string) $story['coauthors_blob'], true) ?: [];
        unset($story['coauthors_blob']);
        // The tags blob arrives type-keyed per row; decode + ksort + sort so
        // the render never depends on aggregation internals (the TOC discipline).
        $tags = [];
        foreach (json_decode((string) $story['tags_blob'], true) ?: [] as $t) {
            $tags[(string) $t['type']][(string) $t['name']] = (int) $t['i'];
        }
        foreach ($tags as &$names) {
            ksort($names, SORT_STRING); // name => tag id, name-sorted
        }
        unset($names);
        ksort($tags);
        unset($story['tags_blob']);
        $characters = json_decode((string) $story['characters_blob'], true) ?: [];
        usort($characters, static fn (array $a, array $b): int => strcasecmp((string) $a['name'], (string) $b['name']));
        unset($story['characters_blob']);
        $reviewRows = json_decode((string) $story['reviews_blob'], true) ?: [];
        $replyRows = json_decode((string) $story['replies_blob'], true) ?: [];
        // A full 200-row blob means the reply cap may have dropped older replies
        // of the window roots; the overflow note must fire on that alone (finding 14).
        $repliesDropped = count($replyRows) >= 200;
        $repliesByRoot = []; // both blobs arrive newest-first; replies bucket onto their root
        foreach ($replyRows as $r) {
            $r['is_author_reply'] = (int) $r['user_id'] === (int) $story['author_id'];
            $repliesByRoot[(int) $r['root_id']][] = $r;
        }
        $reviews = [];
        foreach ($reviewRows as $r) {
            $r['id'] = (int) $r['id'];
            $r['rating'] = $r['rating'] === null ? null : (int) $r['rating'];
            $r['replies'] = $repliesByRoot[(int) $r['id']] ?? [];
            $reviews[] = $r;
        }
        unset($story['reviews_blob'], $story['replies_blob']);
        $head = $this->head()
            ->withTitle(\App\Lang::t('story.title_by', ['title' => $story['title'], 'name' => $story['penname']]))
            ->withDescription($story['meta_description'] ?? $story['summary'])
            ->withCanonical('/story/view/' . $story['slug'])
            ->withArticle($story['created_at'], $story['updated_at']);
        $head = $this->applySyndication($head, $story);
        $hasPart = [];
        foreach ($chapters as $c) {
            $hasPart[] = ['@type' => 'CreativeWork', 'position' => $c['position'], 'name' => $c['title']];
        }
        $head = $head->withJsonLd($this->bookJsonLd($head, $story, $hasPart));
        $rendered = $this->view->render('story/view', [
            'title' => \App\Lang::t('story.title_by', ['title' => $story['title'], 'name' => $story['penname']]),
            'head' => $head,
            'theme' => \App\Theme::current($this->request),
            'request' => $this->request,
            'loggedIn' => $me !== 0,
            'navFile' => (string) $this->app->config('nav_file', ''),
            'path' => $this->request->path,
            'story' => $story,
            'comic' => $comic,
            'chapters' => array_values($chapters),
            'kudos_count' => (int) $story['kudos_count'],
            'kudos_by_me' => (int) $story['kudos_by_me'],
            'rec_count' => (int) ($story['rec_count'] ?? 0),
            'favorite_count' => (int) $story['favorite_count'],
            'favorite_by_me' => (int) $story['favorite_by_me'],
            'following_author' => (int) $story['following_author'],
            'marked_at_me' => $story['marked_at_me'] ?? null,
            'progress' => $progress,
            'bookmarks' => $bookmarks,
            'reviews' => $reviews,
            'review_count' => (int) $story['review_count'],
            'repliesDropped' => $repliesDropped,
            'series' => $seriesLinks,
            'coauthors' => $coauthors,
            'tags' => $tags,
            'characters' => $characters,
            'amCoauthor' => $me !== 0 && in_array($me, array_map(static fn (array $c): int => (int) $c['i'], $coauthors), true),
            'isAuthor' => $me !== 0 && $me === (int) $story['author_id'],
            'viewerRole' => $this->viewerRole($me),
            'csrf' => $me !== 0 ? $this->session->csrfToken() : null,
        ]);
        // External-canonical stories deindex locally: meta noindex plus the
        // X-Robots-Tag header, the belt-and-suspenders idiom whose header also
        // keeps the deindexed page out of the static layer.
        return $head->noindex
            ? (new Response($rendered, 200))->withHeader('X-Robots-Tag', 'noindex')
            : $rendered;
    }

    public function read(string $slug, ?string $n = null): Response|string
    {
        if ($n === null || $n === '') {
            // toc_first rides a cookie (the Theme pattern): the bare chapter-1 URL
            // defers to the table of contents for members who chose it. An explicit
            // /story/read/{slug}/{n} never checks the cookie, so the Builder's
            // cached chapter URLs and anonymous chapter-1 reads stay byte-identical.
            if (($this->request->cookies['toc'] ?? '') === '1') {
                return Response::redirect('/story/view/' . $slug);
            }
            $n = '1';
        }
        $position = max(1, (int) $n);
        $me = $this->viewerId();
        // The shared chapter lookup + gates; the fragment endpoint rides the
        // same path (chapterContext), with the adult gate answering a page
        // shape here and a bare 404 there.
        $ctx = $this->chapterContext($slug, $position, $me, true);
        if (!is_array($ctx)) return $ctx;
        $story = $ctx['story'];
        $chapters = $ctx['chapters'];
        $prev = $ctx['prev'];
        $next = $ctx['next'];
        $total = count($chapters);
        $progress = $this->progressOf($story, $chapters);
        $bookmarks = $this->bookmarksOf($story);
        $chapterTitle = $story['ch_title'] !== '' && $story['ch_title'] !== null ? $story['ch_title'] : \App\Lang::t('story.chapter_n', ['n' => $position]);
        [$pctStart, $pctEnd] = $this->chapterSpan($chapters, $position, (int) $story['word_count']);
        // a title carrying its own label ("CHAPTER XXX. JIMMY TAKES THE HELM")
        // names the page once: "Chapter XXX: JIMMY TAKES THE HELM - Pollyanna"
        $own = \App\Features\Reader\ChapterLabel::split((string) ($story['ch_title'] ?? ''));
        if ($own['label'] !== '') {
            $chapterTitle = $own['label'] . ($own['text'] !== '' ? ': ' . $own['text'] : '');
            $readTitle = \App\Lang::t('story.chapter_page_title_own', ['chapter' => $chapterTitle, 'story' => $story['title']]);
        } else {
            $readTitle = \App\Lang::t('story.chapter_page_title', ['n' => $position, 'chapter' => $chapterTitle, 'story' => $story['title']]);
        }
        $head = $this->head()
            ->withTitle($readTitle)
            ->withDescription($story['meta_description'] ?? $story['summary'])
            ->withCanonical('/story/read/' . $slug . '/' . $position)
            ->withArticle($story['created_at'], $story['updated_at']);
        $head = $this->applySyndication($head, $story); // the deindex covers chapter pages too (finding 10)
        $head = $head->withJsonLd($this->bookJsonLd($head, $story, [
            ['@type' => 'CreativeWork', 'position' => $position, 'name' => $chapterTitle],
        ]));
        $asked = $ctx['comic'] ? ($this->request->get['view'] ?? null) : null;
        $comicData = $ctx['comic'] ? $this->comicData($story, $chapters, $position, $asked) : [];
        $rendered = $this->view->render($ctx['comic'] ? 'story/comic' : 'story/read', $comicData + [
            'title' => $readTitle,
            'head' => $head,
            'theme' => \App\Theme::current($this->request),
            'request' => $this->request,
            'loggedIn' => $me !== 0,
            'navFile' => (string) $this->app->config('nav_file', ''),
            'path' => $this->request->path,
            'story' => $story,
            'chapter' => [
                'title' => $story['ch_title'], 'notes_before' => $story['ch_notes_before'],
                'content' => $story['ch_content'], 'notes_after' => $story['ch_notes_after'],
                'word_count' => $ctx['gated'] ? $chapters[$position]['word_count'] : $story['ch_word_count'],
            ],
            'position' => $position,
            'total' => $total,
            'prev' => $prev,
            'next' => $next,
            'chapters' => array_values($chapters),
            'progress' => $progress,
            'bookmarks' => $bookmarks,
            // the member's STORED theme row, folded into the same query: the
            // Text sheet's radio defaults from it when no theme cookie rides
            // the request, so a typography-only save preserves the row
            // instead of rewriting it from the auto default (which stores
            // paper). Guests get null and render exactly as before.
            'prefsTheme' => $story['prefs_theme'] ?? null,
            'csrf' => $me !== 0 ? $this->session->csrfToken() : null,
            'me' => $me,
            // ?focus=1 renders the distraction-free shell (D2); the request
            // bears a query string, so it is never served from nor stored to
            // the static cache, and the canonical link stays the clean URL.
            'focus' => ($this->request->get['focus'] ?? '') === '1',
            'pct_start' => $pctStart,
            'pct_end' => $pctEnd,
            'gated' => $ctx['gated'],
            'scroll_stop' => $ctx['stop'],
        ]);
        if ($me !== 0 && !$ctx['gated'] && !\App\ReadOnlyMode::locked()) {
            try {
                (new \App\Repositories\EngagementRepository($this->db))->recordProgress($me, (int) $story['id'], (int) $position);
            } catch (\Throwable) {
                // progress must never break a read
            }
        }
        // Same deindex wrap as the story view: an external canonical strips the
        // chapter page from the index too, or half the story stays indexable.
        $keep = in_array($asked, \App\Comic::VIEWS, true); // a view picked in the sheet is remembered on this device
        if (!$head->noindex && !$keep) return $rendered;
        $response = new Response($rendered, 200);
        if ($head->noindex) $response = $response->withHeader('X-Robots-Tag', 'noindex');
        return $keep ? $response->withHeader('Set-Cookie', \App\Cookie::pref(\App\Comic::COOKIE, $asked)) : $response;
    }

    /** The reader fragment (comp M3, infinite scroll): GET
     *  /story/fragment/{slug}/{n} renders ONE .chapter-unit - the h-entry
     *  article plus the chapter-end block - for the enhancement layer to
     *  append to the read page. The flat router maps the URL's second
     *  segment to the raw method name, so this action is fragment().
     *  Gate parity with read() rides chapterContext: validated +
     *  not-deleted + the SQL restricted gate + the chapter-exists check;
     *  the adult gate without the consent cookie answers 404 (the fragment
     *  is never a page: never the gate's 200 shape, never a line of prose).
     *  The chapter number is strict here: read() clamps because the bare
     *  chapter-1 URL has a page to land on; the fragment does not, so junk,
     *  zero, negative, and past-the-end numbers all 404. Records NO reading
     *  progress (an append, often prefetched, is not a read; the infinite
     *  module POSTs /reader/progress once the chapter is the one on screen)
     *  and is NOT whitelisted in the static cache: members carry a session
     *  token in the kudos form and the unit-state bookmark controls, and
     *  the whitelist is path-prefix based, so /story/fragment is simply
     *  never listed; Cache-Control: private, no-store keeps shared caches
     *  out too.
     *  X-Robots-Tag: noindex rides EVERY response - the endpoint duplicates
     *  chapter content, so no URL of it may enter an index. */
    public function fragment(string $slug, string $n): Response|string
    {
        if (preg_match('/^[1-9][0-9]{0,8}$/', $n) !== 1) {
            return $this->fragmentWrap(new Response(\App\Lang::t('error.not_found'), 404));
        }
        $position = (int) $n;
        $me = $this->viewerId();
        $ctx = $this->chapterContext($slug, $position, $me, false);
        if (!is_array($ctx)) return $this->fragmentWrap($ctx);
        $story = $ctx['story'];
        $chapters = $ctx['chapters'];
        $titles = [];
        foreach ($chapters as $c) {
            $titles[(int) $c['position']] = (string) $c['title'];
        }
        [$pctStart, $pctEnd] = $this->chapterSpan($chapters, $position, (int) $story['word_count']);
        // The unit-state template's bookmark controls: the member's bookmark
        // fold already rides findStoryWithChapter's one query.
        $bookmarked = false;
        foreach ($this->bookmarksOf($story) as $b) {
            if ($b['position'] === $position) { $bookmarked = true; break; }
        }
        // The response body is exactly one chapter unit: the partial the read
        // page shares, rendered bare (no layout, no reader chrome).
        // Appending is the Scroll Down view, whatever this device kept.
        $comicData = $ctx['comic'] ? $this->comicData($story, $chapters, $position, 'scroll') : [];
        $rendered = $this->view->render($ctx['comic'] ? 'story/_comic_chapter' : 'story/_chapter', $comicData + [
            'story' => $story,
            'chapter' => [
                'title' => $story['ch_title'], 'notes_before' => $story['ch_notes_before'],
                'content' => $story['ch_content'], 'notes_after' => $story['ch_notes_after'],
                'word_count' => $ctx['gated'] ? $chapters[$position]['word_count'] : $story['ch_word_count'],
            ],
            'position' => $position,
            'total' => count($chapters),
            'next' => $ctx['next'],
            'prev' => $ctx['prev'],
            'member' => $me !== 0,
            'bookmarked' => $bookmarked,
            'titles' => $titles,
            // the boundary kudos form carries the member token (view.php's
            // conditional-token shape); guests render tokenless forms.
            'csrf' => $me !== 0 ? $this->session->csrfToken() : null,
            'pct_start' => $pctStart,
            'pct_end' => $pctEnd,
            'gated' => $ctx['gated'],
            'scroll_stop' => $ctx['stop'],
        ]);
        return $this->fragmentWrap($rendered);
    }

    /** Every fragment response rides X-Robots-Tag: noindex - a URL that
     *  duplicates chapter content must never enter an index. */
    private function fragmentWrap(Response|string $r): Response
    {
        $res = $r instanceof Response ? $r : new Response($r, 200);
        // A member's fragment carries their session token (kudos, bookmark
        // controls): no shared cache may keep or replay it.
        return $res->withHeader('X-Robots-Tag', 'noindex')->withHeader('Cache-Control', 'private, no-store');
    }

    /** One row of a chapters blob; a gated one carries its mark and shows the
     *  true word count. */
    private static function chapterRow(array $c): array
    {
        $row = ['position' => (int) $c['position'], 'title' => (string) $c['title'], 'word_count' => (int) $c['word_count']];
        if (($mark = Gate::mark($c)) !== null) {
            $row['gate'] = ['badge' => $mark['badge'], 'stored' => $row['word_count']];
            $row['word_count'] = $mark['words'];
        }
        if (isset($c['pages'])) $row['pages'] = (int) $c['pages'];
        if (isset($c['at'])) $row['at'] = (string) $c['at'];
        return $row;
    }

    /** A comic's progress counts pages: each episode's image count stands where its word count would, so the story
     *  span, the percentage and the resume point work unchanged. A gated episode's images are not all here, so it
     *  weighs at least one page and stays on the unread side until it is passed. */
    private static function asComic(array &$story, array &$chapters): bool
    {
        if (!\App\Comic::active($story['comic_view'] ?? null)) return false;
        $pages = 0;
        foreach ($chapters as &$c) {
            $c['word_count'] = max($c['pages'] ?? 0, isset($c['gate']) ? 1 : 0);
            $pages += $c['word_count'];
        }
        unset($c);
        $story['word_count'] = $pages;
        return true;
    }

    /** What the comic reader and its fragment render beyond the ordinary chapter data.
     *  @return array<string, mixed> */
    private function comicData(array $story, array $chapters, int $position, mixed $asked): array
    {
        $kept = $this->request->cookies[\App\Comic::COOKIE] ?? null;
        $default = (string) $story['comic_view'];
        $direction = in_array($kept, ['ltr', 'rtl'], true) ? $kept : ($default === 'rtl' ? 'rtl' : 'ltr');
        return [
            'view' => \App\Comic::view($asked, $kept, $default),
            'default' => $default,
            'turn' => $direction,
            'date' => (string) ($chapters[$position]['at'] ?? $story['created_at']),
            'episode' => \App\Comic::episode((string) $story['ch_content'], $position, (string) ($this->app->config('uploads')['dir'] ?? '')),
        ];
    }

    /** The stored story total counts what a gated chapter's row holds; swap in
     *  each mark's true count. */
    private static function withTrueTotal(array $story, array $chapters): array
    {
        foreach ($chapters as $c) {
            if (isset($c['gate'])) $story['word_count'] = (int) $story['word_count'] + $c['word_count'] - $c['gate']['stored'];
        }
        return $story;
    }

    /** The shared chapter lookup + reading gates for the two reading renders
     *  (story/read and story/fragment): findStoryWithChapter's ONE query,
     *  the titled TOC blob decode (C4 step 2b: the contents sheet renders
     *  titles the landing page already shows, and the prev/next list is
     *  simply its keys), the validated-chapter existence check, and the
     *  adult gate. $gatePage decides the adult story without the consent
     *  cookie: the read page renders the gate PAGE (a 200 shape, the byte
     *  flow it always had); the fragment is never a page, so it answers
     *  404. Restricted stories and unvalidated or deleted rows 404 inside
     *  findStoryWithChapter's WHERE for both. recordProgress stays with
     *  read() alone: this helper is render-only.
     *  @return array{story: array<string,mixed>, chapters: array<int, array{position: int, title: string, word_count: int}>, prev: ?int, next: ?int}|Response|string the render context, the 404, or (page gates only) the rendered gate page */
    private function chapterContext(string $slug, int $position, int $me, bool $gatePage): array|Response|string
    {
        $story = $this->repo->findStoryWithChapter($slug, $position, $me);
        if ($story === null) return new Response(\App\Lang::t('error.not_found'), 404);
        $chapters = [];
        foreach (json_decode((string) $story['chapters_blob'], true) ?: [] as $c) {
            $chapters[(int) $c['position']] = self::chapterRow($c);
        }
        ksort($chapters);
        unset($story['chapters_blob']);
        $positions = array_keys($chapters);
        if ($positions === [] || !in_array($position, $positions, true) || ($story['ch_title'] === null && $story['ch_content'] === null)) {
            return new Response(\App\Lang::t('error.not_found'), 404);
        }
        $story = self::withTrueTotal($story, $chapters);
        if (\App\AgeGate::blocks($story, $this->request)) {
            if (!$gatePage) return new Response(\App\Lang::t('error.not_found'), 404);
            return $this->view->render('story/gate', [
                // the gate lives at the story's canonical URL: its index entry
                // names the work and classifies it as adult (Google's
                // adult-content guidance), never a bare "Content warning" page
                'title' => (string) $story['title'],
                'head' => $this->head()
                    ->withTitle((string) $story['title'] . ' ' . \App\Lang::t('story.by') . ' ' . (string) $story['penname'])
                    ->withDescription((string) $story['summary'])
                    ->withRating('adult')
                    ->withCanonical($this->request->path),
                'theme' => \App\Theme::current($this->request),
                'request' => $this->request,
                'loggedIn' => $me !== 0,
                'navFile' => (string) $this->app->config('nav_file', ''),
                'path' => $this->request->path,
                'story' => $story,
                'returnTo' => '/story/read/' . $slug . '/' . $position,
            ]);
        }
        // The post-password gates (Fictioneer parity), story-level first, then
        // the pivoted chapter hash (both ride the ONE query's row). The
        // fragment keeps its never-a-page rule, the read page's twin of the
        // adult-gate branch: a locked read answers the pass PAGE on
        // /story/read, a bare 404 on /story/fragment - never prose, never the
        // gate's 200 shape there.
        if (\App\Access::locked($story, 'story', $this->session)) {
            return $gatePage ? $this->passGate($story, 'story') : new Response(\App\Lang::t('error.not_found'), 404);
        }
        if (\App\Access::locked(['id' => $story['ch_id'], 'access_hash' => $story['ch_access_hash'] ?? null], 'chapter', $this->session)) {
            return $gatePage
                ? $this->passGate(['id' => $story['ch_id'], 'title' => $story['title'], 'penname' => $story['penname']], 'chapter')
                : new Response(\App\Lang::t('error.not_found'), 404);
        }
        $prev = null; $next = null;
        foreach ($positions as $pn) {
            if ($pn < $position) $prev = $pn;
            if ($next === null && $pn > $position) $next = $pn;
        }
        // A gated chapter's page holds a teaser: nothing scrolls into one or out
        // of one, and reading it is not reading the chapter.
        $comic = self::asComic($story, $chapters);
        $gated = isset($chapters[$position]['gate']);
        $stop = $gated || ($next !== null && isset($chapters[$next]['gate']));
        return ['story' => $story, 'chapters' => $chapters, 'prev' => $prev, 'next' => $next, 'gated' => $gated, 'stop' => $stop, 'comic' => $comic];
    }

    /** The post-password gate (Fictioneer parity): a locked story or
     *  chapter renders the pass form until this session unlocked it. The
     *  hash rides the row already loaded: zero extra queries. */
    private function passGate(array $row, string $table): Response
    {
        $head = $this->head()
            ->withTitle((string) ($row['title'] ?? 'Locked'))
            ->withNoindex();
        return new Response($this->view->render('story/pass', [
            'title' => (string) ($row['title'] ?? 'Locked'),
            'head' => $head,
            'theme' => \App\Theme::current($this->request),
            'request' => $this->request,
            'loggedIn' => $this->viewerId() !== 0,
            'navFile' => (string) $this->app->config('nav_file', ''),
            'story' => $row,
            'table' => $table,
            'id' => (int) $row['id'],
            'return_to' => $this->request->path,
            'wrong' => ($this->request->get['gate'] ?? '') === 'wrong',
        ]));
    }

    /** C8: the chapter's span of the whole story in percent, folded from the
     *  SAME decoded blob in PHP (no query): the reader header's progressbar
     *  paints --p-start..--p-end and its readout, and the fragment's article
     *  stamps the same span for the position module. Derived from story data
     *  only, so the cookieless render the static cache stores is
     *  reader-neutral bytes (the member's own marker lives on the story
     *  page, whose reading_history fold C4 already owns).
     *  @param array<int, array{position: int, word_count: int}> $chapters
     *  @return array{0: int, 1: int} [start percent, end percent] */
    private function chapterSpan(array $chapters, int $position, int $totalWords): array
    {
        $wordsBefore = 0;
        $wordsThrough = 0;
        foreach ($chapters as $c) {
            if ((int) $c['position'] < $position) { $wordsBefore += (int) $c['word_count']; }
            if ((int) $c['position'] <= $position) { $wordsThrough += (int) $c['word_count']; }
        }
        return [\App\Comic::percent($wordsBefore, $totalWords), \App\Comic::percent($wordsThrough, $totalWords)];
    }

    /** The whole-work reading view, which doubles as the print view: every
     *  validated chapter on one page behind the SAME gates as chapter reads
     *  (the age cookie for adult stories, the SQL restricted gate for guests).
     *  noindex ALWAYS with the canonical link suppressed: chapters are the
     *  canonical reading units (recorded ruling), so the whole view never
     *  offers itself as one; the syndication branch still applies so an
     *  external canonical keeps its deindex (og:url) inheritance. Records NO
     *  reading progress (note 15: a whole read has no single position) and is
     *  NOT whitelisted in the static cache (size; live-rendered; the
     *  framework page cache applies as usual for cookieless GETs). */
    public function whole(string $slug): Response|string
    {
        if (($r = \App\Features::guard('exports')) !== null) return $r;
        $me = $this->viewerId();
        $story = $this->repo->wholeWork($slug, $me);
        if ($story === null) return new Response(\App\Lang::t('error.not_found'), 404);
        if (\App\Access::locked($story, 'story', $this->session)) return $this->passGate($story, 'story');
        $chapters = [];
        foreach (json_decode((string) $story['chapters_blob'], true) ?: [] as $c) {
            // The post-password gate rides the bundle too: a chapter-locked
            // chapter drops from the whole view exactly like an unvalidated
            // one drops in SQL - never a line of gated prose on the bundle.
            if (\App\Access::locked(['id' => (int) $c['id'], 'access_hash' => $c['access_hash'] ?? null], 'chapter', $this->session)) {
                continue;
            }
            $chapters[(int) $c['position']] = ['position' => (int) $c['position'], 'title' => (string) $c['title'], 'content' => (string) $c['content'], 'word_count' => (int) $c['word_count']];
        }
        ksort($chapters);
        unset($story['chapters_blob']);
        if ($chapters === []) return new Response(\App\Lang::t('error.not_found'), 404); // nothing validated to read
        if (\App\AgeGate::blocks($story, $this->request)) {
            return $this->view->render('story/gate', [
                // the gate lives at the story's canonical URL: its index entry
                // names the work and classifies it as adult (Google's
                // adult-content guidance), never a bare "Content warning" page
                'title' => (string) $story['title'],
                'head' => $this->head()
                    ->withTitle((string) $story['title'] . ' ' . \App\Lang::t('story.by') . ' ' . (string) $story['penname'])
                    ->withDescription((string) $story['summary'])
                    ->withRating('adult')
                    ->withCanonical($this->request->path),
                'theme' => \App\Theme::current($this->request),
                'request' => $this->request,
                'loggedIn' => $me !== 0,
                'navFile' => (string) $this->app->config('nav_file', ''),
                'path' => $this->request->path,
                'story' => $story,
                'returnTo' => '/story/whole/' . $slug,
            ]);
        }
        $wholeTitle = \App\Lang::t('story.whole_page_title', ['title' => $story['title']]);
        $head = $this->head()
            ->withTitle($wholeTitle)
            ->withDescription($story['meta_description'] ?? $story['summary'])
            ->withCanonical('/story/whole/' . $story['slug'])
            ->withArticle($story['created_at'], $story['updated_at'])
            ->withNoindex()
            ->withCanonicalSuppressed();
        $head = $this->applySyndication($head, $story); // the deindex state covers the whole surface too
        $rendered = $this->view->render('story/whole', [
            'title' => $wholeTitle,
            'head' => $head,
            'theme' => \App\Theme::current($this->request),
            'request' => $this->request,
            'loggedIn' => $me !== 0,
            'navFile' => (string) $this->app->config('nav_file', ''),
            'path' => $this->request->path,
            'story' => $story,
            'chapters' => array_values($chapters),
            // the boundary kudos forms carry the member token (view.php's
            // conditional-token shape); guests render tokenless forms.
            'csrf' => $me !== 0 ? $this->session->csrfToken() : null,
        ]);
        // noindex is unconditional, so the X-Robots-Tag belt rides every render.
        return (new Response($rendered, 200))->withHeader('X-Robots-Tag', 'noindex');
    }

    /** The whole-work exports: the standalone HTML document, the EPUB, or
     *  the same HTML build served under Word headers as a .doc download,
     *  behind the read() gates verbatim (validated + not-deleted + the
     *  CAST'd restricted gate in wholeWork's SQL, the age cookie for adult
     *  stories - the download IS reading). Every format reuses wholeWork's
     *  single query (finding 16: a one-query render; the html variant is a
     *  QueryBudgetTest pages() row). File names derive from the story slug
     *  only, which the repository's regex already confines to [a-z0-9-], so
     *  the Content-Disposition filename needs no further escaping. Exports
     *  are rate-unlimited: they are renders with the same gates as reading
     *  (recorded ruling). */
    public function download(string $slug, string $format): Response|string
    {
        if (($r = \App\Features::guard('exports')) !== null) return $r;
        $me = $this->viewerId();
        $story = $this->repo->wholeWork($slug, $me);
        if ($story === null) return new Response(\App\Lang::t('error.not_found'), 404);
        // Above the build: a locked story never spends the export (the
        // download IS reading, so it answers the gate, never a file).
        if (\App\Access::locked($story, 'story', $this->session)) return $this->passGate($story, 'story');
        $chapters = [];
        foreach (json_decode((string) $story['chapters_blob'], true) ?: [] as $c) {
            // whole()'s chapter filter verbatim: a chapter-locked chapter never
            // rides the export either (the download IS reading).
            if (\App\Access::locked(['id' => (int) $c['id'], 'access_hash' => $c['access_hash'] ?? null], 'chapter', $this->session)) {
                continue;
            }
            $chapters[(int) $c['position']] = ['position' => (int) $c['position'], 'title' => (string) $c['title'], 'content' => (string) $c['content'], 'word_count' => (int) $c['word_count']];
        }
        ksort($chapters);
        foreach (json_decode((string) $story['chapters_blob'], true) ?: [] as $c) {
            if (($c['gate'] ?? null) === null || ($label = Gate::slot('export_label')) === '') continue;
            $story['title'] .= ' (' . $label . ')';
            break;
        }
        unset($story['chapters_blob']);
        if ($chapters === []) return new Response(\App\Lang::t('error.not_found'), 404); // nothing validated to export
        if (\App\AgeGate::blocks($story, $this->request)) {
            return $this->view->render('story/gate', [
                // the gate lives at the story's canonical URL: its index entry
                // names the work and classifies it as adult (Google's
                // adult-content guidance), never a bare "Content warning" page
                'title' => (string) $story['title'],
                'head' => $this->head()
                    ->withTitle((string) $story['title'] . ' ' . \App\Lang::t('story.by') . ' ' . (string) $story['penname'])
                    ->withDescription((string) $story['summary'])
                    ->withRating('adult')
                    ->withCanonical($this->request->path),
                'theme' => \App\Theme::current($this->request),
                'request' => $this->request,
                'loggedIn' => $me !== 0,
                'navFile' => (string) $this->app->config('nav_file', ''),
                'path' => $this->request->path,
                'story' => $story,
                'returnTo' => '/story/download/' . $slug . '/' . $format,
            ]);
        }
        if (!in_array($format, ['html', 'epub', 'doc'], true)) return new Response(\App\Lang::t('error.not_found'), 404);
        $baseUrl = rtrim((string) $this->app->config('base_url', ''), '/');
        if ($format === 'epub') {
            // The cover rides along as bytes (basename-confined read), so the
            // builder itself never touches the filesystem.
            $cover = $this->coverBytes($story);
            if ($cover !== null) {
                [$story['cover_data'], $story['cover_type'], $story['cover_ext']] = $cover;
            }
            $body = (new \App\Export\Epub())->build($story, array_values($chapters), $baseUrl);
            $type = 'application/epub+zip';
        } else {
            // doc is the html build served under Word headers (the eFiction
            // Display Word trick): one builder, no second byte source to drift.
            $body = (new \App\Export\Html())->build($story, array_values($chapters), $baseUrl, \App\Notices::html('msg.printer'));
            $type = $format === 'doc' ? 'application/msword' : 'text/html; charset=utf-8';
        }
        return (new Response($body, 200))
            ->withHeader('Content-Type', $type)
            ->withHeader('Content-Disposition', 'attachment; filename="' . $story['slug'] . '.' . $format . '"')
            ->withHeader('Content-Length', (string) strlen($body));
    }

    /** The cover bytes for the EPUB, basename-confined to the uploads dir:
     *  the column stores a public /uploads/{name}.{ext} path, so only the
     *  BASENAME ever reaches the filesystem (no traversal, no absolute
     *  escape) and only known image extensions map to a media type. A file
     *  that is missing or unreadable skips gracefully; the export still
     *  builds without the cover.
     *  @return array{0: string, 1: string, 2: string}|null [bytes, MIME type, extension] */
    private function coverBytes(array $story): ?array
    {
        $path = (string) ($story['cover_path'] ?? '');
        if ($path === '') return null;
        $types = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
                  'gif' => 'image/gif', 'webp' => 'image/webp'];
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!isset($types[$ext])) return null;
        $dir = (string) (($this->app->config('uploads', []) ?? [])['dir'] ?? '');
        if ($dir === '') return null;
        $file = rtrim($dir, '/') . '/' . basename($path);
        if (!is_file($file)) return null;
        $data = @file_get_contents($file);
        return $data === false || $data === '' ? null : [$data, $types[$ext], $ext];
    }

    #[AuthAttr] #[Post]
    public function mark(string $slug): Response
    {
        $story = $this->db->one('SELECT id FROM stories WHERE slug = ? AND deleted_at IS NULL', [$slug]);
        if ($story === null) return new Response(\App\Lang::t('error.not_found'), 404);
        (new \App\Repositories\EngagementRepository($this->db))->toggleMark($slug, (int) $this->session->get('user_id'));
        \App\ActivityLog::by($this->db, $this->session, 'story.mark', $slug);
        return Response::redirect('/story/view/' . $slug);
    }

    /** Open to guests on purpose: a guest is told why and sent to sign in,
     *  then back here. The framework's own #[Auth] guard would drop the
     *  reason, so the check is made here with Viewer, which also refuses a
     *  session revoked by a password change. create() stays gated. */
    public function new(): Response|string
    {
        $me = \App\Viewer::id($this->request, $this->session, $this->db);
        if ($me === 0) {
            $this->session->set('after_signin', '/story/new');
            $to = (string) $this->app->config('registration_mode', 'verify') === 'closed' ? '/auth/login' : '/auth/login?to=post';
            return Response::redirect($to, 303)->withHeader('Cache-Control', 'private, no-store');
        }
        if (\App\Posting::paused($this->db, $this->uid())) return \App\Posting::stopPage($this->view, $this->request, $this->app);
        return $this->newStoryPage(null, null);
    }

    /** The new-story page: the chapter editor with an empty chapter and the story's questions in its publish popover.
     *  One content statement (formData); the chapter half needs none. $draft is the posted retry after a refusal. */
    private function newStoryPage(?array $draft, ?string $error, string $openRow = '', string $focus = ''): string
    {
        $rows = $this->authoring()->formData(null, $this->uid());
        $sf = \App\StoryFormVars::build($rows, [], ['language' => \App\Languages::DEFAULT], $draft);
        $c = $draft['chapter'] ?? [];
        $row = ['slug' => '', 'story_title' => (string) ($draft['fields']['title'] ?? ''), 'title' => (string) ($c['chapter_title'] ?? ''),
            'content' => (string) ($c['content'] ?? ''), 'notes_before' => (string) ($c['notes_before'] ?? ''), 'notes_after' => (string) ($c['notes_after'] ?? ''),
            'publish_at' => (string) ($c['publish_at'] ?? ''), 'draft' => 0, 'access_clear' => false];
        $vars = \App\ChapterEditorView::vars($this->request, $this->session, $this->app, $this->uid(), [
            'title' => \App\Lang::t('story.new_heading'), 'row' => $row, 'baseRow' => [], 'position' => null, 'error' => $error,
            'contents' => [], 'baseRevision' => 'new', 'currentRevision' => 'new', 'conflict' => false,
            'writerChapter' => 'new-story', 'writerCheckUrl' => '/story/new', 'writerProtected' => false,
        ]);
        return $this->view->render('chapter/form', $vars + $sf + ['mode' => 'new-story', 'openRow' => $openRow, 'focusField' => $focus,
            'moreOpen' => $openRow === 'more', 'suggestRefused' => $this->suggestRefusedFlash()]);
    }

    private function wantsJson(): bool
    {
        return \App\JsonReply::wanted($this->request);
    }

    private function json(array $body, int $status = 200, array $headers = []): Response
    {
        return \App\JsonReply::of($body, $status, $headers);
    }

    /** A refused new-story post: the editor's JSON {error, row, field} or the same page with the posted values. */
    private function refuseNew(string $message, string $row, string $field, int $status = 422): Response
    {
        if ($row === '' && preg_match('/^ed-f-(notes|tags?|suggest|characters?|gift_to|access_password)/', $field) === 1) $row = 'more';
        if ($this->wantsJson()) return $this->json(['error' => $message, 'row' => $row, 'field' => $field], $status);
        return new Response($this->newStoryPage($this->draftInput(), $message, $row, $field), $status);
    }

    /** Story plus chapter 1 in one transaction: the new-story editor's Publish and Save as Draft. */
    private function createWithChapter(): Response|string
    {
        $json = $this->wantsJson();
        if (\App\Posting::paused($this->db, $this->uid())) {
            return $json ? $this->json(['error' => \App\Lang::t('error.forbidden')], 403) : \App\Posting::stopPage($this->view, $this->request, $this->app);
        }
        [$title, $summary, $notes, $ratingId, $categoryIds, $completed, $restricted, $language, $roundRobin, $isOriginal, $giftTo, $tagIds, $accessPassword, $accessClear, $characterIds, $suggest, $withdraw] = $this->storyInput();
        $chapterTitle = trim($this->postText('chapter_title'));
        $content = $this->postText('content');
        $before = trim($this->postText('notes_before'));
        $after = trim($this->postText('notes_after'));
        $rawPublishAt = trim($this->postText('publish_at'));
        $draft = ($this->request->post['draft'] ?? '') === '1';
        // Replay first, before the mutable policy checks: an identical retry never meets a refusal.
        $keys = new \App\SaveKeys($this->db, $this->uid());
        $key = null;
        $hash = '';
        if ($json) {
            $key = $this->request->post['save_key'] ?? null;
            if (!\App\SaveKeys::valid($key)) return $this->json(['error' => \App\Lang::t('chapter.err_save_key')], 422);
            $hash = hash('sha256', json_encode(['story-create', $title, $summary, $notes, $ratingId, $categoryIds, $completed, $restricted, $language,
                $roundRobin, $isOriginal, $giftTo, $tagIds, hash('sha256', $accessPassword), $accessClear, $characterIds, $suggest, $withdraw,
                $chapterTitle, $content, $before, $after, $rawPublishAt, $draft, \App\StoryInput::postAs($this->request->post), \App\Comic::posted($this->request->post)], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
            if (($seen = $keys->lookup($key, $hash)) !== null) {
                return isset($seen['redirect']) ? $this->json(['redirect' => $seen['redirect']]) : $this->json(['error' => \App\Lang::t('chapter.err_save_key_reused')], 409);
            }
        }
        if ($draft) {
            if ($title === '') $title = $chapterTitle !== '' ? $chapterTitle : \App\Lang::t('story.untitled');
        } elseif ($title === '') {
            return $this->refuseNew(\App\Lang::t('story.err_title'), 'story', 'ed-f-title');
        }
        if (!$this->validRating($ratingId)) return $this->refuseNew(\App\Lang::t($draft ? 'story.err_rating_draft' : 'story.err_rating'), 'rating', 'ed-f-rating');
        if ($this->authoring()->lockedViolation($this->uid(), $categoryIds, null)) {
            return $this->refuseNew(\App\Lang::t('story.err_locked_category'), 'categories', 'ed-f-category');
        }
        if (!$draft && trim($content) === '') return $this->refuseNew(\App\Lang::t('chapter.err_text'), '', 'ed-f-content');
        $view = \App\Comic::posted($this->request->post);
        $comic = \App\Comic::active($view);
        if (($err = \App\ChapterChecks::wordLimitError($content, $comic)) !== null) return $this->refuseNew($err, '', 'ed-f-content');
        if (($err = \App\ChapterChecks::imageError($this->db, $this->uid(), '', $content, $comic) ?? \App\ChapterChecks::missingImageError($this->app, $content, $draft)) !== null) return $this->refuseNew($err, '', 'ed-f-content');
        try {
            $publishAt = \App\ChapterChecks::canonicalPublishAt($rawPublishAt);
        } catch (\InvalidArgumentException) {
            return $this->refuseNew(\App\Lang::t('chapter.publish_invalid'), 'when', 'ed-f-publish');
        }
        $auto = $this->autoValidates();
        $landed = '';
        $hook = function (int $chapterId, int $position, string $slug) use ($draft, $auto, $publishAt, $keys, $key, $hash, $view, &$landed): void {
            if ($view !== null) \App\Comic::save($this->db, $slug, $view);
            $landed = $draft ? \App\Saved::url('/chapter/edit/' . $slug . '/' . $position, 'draft')
                : '/story/edit/' . $slug . '?submitted=' . ($auto ? ($publishAt !== null ? 'scheduled' : 'live') : 'held');
            if ($key !== null) $keys->record($key, $hash, $chapterId, 'story-create', $landed);
        };
        try {
            [, $slug, $cats, $seriesSlugs, $authorSlug, $challengeSlugs, $suggestOut] = $this->authoring()->createStoryWithChapter($this->uid(), [
                'title' => $title, 'summary' => $summary, 'notes' => $notes, 'rating_id' => $ratingId, 'category_ids' => $categoryIds,
                'restricted' => $restricted, 'language' => $language, 'round_robin' => $roundRobin, 'gift_to' => $giftTo, 'is_original' => $isOriginal,
                'tag_ids' => $tagIds, 'access_hash' => $accessPassword === '' ? null : password_hash($accessPassword, PASSWORD_DEFAULT),
                'character_ids' => $characterIds, 'completed' => $completed, 'suggest' => $suggest, 'withdraw' => $withdraw,
                'post_as' => \App\StoryInput::postAs($this->request->post),
            ], $auto, ['title' => $chapterTitle, 'content' => $content, 'before' => $before, 'after' => $after, 'publish_at' => $publishAt, 'draft' => $draft], $hook);
        } catch (\PDOException $e) {
            if ($key !== null && ($seen = $keys->lookup($key, $hash)) !== null && isset($seen['redirect'])) return $this->json(['redirect' => $seen['redirect']]);
            throw $e;
        }
        $this->staticCache()->purgeStory($slug, $cats, $seriesSlugs, $authorSlug, [], $challengeSlugs);
        $this->staticCache()->purgeAuthors();
        \App\ActivityLog::record($this->db, $this->uid(), 'story.create', $title);
        \App\ActivityLog::record($this->db, $this->uid(), 'chapter.create', rtrim($slug . ': ' . $chapterTitle, ': '));
        $this->flashSuggestRefused($suggestOut);
        if ($auto && $publishAt === null && !$draft) {
            (new \App\PublishFanout($this->db, $this->app->container->make(\App\MailGuard::class), rtrim((string) $this->app->config('base_url', 'http://localhost:8080'), '/')))->publish($slug);
        }
        return $json ? $this->json(['redirect' => $landed]) : Response::redirect($landed);
    }

    #[AuthAttr] #[Post]
    public function create(): Response|string
    {
        if (array_key_exists('content', $this->request->post)) return $this->createWithChapter();
        if (\App\Posting::paused($this->db, $this->uid())) return \App\Posting::stopPage($this->view, $this->request, $this->app);
        [$title, $summary, $notes, $ratingId, $categoryIds, $completed, $restricted, $language, $roundRobin, $isOriginal, $giftTo, $tagIds, $accessPassword, $accessClear, $characterIds, $suggest, $withdraw] = $this->storyInput();
        if ($title === '') {
            return $this->rejectedForm(null, \App\Lang::t('story.err_title'));
        }
        if (!$this->validRating($ratingId)) {
            return $this->rejectedForm(null, \App\Lang::t('story.err_rating'));
        }
        if ($this->authoring()->lockedViolation($this->uid(), $categoryIds, null)) {
            return $this->rejectedForm(null, \App\Lang::t('story.err_locked_category'));
        }
        // A new comic's choice lands with its story or not at all.
        $view = \App\Comic::posted($this->request->post);
        $this->db->begin();
        try {
            [$id, $slug, $cats, $seriesSlugs, $authorSlug, $challengeSlugs, $suggestOut] = $this->authoring()->createStory(
                $this->uid(), $title, $summary, $notes, $ratingId, $categoryIds, $this->autoValidates(), $restricted, $language, $roundRobin, $giftTo, $isOriginal, $tagIds,
                $accessPassword === '' ? null : password_hash($accessPassword, PASSWORD_DEFAULT), $characterIds, $completed, $suggest, $withdraw, \App\StoryInput::postAs($this->request->post));
            if ($view !== null) \App\Comic::save($this->db, $slug, $view);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $this->staticCache()->purgeStory($slug, $cats, $seriesSlugs, $authorSlug, [], $challengeSlugs);
        $this->staticCache()->purgeAuthors(); // a self-published story changes the directory's story counts (delete's rider)
        \App\ActivityLog::record($this->db, $this->uid(), 'story.create', $title);
        $this->flashSuggestRefused($suggestOut);
        $heard = \App\Notices::has('msg.thanks') || \App\Notices::has('msg.held'); // only carry the flag when the owner wrote a message
        return Response::redirect('/story/edit/' . $slug . ($heard ? '?submitted=' . ($this->autoValidates() ? 'live' : 'held') : ''));
    }

    #[AuthAttr]
    public function edit(string $slug): Response|string
    {
        $rows = $this->authoring()->formData($slug, $this->uid());
        $story = null;
        foreach ($rows as $r) {
            if ($r['k'] === 's') { $story = $r; break; }
        }
        if ($story === null) return new Response(\App\Lang::t('error.not_found'), 404);
        return $this->renderForm($rows, $story, null, $slug);
    }

    #[AuthAttr] #[Post]
    public function update(string $slug): Response|string
    {
        [$title, $summary, $notes, $ratingId, $categoryIds, $completed, $restricted, $language, $roundRobin, $isOriginal, $giftTo, $tagIds, $accessPassword, $accessClear, $characterIds, $suggest, $withdraw] = $this->storyInput();
        [$canonicalUrl, $crosspostUrl, $syndicationError] = $this->syndicationInput();
        if ($title === '') {
            return $this->rejectedForm($slug, \App\Lang::t('story.err_title'));
        }
        if (!$this->validRating($ratingId)) {
            return $this->rejectedForm($slug, \App\Lang::t('story.err_rating'));
        }
        if ($this->authoring()->lockedViolation($this->uid(), $categoryIds, $slug)) {
            return $this->rejectedForm($slug, \App\Lang::t('story.err_locked_category'));
        }
        if ($syndicationError !== null) {
            return $this->rejectedForm($slug, $syndicationError);
        }
        // The lock transition probe: a save that sets a password where none
        // existed flips public prose to gated forever, so the pre-write hash
        // decides the deferred re-purge below (the delete-path rider).
        $locking = !$accessClear && $accessPassword !== '';
        $wasOpen = true;
        if ($locking) {
            $old = $this->db->one('SELECT access_hash FROM stories WHERE slug = ? AND deleted_at IS NULL', [$slug]);
            $wasOpen = ($old['access_hash'] ?? null) === null || (string) $old['access_hash'] === '';
        }
        try {
            [$newSlug, $cats, $seriesSlugs, $authorSlug, $challengeSlugs, $suggestOut] = \App\Comic::savingView($this->db, $slug, \App\Comic::posted($this->request->post),
                fn(): array => $this->authoring()->updateStory(
                    $slug, $this->uid(), $title, $summary, $notes, $ratingId, $categoryIds, $completed, $restricted, $language,
                    $roundRobin, $giftTo, $canonicalUrl, $crosspostUrl, $isOriginal, $tagIds, $accessPassword, $accessClear, $characterIds, $suggest, $withdraw, \App\StoryInput::postAs($this->request->post)));
        } catch (\RuntimeException) {
            return new Response(\App\Lang::t('error.not_found'), 404);
        }
        // The list rider (finding 4): a title change re-renders the blob, a
        // restricted flip changes what guests see on public lists containing
        // the story. Caller-side lookup: Cache stays DB-free.
        $listSlugs = (new \App\Repositories\ListsRepository($this->db))->publicListSlugsForStory($this->storyId($newSlug));
        $this->staticCache()->purgeStory($newSlug, $cats, $seriesSlugs, $authorSlug, $listSlugs, $challengeSlugs);
        if ($newSlug !== $slug) {
            $this->staticCache()->purgeStory($slug, $cats, $seriesSlugs, $authorSlug, $listSlugs, $challengeSlugs); // old URLs' files too
        }
        if ($locking && $wasOpen) {
            // A guest render already in flight when the purge ran can finish
            // after it and re-store pre-lock bytes, and a locked story is
            // never purged again by later writes - the stale public prose
            // would stand until pages:prune. The re-purge runs after this
            // response is sent (the delete pattern's deferred rider), so
            // only renders that outlast this entire request can slip through.
            $this->app->defer(function () use ($newSlug, $slug, $cats, $seriesSlugs, $authorSlug, $listSlugs, $challengeSlugs): void {
                $this->staticCache()->purgeStory($newSlug, $cats, $seriesSlugs, $authorSlug, $listSlugs, $challengeSlugs);
                if ($newSlug !== $slug) {
                    $this->staticCache()->purgeStory($slug, $cats, $seriesSlugs, $authorSlug, $listSlugs, $challengeSlugs);
                }
            });
        }
        \App\ActivityLog::record($this->db, $this->uid(), 'story.update', $newSlug);
        $this->flashSuggestRefused($suggestOut);
        return \App\Saved::to('/story/edit/' . $newSlug); // the edit page answers "Saved." so the owner knows it took
    }

    /** Carry the save's refused names across the redirect, one line per
     *  name with its reason. A pending row's own listing covers attached and
     *  parked names, so only the refusals need the trip. */
    private function flashSuggestRefused(array $suggestOut): void
    {
        $refused = $suggestOut['refused'] ?? [];
        if ($refused === []) return;
        $lines = [];
        foreach ($refused as $name => $reason) {
            $lines[] = $name . ' (' . \App\Lang::t('story.suggest_refused_' . $reason) . ')';
        }
        $this->session->set('suggest_refused', $lines);
    }

    /** Read-and-forget the refusal flash for the form's next render. */
    private function suggestRefusedFlash(): array
    {
        $lines = $this->session->get('suggest_refused', []);
        if ($lines !== []) { $this->session->forget('suggest_refused'); }
        return is_array($lines) ? $lines : [];
    }

    #[AuthAttr] #[Post]
    public function delete(string $slug): Response
    {
        try {
            [$slug, $cats, $seriesSlugs, $authorSlug, $challengeSlugs] = $this->authoring()->deleteStory($slug, $this->uid());
        } catch (\RuntimeException) {
            return new Response(\App\Lang::t('error.not_found'), 404);
        }
        // A soft-deleted story leaves every public list's guest render (the rider).
        $listSlugs = (new \App\Repositories\ListsRepository($this->db))->publicListSlugsForStory($this->storyId($slug));
        $this->staticCache()->purgeStory($slug, $cats, $seriesSlugs, $authorSlug, $listSlugs, $challengeSlugs);
        $this->staticCache()->purgeAuthors(); // the directory's story counts changed
        // A guest render already in flight when the purge ran can finish after
        // it and re-store pre-delete bytes, and a deleted story is never
        // purged again by later writes - the stale page would stand until
        // pages:prune. The re-purge runs after this response is sent, so only
        // renders that outlast this entire request can still slip through.
        $this->app->defer(fn () => $this->staticCache()->purgeStory($slug, $cats, $seriesSlugs, $authorSlug, $listSlugs, $challengeSlugs));
        \App\ActivityLog::record($this->db, $this->uid(), 'story.delete', $slug);
        return Response::redirect('/account');
    }

    #[AuthAttr] #[Post]
    public function cover(string $slug): Response
    {
        try {
            $story = $this->authoring()->ownStory($slug, $this->uid());
        } catch (\RuntimeException) {
            return new Response(\App\Lang::t('error.not_found'), 404);
        }
        // Cover uploads are throttled like avatars (the profile_save numbers:
        // ten per member and thirty per IP in 15 minutes), staff included:
        // covers are open-signup surface, so a bot cannot churn bytes.
        if (!(new \App\AttemptLimiter($this->db))->claim('cover_save', (string) $this->uid(), $this->request->ip, self::COVER_MAX_PER_MEMBER, self::COVER_MAX_PER_IP)) {
            return new Response(\App\Lang::t('account.too_many_changes'), 429);
        }
        $file = $this->request->file('cover');
        if ($file === null) {
            return new Response(\App\Lang::t('common.cover_rejected'), 422);
        }
        $isAdmin = (int) ($this->db->one('SELECT is_admin FROM users WHERE id = ?', [$this->uid()])['is_admin'] ?? 0) === 1;
        $quota = \App\StorageQuota::forApp($this->app);
        try {
            $path = $quota->putUnderCap($file, $isAdmin, $this->storage);
        } catch (\Kip\UploadException) {
            return new Response(\App\Lang::t('common.cover_rejected'), 422);
        }
        if ($path === null) return new Response(\App\Lang::t('images.storage_full'), 422);
        $old = (string) ($this->db->one('SELECT cover_path FROM stories WHERE id = ?', [$story['id']])['cover_path'] ?? '');
        \App\Extension\Gate::writeAs($this->db, (int) $this->uid(), fn () => $this->db->query('UPDATE stories SET cover_path = ? WHERE id = ?', [$path, $story['id']]));
        \App\ActivityLog::by($this->db, $this->session, 'story.cover', $slug);
        [$seriesSlugs, $authorSlug] = $this->authoring()->purgeData((int) $story['id'], (int) $story['author_id']);
        $this->staticCache()->purgeStory($slug, $this->authoring()->categorySlugs((int) $story['id']), $seriesSlugs, $authorSlug);
        // The purge first, then the retire: no cached page keeps pointing at
        // a file that is already gone. removeFile releases the counter and
        // unlinks only when nothing else references the file.
        if ($old !== '') $quota->removeFile(basename($old));
        return Response::redirect('/story/edit/' . $slug);
    }

    /** Rejected values never stand in for the saved identity or its access gate. */
    private function rejectedForm(?string $slug, string $error): Response
    {
        $rows = $this->authoring()->formData($slug, $this->uid());
        $story = null;
        foreach ($rows as $row) {
            if ($row['k'] === 's') { $story = $row; break; }
        }
        if ($slug !== null && $story === null) return new Response(\App\Lang::t('error.not_found'), 404);
        return new Response($this->renderForm($rows, $story, $error, $slug, $this->draftInput()), 422);
    }

    /** Retain raw, explicitly named fields; passwords are represented only by a notice flag. */
    private function draftInput(): array
    {
        $draft = \App\StoryInput::retry($this->request->post);
        $draft['chapter'] = [];
        foreach (['chapter_title', 'content', 'notes_before', 'notes_after', 'publish_at'] as $name) $draft['chapter'][$name] = $this->postText($name);
        return $draft;
    }

    private function postText(string $name): string
    {
        $value = $this->request->post[$name] ?? '';
        return is_scalar($value) ? (string) $value : '';
    }

    /** @param array[] $rows formData output; $story null on the create form */
    private function renderForm(array $rows, ?array $story, ?string $error, ?string $editSlug, ?array $draft = null): string
    {
        $coauthors = [];
        $gateValue = null;
        $comicView = '';
        foreach ($rows as $r) {
            if ($r['k'] === 'gate') $gateValue = $r['b'];
            if ($r['k'] === 'comic') $comicView = (string) $r['b'];
        }
        foreach ($rows as $r) {
            if ($r['k'] === 'co') $coauthors[] = ['id' => (int) $r['a'], 'penname' => (string) $r['b']];
        }
        $selectedCats = $story === null ? [] : array_filter(explode(',', (string) ($story['e'] ?? '')), 'strlen');
        $chapters = [];
        if ($story !== null && ($story['h'] ?? null) !== null && $story['h'] !== '[]') {
            $chapters = json_decode((string) $story['h'], true) ?: [];
            usort($chapters, static fn(array $x, array $y): int => (int) $x['position'] <=> (int) $y['position']);
        }
        $savedValues = $story === null ? [] : [
            'title' => $story['b'], 'summary' => $story['c'],
            'notes' => $story['d'], 'rating_id' => $story['f'], 'completed' => $story['g'],
            'restricted' => (int) $story['i'],
            'language' => (string) $story['j'],
            'round_robin' => (int) $story['p'],
            'is_original' => (int) ($story['r'] ?? 0),
            'gift_to' => (string) ($story['q'] ?? ''),
            'comic_view' => $comicView,
            'canonical_url' => (string) ($story['n'] ?? ''),
            'crosspost_url' => (string) ($story['o'] ?? ''),
        ];
        $formTitle = $story === null ? \App\Lang::t('story.new_heading') : \App\Lang::t('story.edit_heading');
        return $this->view->render('story/form', \App\StoryFormVars::build($rows, $selectedCats, $savedValues, $draft) + [
            'title' => $formTitle,
            'head' => $this->head()->withTitle($formTitle)
                ->withCanonical($this->request->path)->withNoindex(),
            'theme' => \App\Theme::current($this->request),
            'request' => $this->request,
            'navFile' => (string) $this->app->config('nav_file', ''),
            'path' => $this->request->path,
            'story' => $story === null ? null : ['slug' => (string) $editSlug] + $savedValues,
            'gateSettings' => $story === null ? '' : Gate::slot('story_settings', ['slug' => (string) $editSlug, 'csrf' => $this->session->csrfToken(), 'value' => $gateValue]),
            'suggestRefused' => $this->suggestRefusedFlash(),
            'chapters' => $chapters,
            // coauthor management is the owner/admin's; l/m ride the 's' row only
            'coauthors' => $coauthors,
            'canManageCoauthors' => $story !== null && ($this->uid() === (int) $story['l'] || (int) $story['m'] === 1),
            'csrf' => $this->session->csrfToken(),
            'error' => $error,
            'writerLabels' => [
                'unsaved' => \App\Lang::t('writer.unsaved'),
                'saved' => \App\Lang::t('writer.saved'),
                'saving' => \App\Lang::t('writer.saving'),
            ],
            'notice' => $story === null || $error !== null ? '' : ($this->submitNotice() ?: (\App\Saved::message($this->request) === 'admin.saved_saved' ? \App\Lang::t('admin.saved_saved') : '')),
            'loggedIn' => true,
        ]);
    }

    /** The owner's thank-you (and held notice) shown once after a new story is submitted. */
    private function submitNotice(): string
    {
        $state = (string) ($this->request->get['submitted'] ?? '');
        if ($state === 'scheduled') return '<p>' . htmlspecialchars(\App\Lang::t('story.submitted_scheduled'), ENT_QUOTES) . '</p>';
        if ($state !== 'live' && $state !== 'held') return '';
        $thanks = \App\Notices::html('msg.thanks');
        if ($thanks === '') $thanks = '<p>' . htmlspecialchars(\App\Lang::t($state === 'held' ? 'story.submitted_held' : 'story.submitted_live'), ENT_QUOTES) . '</p>';
        return $thanks . ($state === 'held' ? \App\Notices::html('msg.held') : '');
    }

    private function authoring(): \App\Repositories\AuthoringRepository
    {
        return new \App\Repositories\AuthoringRepository($this->db);
    }

    private function uid(): int
    {
        return (int) $this->session->get('user_id');
    }

    /** The story's id for the purge rider's list lookup; 0 when the row is
     *  gone (a hard miss that publicListSlugsForStory turns into no slugs). */
    private function storyId(string $slug): int
    {
        return (int) ($this->db->one('SELECT id FROM stories WHERE slug = ?', [$slug])['id'] ?? 0);
    }

    private function autoValidates(): bool
    {
        $role = (string) ($this->db->one('SELECT role FROM users WHERE id = ?', [$this->uid()])['role'] ?? 'member');
        return !((bool) $this->app->config('validation_required', true))
            || in_array($role, ['validated_author', 'moderator', 'admin'], true);
    }

    /** POST paths are not budget-bound: a forged or stale rating id is a 422,
     *  never an FK violation surfacing as the kernel's generic 500. */
    private function validRating(int $ratingId): bool
    {
        return $this->db->one('SELECT 1 AS x FROM ratings WHERE id = ?', [$ratingId]) !== null;
    }

    /** The viewing member, or 0: App\Viewer validates the session's
     *  password epoch, so a revoked session sees the guest page. */
    private function viewerId(): int
    {
        return \App\Viewer::id($this->request, $this->session, $this->db);
    }

    private function staticCache(): \App\StaticCache\Cache
    {
        // Config-injected dir when present (the AdminstoriesController/Importer
        // pattern), the tree's public/cache otherwise: tests pin
        // through-controller purges without ever writing into the real dir.
        return \App\StaticCache\Cache::configured($this->app);
    }

    /** @return array{string,string,string,int,array,bool,bool,string,bool,bool,string,array,string,bool,?array,array,array} */
    private function storyInput(string $titleKey = 'title'): array
    {
        return \App\StoryInput::from($this->request->post, $titleKey);
    }

    private function suggestInput(): array
    {
        return \App\StoryInput::suggest($this->request->post);
    }

    /** The signed-in viewer's role, for the owner and moderator tools on the
     *  story page. It comes from the session check Viewer::id already ran on
     *  this request (no query); the view only shows buttons, every write
     *  re-checks the role. */
    private function viewerRole(int $me): string
    {
        return $me === 0 ? '' : \App\SessionGuard::role();
    }

    private function head(): \App\Seo\Head
    {
        return \App\Seo\Head::make(
            siteName: (string) $this->app->config('site_name', 'Kiption'),
            ogImage: (string) $this->app->config('og_image', ''),
            baseUrl: rtrim((string) $this->app->config('base_url', ''), '/'),
        );
    }

    /** The two syndication fields share the support_url rules: http(s) only and
     *  200 characters max (the form's maxlength is client-side only), plus the
     *  one-state-at-a-time law. @return array{0: string, 1: string, 2: ?string}
     *  canonical, cross-post, error (null when the pair is valid). */
    private function syndicationInput(): array
    {
        $canonical = trim($this->postText('canonical_url'));
        $crosspost = trim($this->postText('crosspost_url'));
        foreach ([$canonical, $crosspost] as $url) {
            if ($url !== '' && (strlen($url) > 200 || !preg_match('#^https?://#', $url))) {
                return ['', '', 'Syndication URLs must start with http:// or https:// (max 200 characters).'];
            }
        }
        if ($canonical !== '' && $crosspost !== '') {
            return ['', '', 'Choose one syndication state: fill either the canonical URL or the cross-post URL, not both.'];
        }
        return [$canonical, $crosspost, null];
    }

    /** The three syndication states shape the Head: an external canonical wins
     *  and deindexes the local page; a cross-post suppresses the canonical link
     *  (og:url keeps the self URL). Shared by the story view and chapter reads
     *  so the state applies to every page of the story. */
    private function applySyndication(\App\Seo\Head $head, array $story): \App\Seo\Head
    {
        if ((string) ($story['canonical_url'] ?? '') !== '') {
            return $head->withCanonicalUrl((string) $story['canonical_url'])->withNoindex();
        }
        if ((string) ($story['crosspost_url'] ?? '') !== '') {
            return $head->withCanonicalSuppressed();
        }
        return $head;
    }

    /** The comp's own reading-speed arithmetic (~248 by its numbers). */
    private const WORDS_PER_MINUTE = 250;

    /** C4: the member-only progress column leaves the story row and becomes
     *  the envelope's progress block. null for guests (the guest query never
     *  carries the key: the static cache renders the identical shape) and for
     *  members with no reading_history row (the LEFT JOIN went NULL).
     *  The reading-history fold's PHP side. last_position rides the member's
     *  LEFT JOIN; read_pct and minutes_left derive here from the validated
     *  chapters array the page already decoded (review: the SQL pair ran the
     *  identical chapter-range SUM twice per render), clamped on both axes:
     *  stale stories.word_count can push pct past 100 and minutes negative,
     *  and a chapter delete can leave last_position pointing at a position
     *  that no longer validates (Continue would 404). When nothing at or
     *  below last_position survives, the member simply gets no progress.
     *  @param array<int, array{position: int, word_count: int}> $chapters ksorted by position
     *  @return array{last_position: int, read_pct: ?int, minutes_left: ?int}|null */
    private function progressOf(array &$story, array $chapters): ?array
    {
        if (!array_key_exists('last_position', $story)) return null;
        $last = $story['last_position'];
        unset($story['last_position']);
        if ($last === null) return null;
        $last = (int) $last;
        $clamped = null;
        $wordsThrough = 0;
        foreach ($chapters as $p => $c) {
            if ($p <= $last) { $clamped = $p; $wordsThrough += (int) $c['word_count']; }
        }
        if ($clamped === null) return null;
        $total = (int) $story['word_count'];
        return [
            'last_position' => $clamped,
            'read_pct' => \App\Comic::percent($wordsThrough, $total),
            'minutes_left' => max(0, (int) round(($total - $wordsThrough) / self::WORDS_PER_MINUTE)),
        ];
    }

    /** C5: the member-only bookmarks blob becomes the envelope's bookmark
     *  list (position + note; a NULL position means the chapter row is gone,
     *  the note stays). Guests never carry the key: no reader's notes ever
     *  reach another reader's bytes. @param array<string,mixed> $story mutated
     *  @return list<array{position: ?int, note: string, at: string}> */
    private function bookmarksOf(array &$story): array
    {
        if (!array_key_exists('bookmarks_blob', $story)) return [];
        $bookmarks = [];
        foreach (json_decode((string) $story['bookmarks_blob'], true) ?: [] as $b) {
            $bookmarks[] = ['position' => $b['position'] === null ? null : (int) $b['position'], 'note' => (string) $b['note'], 'at' => (string) ($b['at'] ?? '')];
        }
        unset($story['bookmarks_blob']);
        return $bookmarks;
    }

    /** Book node shared by view (full TOC) and read (current chapter only). */
    private function bookJsonLd(\App\Seo\Head $head, array $story, array $hasPart): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'Book',
            'name' => $story['title'],
            'author' => $story['penname'],
            'url' => $head->url('/story/view/' . $story['slug']),
            'hasPart' => $hasPart,
        ];
    }

}
