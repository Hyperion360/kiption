<?php // app/Features/User/UserController.php
namespace App\Features\User;
use Kip\{App, Database, Http\Request, Http\Response, Session, View};
use Kip\Routing\{Auth as AuthAttr, Get, Post};
use App\Repositories\UserRepository;

final class UserController
{
    public function __construct(
        private View $view,
        private Request $request,
        private Session $session,
        private App $app,
        private UserRepository $users,
        private Database $db,
        private \App\MailGuard $mailer,
    ) {}

    public function view(string $slug): Response|string
    {
        if ($this->profilesHidden()) return Response::redirect('/auth/login');
        $me = \App\Viewer::id($this->request, $this->session, $this->db);
        [$perPage] = $this->paginate();
        $sort = $this->sort();
        $profile = $this->users->profilePage($slug, $sort, $perPage);
        if ($profile === null) return $this->movedOrMissing($slug, '/user/view/');
        // The author's stories and favorites live on this page (one indexable
        // URL per author); the listing pages hold only page two onward.
        [$stories, $moreStories] = UserRepository::decodeShelf($profile['story_list'] ?? null, $perPage);
        [$favorites, $moreFavorites] = UserRepository::decodeShelf($profile['favorite_list'] ?? null, $perPage);
        unset($profile['story_list'], $profile['favorite_list']);
        $hasBio = trim((string) ($profile['bio'] ?? '')) !== '';
        // The recommendation fold arrives as one JSON array from the same
        // statement, so no title or note can be mistaken for a separator.
        $recs = [];
        foreach ((array) json_decode((string) ($profile['rec_list'] ?? '[]'), true) as $r) {
            if (!\is_array($r) || !isset($r['id'], $r['title'], $r['slug'])) continue;
            $recs[] = ['id' => (int) $r['id'], 'title' => (string) $r['title'], 'slug' => (string) $r['slug'], 'note' => (string) ($r['note'] ?? '')];
        }
        unset($profile['rec_list']);
        // The owner-defined fields arrive as one JSON array from the same
        // statement; a link only survives if it is still a plain http(s) URL.
        $fields = [];
        foreach ((array) json_decode((string) ($profile['field_list'] ?? '[]'), true) as $f) {
            if (!\is_array($f) || !isset($f['label'], $f['type'], $f['value'])) continue;
            $url = $f['type'] === 'url' ? \App\ProfileFields::safeUrl((string) $f['value']) : null;
            if ($f['type'] === 'url' && $url === null) continue;
            $fields[] = ['label' => (string) $f['label'], 'type' => (string) $f['type'], 'value' => (string) $f['value'], 'url' => $url,
                'host' => $url === null ? '' : \App\ProfileFields::hostLabel($url), 'staff' => (int) ($f['staff'] ?? 0) === 1];
        }
        unset($profile['field_list']);
        $pseuds = json_decode((string) ($profile['pseud_list'] ?? '[]'), true) ?: [];
        unset($profile['pseud_list']);
        $site = (string) $this->app->config('site_name', 'Kiption');
        $head = $this->head()->withTitle($profile['penname'])
            ->withDescription($hasBio ? trim((string) $profile['bio']) : \App\Lang::t('user.meta_stories_by', ['name' => $profile['penname'], 'site' => $site]))
            ->withCanonical('/user/view/' . $slug);
        // No about text means no unique content of the page's own: keep it out
        // of the index but let crawlers follow its story links.
        if (!$hasBio) $head = $head->withNoindex();
        // Person JSON-LD url is absolute: Head.php's own rule, the series ruling
        $head = $head->withJsonLd(['@context' => 'https://schema.org', '@type' => 'Person',
            'name' => $profile['penname'], 'url' => $head->url('/user/view/' . $slug)]);
        if ($profile['avatar_path'] !== null && (string) $profile['avatar_path'] !== '') {
            // og:image needs an absolute URL; url() is Head's own absolutizer
            $head = $head->withOgImage($head->url((string) $profile['avatar_path']));
        }
        $chosen = $this->chosenSort();
        // The meta robots tag alone carries the noindex: an X-Robots-Tag
        // header would keep every bio-less profile out of the static cache.
        return $this->view->render('user/view', [
            'title' => $profile['penname'],
            'head' => $head,
            'theme' => \App\Theme::current($this->request),
            'request' => $this->request,
            'navFile' => (string) $this->app->config('nav_file', ''),
            'path' => $this->request->path,
            'slug' => $slug,
            'profile' => $profile,
            'recs' => $recs,
            'fields' => $fields,
            'pseuds' => $pseuds,
            'stories' => $stories,
            'moreStories' => $moreStories,
            'favorites' => $favorites,
            'moreFavorites' => $moreFavorites,
            'sortQuery' => $chosen === '' ? '' : '&amp;sort=' . $chosen,
            'me' => $me,
            'gatePanel' => \App\Extension\Gate::slot('profile', ['value' => $profile['gate_profile'] ?? null]),
            // The mute button needs a token, but a cookieless render must not
            // grow one (the cacheable-path rule): the ChallengesController idiom.
            'csrf' => $me !== 0 ? $this->session->csrfToken() : '',
            'loggedIn' => $me !== 0,
        ]);
    }

    /** No live profile has this address. If a member left it behind when they
     *  changed their pen name, send the reader to where that member lives now
     *  (a live slug always wins: this runs only after the live lookup missed). */
    private function movedOrMissing(string $slug, string $prefix): Response
    {
        $to = $this->users->movedProfileSlug($slug);
        if ($to !== null) return Response::redirect($prefix . $to, 301);
        return new Response(\App\Lang::t('error.not_found'), 404);
    }

    /** An unpaged listing lives on the profile now: one 301 to the section
     *  under the member's current name, or the 404 a missing profile gets. */
    private function toSection(string $slug, string $section): Response
    {
        $current = $this->users->findByProfileSlug($slug) !== null ? $slug : $this->users->movedProfileSlug($slug);
        if ($current === null) return new Response(\App\Lang::t('error.not_found'), 404);
        // A 301 is cached by browsers; the max-age lets a later change reach them.
        return Response::redirect('/user/view/' . $current . '#' . $section, 301)->withHeader('Cache-Control', 'public, max-age=86400');
    }

    /** A page past the end (an old link, a shelf that shrank) holds nothing:
     *  send the reader to the shelf on the profile. A 302, since the page can
     *  fill again as the shelf grows. */
    private function pastTheEnd(string $slug, string $section): Response
    {
        return Response::redirect('/user/view/' . $slug . '#' . $section, 302);
    }

    /** Page one with no sort choice is the profile shelf itself, whatever
     *  else rides the query string (utm_ tags, junk page values). */
    private function isShelf(): bool
    {
        return $this->page() === 1 && !isset($this->request->get['sort']);
    }

    public function stories(string $slug): Response|string
    {
        if ($this->profilesHidden()) return Response::redirect('/auth/login');
        if ($this->isShelf()) return $this->toSection($slug, 'stories');
        [$perPage, $offset] = $this->paginate();
        $sort = $this->sort();
        $tab = $this->users->storiesTab($slug, $sort, $perPage, $offset);
        if ($tab === null) return $this->movedOrMissing($slug, '/user/stories/');
        if ($tab['stories'] === []) return $this->pastTheEnd($slug, 'stories');
        return $this->renderTab($slug, 'stories', $tab, \App\Lang::t('user.stories_by'), '/user/stories/' . $slug);
    }

    public function favorites(string $slug): Response|string
    {
        if ($this->profilesHidden()) return Response::redirect('/auth/login');
        if ($this->isShelf()) return $this->toSection($slug, 'favorites');
        [$perPage, $offset] = $this->paginate();
        $tab = $this->users->favoritesTab($slug, $perPage, $offset);
        if ($tab === null) return $this->movedOrMissing($slug, '/user/favorites/');
        if ($tab['stories'] === []) return $this->pastTheEnd($slug, 'favorites');
        return $this->renderTab($slug, 'favorites', $tab, \App\Lang::t('user.favorites_of'), '/user/favorites/' . $slug);
    }

    /** Both verbs share the /user/contact/{slug} action name (the router derives
     *  it from the URL segment), so one multi-verb action dispatches: GET renders
     *  the form, POST runs the send path. */
    #[AuthAttr] #[Get] #[Post]
    public function contact(string $slug): Response|string
    {
        if (($r = \App\Features::guard('contact')) !== null) return $r;
        if ($this->request->method === 'POST') return $this->send($slug);
        $target = $this->users->findByProfileSlug($slug);
        if ($target === null || (int) $target['id'] === (int) $this->session->get('user_id')) {
            return new Response(\App\Lang::t('error.not_found'), 404);
        }
        return $this->renderContactForm($slug, $target, null, false);
    }

    /** Mailbombing guard: 3 messages per sender per hour, enforced by ONE
     *  guarded INSERT (the report-intake pattern): the hour-window count rides
     *  inside the INSERT..SELECT, and rowCount() is the throttle signal, so two
     *  concurrent sends cannot both pass a check-then-act count (the exact race
     *  the Phase 6b pass fixed for the guest review throttle). The log row is
     *  spent even when the transport fails, so a flaky mailer cannot be used to
     *  probe the limit. */
    private function send(string $slug): Response|string
    {
        $me = (int) $this->session->get('user_id');
        $target = $this->users->findByProfileSlug($slug);
        if ($target === null || (int) $target['id'] === $me) return new Response(\App\Lang::t('error.not_found'), 404);
        $body = trim($this->request->postStr('body'));
        if ($body === '' || strlen($body) > 5000) {
            return new Response($this->renderContactForm($slug, $target, \App\Lang::t('contact.err_message'), false), 422);
        }
        if (($blocked = \App\Features\Wordfilter\WordFilter::refusal($this->db, $body)) !== null) return new Response($this->renderContactForm($slug, $target, $blocked, false), 422);
        $guard = $this->db->query(
            "INSERT INTO contact_log (sender_id, target_id)
             SELECT ?, ? WHERE (SELECT COUNT(*) FROM contact_log
                                WHERE sender_id = ? AND created_at > strftime('%Y-%m-%dT%H:%M:%fZ', 'now', '-1 hour')) < 3",
            [$me, (int) $target['id'], $me]
        );
        if ($guard->rowCount() === 0) {
            return new Response($this->renderContactForm($slug, $target, \App\Lang::t('contact.err_rate'), false), 429);
        }
        $sender = $this->db->one('SELECT penname, profile_slug FROM users WHERE id = ?', [$me]);
        $base = rtrim((string) $this->app->config('base_url', ''), '/');
        // {message} is the member's typed body: it rides the interpolation pair,
        // never the template text, so a message quoting a placeholder stays literal.
        [$subject, $tpl] = \App\Templates::get($this->db, 'member_contact', 'Message from {penname}',
            "{message}\n\nReply via {url}");
        $pairs = [
            '{message}' => $body, '{penname}' => (string) $sender['penname'],
            '{sender_slug}' => (string) $sender['profile_slug'],
            '{url}' => "{$base}/user/contact/{$sender['profile_slug']}",
        ];
        try {
            $this->mailer->send((string) $target['email'], strtr($subject, $pairs), strtr($tpl, $pairs));
        } catch (\Throwable $e) {
            error_log("Contact mail failed: {$e->getMessage()}");
            return new Response($this->renderContactForm($slug, $target, \App\Lang::t('contact.err_send'), false), 500);
        }
        return $this->renderContactForm($slug, $target, null, true);
    }

    /** The form and the sent page share one view; the target's address is the
     *  mail transport's business, never rendered. */
    private function renderContactForm(string $slug, array $target, ?string $error, bool $sent): string
    {
        $contactTitle = \App\Lang::t('user.contact_heading', ['name' => $target['penname']]);
        return $this->view->render('user/contact', [
            'title' => $contactTitle,
            'head' => $this->head()->withTitle($contactTitle)->withNoindex(),
            'theme' => \App\Theme::current($this->request),
            'request' => $this->request,
            'navFile' => (string) $this->app->config('nav_file', ''),
            'path' => $this->request->path,
            'slug' => $slug,
            'target' => $target,
            'error' => $error,
            'sent' => $sent,
            'csrf' => $this->session->csrfToken(),
            'loggedIn' => true,
        ]);
    }

    /** Both listings reuse browse/recent.php verbatim. They hold the overflow
     *  past the author page's first page (the unpaged URL 301s to the author
     *  page), so they are never indexed: meta noindex plus the X-Robots-Tag
     *  header, links still followed. */
    private function renderTab(string $slug, string $section, array $tab, string $prefix, string $baseUrl): Response|string
    {
        $profile = $tab['profile'];
        $title = $prefix . $profile['penname'];
        $head = $this->head()->withTitle($title)
            ->withDescription(\App\Lang::t('user.listing_meta', ['title' => $title, 'site' => (string) $this->app->config('site_name', 'Kiption')]))
            // Each overflow page names itself: the unpaged URL is a redirect.
            ->withCanonical($baseUrl . '?page=' . $this->page());
        // The cookie-gated idiom: the listing is a public page, so cookieless
        // guests never start a session.
        $me = \App\Viewer::id($this->request, $this->session, $this->db);
        $data = [
            'title' => $title,
            'head' => $head->withNoindex(),
            'theme' => \App\Theme::current($this->request),
            'request' => $this->request,
            'loggedIn' => $me !== 0,
            'navFile' => (string) $this->app->config('nav_file', ''),
            'path' => $this->request->path,
            'stories' => $tab['stories'],
            'page' => $this->page(),
            'hasOlder' => $tab['hasMore'],
            'baseUrl' => $baseUrl,
            'activeSort' => $this->chosenSort(),
            // Unsorted page one is a 301 to the profile shelf, so Newer links there directly.
            'firstPageHref' => $this->chosenSort() === '' ? '/user/view/' . $slug . '#' . $section : '',
            // The listing holds only the overflow; the way back is the author's page.
            'backHref' => '/user/view/' . $slug,
            'backLabel' => \App\Lang::t('user.back_to_profile', ['name' => $profile['penname']]),
        ];
        return (new Response($this->view->render('browse/recent', $data), 200))->withHeader('X-Robots-Tag', 'noindex, follow');
    }

    /** The owner switched public profiles off: visitors are sent to sign in. Members see profiles as usual. */
    private function profilesHidden(): bool
    {
        return !\App\Settings::on('profiles_public')
            && \App\Viewer::id($this->request, $this->session, $this->db) === 0;
    }

    private function head(): \App\Seo\Head
    {
        return \App\Seo\Head::make(
            siteName: (string) $this->app->config('site_name', 'Kiption'),
            ogImage: (string) $this->app->config('og_image', ''),
            baseUrl: rtrim((string) $this->app->config('base_url', ''), '/'),
        );
    }

    /** ?sort= is whitelisted in PHP before the repository interpolates it;
     *  junk coerces to 'recent' (the BrowseController page-param philosophy). */
    private function sort(): string
    {
        $asked = (string) ($this->request->get['sort'] ?? '');
        return $asked === '' ? $this->defaultSort() : ($asked === 'alpha' ? 'alpha' : 'recent');
    }

    private function defaultSort(): string
    {
        return \App\Settings::get('default_sort') === 'alpha' ? 'alpha' : 'recent';
    }

    /** The visitor's sort when it differs from the site default, so a link
     *  carries it; '' when the default already gives the same order. */
    private function chosenSort(): string
    {
        $sort = $this->sort();
        return $sort === $this->defaultSort() ? '' : $sort;
    }

    /** Coerced page param: junk, zero and negatives become page 1. */
    private function page(): int
    {
        return max(1, (int) ($this->request->get['page'] ?? 1));
    }

    /** Overflow guard: (page - 1) * perPage must stay an int, or a hostile
     *  page=99999999999999999999 makes the offset a float and the repository
     *  TypeError turns the listing into a 500. Cap page so it cannot. */
    private function paginate(): array
    {
        $perPage = max(1, (int) $this->app->config('items_per_page', 20));
        $page = min($this->page(), intdiv(PHP_INT_MAX, $perPage));
        return [$perPage, ($page - 1) * $perPage];
    }
}
