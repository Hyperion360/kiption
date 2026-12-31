# Kiption

[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777bb4.svg)](README.md#requirements)
![SQLite with WAL](https://img.shields.io/badge/storage-SQLite%20WAL-003b57.svg)

An open source fiction archive, built with Kip, for original fiction and fanfiction.
PHP 8.3 and SQLite. No JavaScript frameworks, no runtime dependencies
beyond the [Kip](https://github.com/Hyperion360/kip) framework, no build
step. Runs on shared hosting.

![The reader: The Lantern Keeper's Daughter, chapter 1, in the Night theme](docs/reader-hero.png)

Kiption is a modern eFiction alternative. An archive still running
eFiction 3.5.5 or older stops with fatal errors on PHP 8. Kiption covers
the eFiction feature set, imports an eFiction archive with one command
(HTML converted to markdown, legacy passwords keep working, old URLs
301 to their new addresses), imports any EPUB you already own (Archive
of Our Own's own download button, FanFicFare output, or any platform
with an EPUB export), and serves anonymous pages from a static cache
on a one-query-per-page budget.

If you are coming from Wattpad, Royal Road, Fanfiction.net, Archive of
Our Own, WebNovel, or Substack and want an archive you host and
control, read [Why Kiption](docs/guides/COMPARE.md). Hosted flagship:
https://kiption.com (launching); self-hosting is free forever.

## Requirements

- PHP 8.3+ with the pdo_sqlite extension
- Composer (only for the development/VPS install; the shared-host release
  ZIP needs none)
- Network access to fetch `kip/framework` from its GitHub repository
  (during framework development, a temporary Composer path repository
  pointing at a local kip checkout may be substituted; do not commit it)

On a shared host (no Composer, no Git, no SSH), install from the release
ZIP instead: the step-by-step guide is in INSTALL.md, and the exact host
requirements, the support boundary, and what has been validated live in
docs/hosting-matrix.md.

## Hosted or self-hosted

Self-hosting is free forever: this repository is the whole product, and the
four commands below are the whole install on a server you control. On
shared hosting without shell access, install from the release ZIP instead
(INSTALL.md, "Shared hosting"): upload, create a setup token in your file
manager, and finish in the browser. Later releases upgrade in the browser
the same way: stage the release-root upgrade ZIP through the file manager,
open `/upgrade.php`, and let the endpoint verify, back up, switch, migrate,
and restore itself if the migration fails; owners with shell access can
run the same steps with `php site/upgrade/cli.php`. The support boundary
is explicit: compatible shared hosting means PHP 8.3+, pdo_sqlite, local
writable storage where SQLite WAL works, private files outside the web
root, HTTPS, cron, and working mail; see docs/hosting-matrix.md for the
full matrix, the measured browser-upgrade boundary, and the unsupported
list. If you would rather not run a server at all, Kiption Cloud hosts
archives for you from $9 a month, and yearly plans include eFiction
migration; see https://cloud.kiption.com.

The app ships no content policy: what an archive accepts is the operator's
call, and the seeded content-policy page is theirs to edit. The hosted
flagship bans works whose primary purpose is sexual gratification; romance,
including mature romance behind the content gate, stays welcome there.

## Run it

    composer install
    php bin/kip migrate
    php bin/kip user:create you@example.com 'a strong password' --admin
    php bin/kip serve

The `user:create` line creates your admin account; run it without a password
argument to be prompted with hidden input instead.

Detailed guide: INSTALL.md (permissions, SMTP, cron, troubleshooting,
upgrades).

Tests:

    vendor/bin/phpunit

Demo content for trying every feature by hand:

    php bin/kip db:seed      # the small fixture the tests use (skip if already seeded)
    KIP_ENV=dev php bin/kip db:demo   # 15 stories, 14 accounts, reviews, lists, messages, a full queue

Every demo account's password is `password123`. Sign in as
`reader@demo.kiption.test` for a reader with a full library (progress,
bookmarks with notes, favorites, follows, messages, notifications),
`wrenfield@demo.kiption.test` for an author with reviews and stats,
`moderator@demo.kiption.test` or `admin@demo.kiption.test` for the
validation queue, reports, wrangling and analytics. `db:demo --force`
rebuilds only the demo rows; the test fixture is never touched. The
command runs only with `KIP_ENV=dev`, and even then refuses a database
with stories by real authors, so its known-password admin never reaches
a live site.

Maintenance mode: `touch app/maintenance.lock` enables it (effective on
the next request, no restart), `rm app/maintenance.lock` disables it. The
`KIP_MAINTENANCE=1` environment variable also enables it for deploy-time
use. `KIP_ENV=dev` bypasses the guard for the developer; note `php bin/kip
serve` runs in dev mode, so observe maintenance mode with a plain
`php -S` server instead.

For an inactive archive, turn on **Make the Archive Read-Only** in
`/settings` under Maintenance and Read-Only. Existing access rules still
apply. Registration closes, and only admins can post or edit content.

Members can still sign in and out, reset a password, and delete their
accounts. Readers can contact the owner, request a takedown, report content,
accept warnings, enter story passwords, and adjust display settings.
Kiption stops recording reading history, read counts, and message read
receipts for nonadmins. Scheduled chapters wait while the archive is read-only.
Review the queue before reopening. The next release job publishes overdue chapters.

## Guides

Five audience documents live in `docs/guides/`:

- [COMPARE.md](docs/guides/COMPARE.md): why Kiption, platform by
  platform, every claim mapped to shipped code.
- [SWITCHING.md](docs/guides/SWITCHING.md): bringing an existing archive
  from eFiction, AO3, Wattpad, FanFiction.net, or Substack, with an honest
  account of what transfers and what starts at zero.
- [AUTHORS.md](docs/guides/AUTHORS.md): account levels, the submission
  flow, scheduled releases, the markdown subset, coauthors, series,
  challenges, and exports.
- [MODERATORS.md](docs/guides/MODERATORS.md): the validation queue's
  four sections, what each approve/remove/reject does, reports, and the
  moderator/admin boundary.
- [READERS.md](docs/guides/READERS.md): themes, reader typography,
  bookmarks and lists, follows, kudos vs reviews, feeds, and the
  keyboard shortcuts.

Operators read this README; point members at the guides.

Skins (site-wide template overrides; `classic` and `manuscript` ship) are
documented in [SKINS.md](SKINS.md).

## Moved Stories

When a story or author moves to another site, the old addresses can redirect
there:

    php bin/kip move:add story <slug> <new-site-url> [--slug=<new-slug>]
    php bin/kip move:add author <profile-slug> <new-site-url> [--slug=<new-slug>]
    php bin/kip move:add path </local/path> <new-url>
    php bin/kip move:remove story|author|path <slug-or-path>
    php bin/kip move:list

Reads answer 301 and writes to the moved story answer 409. Nothing is deleted
or unpublished, so listings still show the story and members keep their
bookmarks and favorites. The sitemap, the static build and scheduled releases
skip it. Running `move:add` again changes the target, and both commands clear
the page caches.

## Static page cache

Anonymous guests are served pre-rendered HTML from `public/cache/` before PHP
boots. The layer fills itself on first visit; `php bin/kip pages:build`
pre-renders everything (run it after deploys and imports); `php bin/kip
pages:prune` wipes it plus the framework page cache (run it after editing
stories through the built-in admin panel, whose writes do not purge this
layer, and after template-only deploys). `php bin/kip
cache:clear` deletes the framework page cache alone (`app/cache.sqlite` and
its WAL sidecars): a page cached while public stays servable until its TTL
even after its route gains an auth gate, because the cache answers before
routing, so clear it on every deploy. `pages:prune` and `db:seed` already
wipe it; `cache:clear` is the scoped, deploy-time command.

Serving the layer without PHP at the webserver level is OPTIONAL and
subtle. The PHP fallback in `public/index.php` is the supported path and is
always correct on its own. The shipped `public/.htaccess` carries the
optional block commented out; enabling it is uncommenting five lines.

    # Apache 2.4, in .htaccess: GET, cookieless, queryless requests only.
    # All three conditions are load-bearing: dropping the cookie condition
    # traps consented readers on the cached age-gate page forever; dropping
    # the query condition breaks pagination; and during maintenance the
    # webserver serves cached pages without running PHP, so an outage
    # requires removing the cache directory (or disabling this rule).
    RewriteCond %{REQUEST_METHOD} ^GET$ [NC]
    RewriteCond %{QUERY_STRING} ^$
    RewriteCond %{HTTP_COOKIE} ^$
    RewriteCond %{DOCUMENT_ROOT}/cache%{REQUEST_URI}/index.html -f
    RewriteRule ^ cache%{REQUEST_URI}/index.html [L,E=KIP_STATIC_HIT:1]

Every response carries a Cache-Control decided at this layer's own
eligibility seam: a response the static cache would store (anonymous,
200, cookieless, queryless, whitelisted GET) leaves the origin with
`Cache-Control: public, no-cache` for browsers, which recheck the page
on every visit, and `public, max-age=14400` in `CDN-Cache-Control` and
`Cloudflare-CDN-Cache-Control` for a CDN. Every other response,
including every render while the static cache is disabled, carries
`Cache-Control: private, no-store`. A CDN in front of the origin can
therefore hold exactly what the file layer holds and nothing else;
webserver-served cache files get the same headers from the env-gated
`Header set` lines shipped in `public/.htaccess`.

Cloudflare sets cookies of its own, such as `cf_clearance` after a
security check. The app drops those before it reads the request, so
they never cost a visitor the cached page. Cloudflare Access cookies
stay, because they identify a person. The optional webserver block
above still counts every cookie and hands those visitors to PHP, which
serves the cached page.

nginx deliberately has NO snippet here: `try_files` cannot express the
cookie and query conditions, and the map- or internal-location workarounds
have not been validated on a real server. A tested webserver cookbook
(nginx included) is on the roadmap; until then, nginx users get the PHP
fallback, which is fully correct.

## Languages (interface packs)

Every interface string renders through a zero-dependency language-pack
layer: plain PHP arrays, no gettext and no intl extension. `app/lang/en.php`
is the base inventory, a flat `'dotted.key' => 'Text'` map with keys
namespaced per surface (`nav.*`, `auth.*`, `story.*`, `account.*`, and so
on). To translate the interface, author a pack such as `app/lang/es.php`
returning the same flat shape:

    <?php // app/lang/es.php
    return [
        'nav.login' => 'Iniciar sesion',
        'nav.browse' => 'Explorar',
    ];

A pack may override any subset of keys: it merges over English, and keys
the pack leaves out fall back to the English text. A key missing from both
renders the key itself, so a bad key is visible on the page, never fatal.
Placeholders interpolate `{param}` tokens, for example
`'story.chapter_of' => 'Chapter {n} of {m}'`.

Enable a language site-wide with `ui_lang` in `config.php` (a two-letter
code) or the `KIP_UI_LANG` environment variable. Packs under `app/lang/`
are discovered by filename (`{code}.php`); a third-party pack living
elsewhere registers itself with `App\Lang::addPackPath('xx',
'/path/to/xx.php')` from its own bootstrap, ahead of autodiscovery. Pack
files are code and run at load, so deploy only packs you trust (the same
trust level as `config.php`); a pack that fails to load degrades to
English with the failure recorded in the error log. Members may also pick
their own language and theme on the account page; see the next section.

## Per-member language, theme, and reader preferences

Members choose their own interface language and theme on the account page.
Both are stored in `user_prefs` (`lang`, empty string = follow the archive
default; `theme`, one of `paper`, `sepia`, or `night`) and both reach the
render through cookies, so no page pays an extra query for them. The fourth
theme choice, `auto`, is cookie-level only and never a stored value: saving
it clears the theme cookie and the row keeps `paper`, so the OS
`prefers-color-scheme` decides. Archives older than the reader redesign
stored `light`/`dark`; the cookie read maps them to `paper`/`night` once,
and migration 026 rebuilt the column with that mapping (SQLite cannot
alter a CHECK constraint in place).

The cookie-sync architecture. The database row is the source of truth and
the cross-device record; the `lang` and `theme` cookies are the runtime
cache. Three write points sync both sides at once: the login (one prefs
lookup on the auth write path sets the cookies from the stored row; write
paths sit outside the page query budget), the account preferences save,
and the reader's settings POST at `/reader/settings` (the Text sheet),
which also writes the row when the poster is logged in. Logout clears
both cookies along with the session.
The render path never queries prefs: `public/index.php` applies the `lang`
cookie before routing (validated as a two-letter code; a tampered or junk
cookie degrades to the archive default, never an error page), and the
layout resolves the theme as cookie, then OS preference. Pref and cookie
cannot drift, because every write point writes both, and a login on a new
device re-syncs from the row. Switching the language back to the empty
value clears the cookie on the save response, so the very next render is
back in the archive language, not stuck in the old pack until logout.

Anonymous renders stay byte-identical by construction: a cookieless
request reads neither cookie and never queries prefs, and the static
cache's cookieless rule already keeps cookied requests off cached pages.

Right-to-left packs. A pack declares itself right-to-left with the
reserved array key `'_dir' => 'rtl'`; the layout then emits `dir="rtl"`
beside `lang="{code}"`, and screen readers pick up both attributes. No
RTL pack ships with Kiption (no translation exists to ship; installing one
is an operator content decision), but the mechanism is complete: the
account page's language select lists `App\Lang::installed()` (the
`app/lang/{code}.php` files), and the save validates the posted code
against that list or the empty follow-the-default value, answering 422
for anything else.

The stylesheet guarantee. Every shipped stylesheet is direction-agnostic:
no `margin-left`/`margin-right`, `padding-left`/`padding-right`,
`border-left`/`border-right`, or `text-align: left`/`right` anywhere,
pinned by a test in `tests/PerUserTest.php`. The layout flips natively
under `dir="rtl"`: flexbox order reverses, auto margins mirror through
their logical spellings (`margin-inline-start` and friends), and
`text-align: center` is direction-neutral. One exception, also pinned:
the reader's progress bar fill anchors its sized background physically
(CSS has no logical `background-position`), so a `dir="rtl"` rule
re-anchors it and the fill grows from the reading edge either way. A
future stylesheet change that reintroduces a physical directional
property breaks the pin before it ships a half-mirrored page.

No Accept-Language sniffing, on purpose. The archive language is a config
decision and the member language is an explicit account choice; nothing
is auto-detected from the browser (a privacy and surprise stance).

Flags. `peruserlang` gates the language select, the login's lang-cookie
sync, and the save's lang column; `perusertheme` gates the theme radios,
the login's theme sync, the save's theme column, and the settings POST's
row write-through. Both store, never delete: with a flag off the stored
preference goes inert and returns on re-enable. One documented window:
the render-time cookie seam sits above the flags database (moving it
below would put the flags DB in front of the maintenance 503, a
framework-level page that must never open it), so it consults only the
config-shipped default. A runtime flag-off therefore stops new cookie
syncs immediately (logins and saves skip them) but a browser already
carrying the cookie keeps rendering that language or theme until its
next logout or login clears or re-syncs it. `/reader/settings` keeps
writing its cookies with `perusertheme` off: the cookie path is guest
core (a cookie-set, never stored state).

Responsive reader. The reading surfaces (story page, chapter reader,
whole work, recently updated) and the site shell are redesigned around a
390/834/1440px breakpoint set: a 56px header with a bottom-sheet menu on
phones, a floating control pill on tablets, and a 1200px shell on
desktop. Every control is a link, a form, or native CSS (`:target`
sheets, `:checked` tabs, a scroll-driven progress bar where the browser
supports it); `prefers-reduced-motion` disables the one animation.
Scripting is progressive enhancement, never a requirement: pages are
fully usable without it, and one hand-written vanilla layer
(`public/assets/app.js`, loaded with `defer`, no build step or
dependency) adds keyboard shortcuts (J/K chapters, F focus, T text,
Esc), live reading position in the reader header, infinite scroll for
chapters and listings, instant preference application, and the header
theme quick toggle. Every feature module loads only when its markup
marker is present, and every behavior has a no-script path (forms,
`:target` sheets, the pager, the Text sheet's Save). Fragment renders
of chapters always answer with `X-Robots-Tag: noindex` and
`Cache-Control: private, no-store`, apply the same gates as the chapter
page (age, restricted, validation), and never write reading progress,
since a fragment is often a prefetch. Progress records when the chapter
page opens, and for an appended chapter through `POST /reader/progress`
once it is the chapter on screen (members only, never backwards).

Discovery surfaces. `/browse/recent` carries the comp's chip rows:
the built-in completion/length filters plus category chips folded from
the listing's own query (one query total; a category chip narrows by a
bound EXISTS probe, and junk values render the empty state, never an
error). `/series` indexes every series with validated-story counts,
and `/browse/authors` remains the member directory; both are paged,
guest-cacheable, and purged with the content they count. The seeded
starter nav links Browse, Recent, Authors, Series, Library (operator-
managed afterwards via the nav admin). Printing any page drops the site and reader
chrome, including a sheet left open at print time.

Reader typography. The chapter reader's Text sheet saves six reading
preferences into one compact `reader` cookie: text size (16 to 24 px),
typeface (serif or sans), line spacing, paragraph style (indented or
spaced), column width, and reading mode (scroll or pages; pages mode
reflows the chapter into snapped columns with pure CSS). The cookie is
device-local by design: the per-user theme row covers theme, text
preferences never touch the database, and every value is whitelisted at
write time, so a junk cookie degrades to the defaults rather than
rewriting anything. Saving the all-default combination clears the cookie
instead of setting it: a visitor who never customizes keeps full
static-cache hits, because any cookie makes a request live. Cookieless
cached pages stay byte-stable for the same reason: the layout emits the
preferences as `data-*` attributes on `<html>` only when a non-default
cookie is present, and a cookieless render emits none. One deliberate
consequence: the `reader` cookie outlives logout (typography is a
device comfort setting, not an identity one), so a browser that ever
customized it keeps bypassing the static cache until the cookie is
cleared or reset to defaults. Every preference cookie (theme, reader,
lang, toc, age_ok) is minted through one builder that appends `Secure`
whenever the request arrived over HTTPS, matching the session cookie.

Bookmarks. Members bookmark the chapter they are reading from the
reader's control bar; `bookmarks` keys on (user, story, chapter), so
re-bookmark is an upsert, and each bookmark carries an optional note
(trimmed to 500 characters on the way in, escaped on the way out; the
note is scrubbed to valid UTF-8 so one garbage byte cannot null the
member's whole bookmarks blob). Deleting a chapter removes its
bookmarks in the same transaction, so rows never outlive their
chapter. Bookmarks
render in the reader's Contents sheet beside the chapter list, and both
the add and remove POSTs are token-checked for members.

Reading progress. Every member chapter read upserts
`reading_history.last_position`, the furthest-read chapter (the marker
never moves backwards; re-reading chapter 1 does not reset it). The
redesign surfaces that existing data instead of adding a table: the
story page shows a Continue reading block (chapter, percent, and minutes
left at 250 words per minute), marks the current row "You're here",
shades chapters already read, and `/browse/recent` cards carry a
Continue pill. The numbers join the page's single query as a LEFT JOIN
against the existing table; guests see none of this markup, and the
read beacon stays anonymous.

## SEO

Every page ships a unique title with the site name, a meta description
(stories use the summary unless `meta_description` is set), Open Graph and
Twitter tags, a self-canonical URL, and JSON-LD (`WebSite` on home, `Book`
on stories, `BreadcrumbList` on categories, `ItemList` on listings).
Profiles carry h-card and chapter reads carry h-entry microformats. Empty
category listings are `noindex` and never cached. Crawlers are kept off
faceted query-string permutations via `robots.txt`.

Site-wide maturity label: the `adult_rta` setting (config.php, or the
settings board's row) emits the RTA-5042 declaration
(`RTA-5042-1996-1400-1577-RTA`) as a `rating` meta on every page that does
not already set its own. It ships off: set the exact string
`RTA-5042-1996-1400-1577-RTA` only when your archive's adult share
justifies a site-wide label; an age-gated story's `rating: adult` meta
always wins over the site default, and one rating meta renders per page.

### Feeds

The site feed is Atom at `/feed` with an RSS2 alias at `/rss`, plus
per-author feeds at `/feed/author/{slug}` and per-category feeds at
`/feed/category/{slug}`; the profile and category pages carry their own
autodiscovery links alongside the layout-wide one. Each feed lists the
twenty most recently updated eligible stories in a single query. An
unknown, locked, or penname-less author 404s exactly like the profile
page would; a known author with no eligible stories still gets a valid
empty feed titled with the penname, and an empty category likewise
renders an empty feed. Restricted, unvalidated, and deleted stories
never appear. Full-text mode (`feeds_full_text => true` in `config.php`,
or `KIP_FEEDS_FULL_TEXT=1`) makes every entry carry its first validated
chapter, rendered from markdown into `<content type="html">`, instead of
the summary-only default. External-canonical stories (below) never
appear in any feed.

### Story syndication

The story form exposes two optional URL fields (Canonical URL and
Cross-posted from; both must start with `http://` or `https://`, are
capped at 200 characters, and only one may be set at a time), giving
each story one of three syndication states:

- Self (both empty, the default): the canonical URL points at this
  archive's own page.
- External original (`canonical_url` set): the story is a mirror whose
  original lives elsewhere. The local page points its canonical at the
  author's URL and deindexes itself (a `noindex` meta plus an
  `X-Robots-Tag` header, on the story page and every chapter read), and
  the story leaves the feeds and the sitemap, so the original can outrank
  the mirror.
- Cross-post (`crosspost_url` set): first published elsewhere, hosted
  here by arrangement. The canonical link is suppressed (Open Graph's
  `og:url` keeps the local URL) and readers see a "Cross-posted from the
  original" note whose outbound link carries `rel="nofollow"`.

### Sitemaps and robots.txt

`/sitemap.xml` cannot route through the convention router (dot-paths are
files, not routes), so the sitemap and `robots.txt` are generated real
files in `public/`, rebuilt at the end of every `php bin/kip pages:build`
(the eFiction import runs it too) and refreshed on demand with
`php bin/kip robots`. The index `sitemap.xml` lists one segment file per
non-empty group: `sitemap-stories-{n}.xml` (each story's view URL plus
every validated chapter read URL, split at 45,000 URLs per segment,
lastmod from the story's `updated_at`), and the authors, categories,
series, pages, and news segments. Inclusion gates mirror the static
cache builder: restricted, unvalidated, and deleted stories stay out,
pages with empty bodies stay out, and external-canonical stories stay
out. Sitemaps are batch artifacts and do not refresh on every write, so
run `pages:build` after bulk imports; search engines tolerate lastmod
staleness. The generated `robots.txt` keeps the hand-written file's
root-relative `Sitemap: /sitemap.xml` line for byte-compatibility; major
crawlers resolve it fine against the host root.

### AI crawler toggle

`ai_crawlers => false` in `config.php` (or `KIP_AI_CRAWLERS=0`) prepends
an RFC 9309 group to `robots.txt` that disallows the named AI crawlers:
GPTBot, CCBot, ClaudeBot, anthropic-ai, and Google-Extended. Apply it
with `php bin/kip robots` (which regenerates `robots.txt` alone and
prints the path it wrote) or let the next `pages:build` carry it. The
permissive output stays byte-identical to the classic file. Note that
robots.txt is a request, not a technical block: a crawler that ignores
it will still fetch.

### Content policy template

The AI toggle decides what your server allows. A public policy page
decides what your community expects. Create a custom page at `/page` and
paste this markdown as a starting point; the bracketed options are yours
to edit or delete.

```markdown
# [Archive name] content policy

## Stance on AI-generated content

[Choose and edit one:]

- **Prohibited.** Works generated in whole or in part by large-language
  models or other generative tools may not be posted. Authors are
  responsible for what they submit; a first violation removes the work,
  a second removes posting rights.
- **Permitted with labeling.** AI-assisted works are welcome but must be
  marked as such in the summary so readers can filter them.
- **Permitted.** We do not screen for generative tooling; the usual
  content rules still apply.

## Stance on AI crawlers

[Edit to match your `ai_crawlers` setting:]

- We [allow / disallow] AI training crawlers (GPTBot, CCBot, ClaudeBot,
  anthropic-ai, Google-Extended) via robots.txt. Using works hosted here
  to train generative models [is / is not] consented to by this archive.
  Authors who want a specific work excluded from any dataset should
  [contact the admins]; we honor takedown requests at [contact address].

## Stance on fundraiser and support links

Authors may set one support link on their profile and story pages (tip
platforms, project pages). [Choose and edit:]

- Any personal fundraising platform is fine.
- Only links funding the author's own creative work; charity drives and
  third-party fundraisers are not.
- Links to the author's own work only; no commercial advertising.

The archive hosts these links as a courtesy and does not endorse,
process, or guarantee any fundraiser. Report abuse to [contact address].
```

## Search and toplists

`/search` runs full-text search across story titles, summaries, and chapter
text, powered by SQLite FTS5 (porter stemming) whose sync triggers keep the
index current on every story and chapter write; the migration backfill indexes
existing content once. On builds whose SQLite lacks FTS5 (common on shared
hosting) the migration completes as a no-op and search automatically falls
back to an escaped LIKE query with the same gates and filters: category,
rating, completed only, and language, ranked by relevance (recency in the
fallback), paginated. Restricted works appear for members only; unvalidated
and deleted works never appear. The query is sanitized (tokens quoted, capped
at eight; `%` and `_` escaped in the fallback), and the surface renders
`noindex` plus an `X-Robots-Tag` header since query permutations are not
canonical content. The home page's `SearchAction` JSON-LD now has a resolving
target at `/search?q=`.

`/top` lists the archive leaders on one page: most favorited, most kudos,
most reviewed (root reviews only), top rated (three ratings minimum,
showing the average and count), and Trending over the last 7 days (see
Reading retention for its approximate-reads and staleness semantics). It
renders from a single query, fills the anonymous static cache like the
other whitelisted pages, and every engagement write (kudos, favorites,
reviews) purges it automatically.

## Accounts and writing

Registration supports four modes (`registration_mode` in `config.php`):
`open` (immediate), `verify` (email link, 24h; an expired link clears the
never-activated account), `approval` (an admin approves in the validation
queue), and `invite` (codes created in the admin panel, consumed once).
In `verify` mode a new member lands on a Check Your Email page (resend, or
change a mistyped address), and the emailed link shows one button that
confirms and signs them in. In a browser other than the one that signed up,
it first asks for a new password, so nobody keeps access to an account made
with an address that is not theirs. To send people
back to a page of your own after that, list it in `signup_destinations` in
`config.php` (`['series' => '/series/new']`) and link to
`/auth/register?to=series`. Only listed paths on your site are followed.
Pennames are 3-30 characters, lowercase. Chapter text and author notes are
markdown: *italic*, **bold**, `---` scene breaks, quotes, and https links;
raw HTML cannot be stored. Members post through the validation queue
(`validation_required`); `validated_author` and above publish directly.
Story and chapter edits are transactional and purge the affected static
pages. The queue at `/queue` (moderator and admin roles) approves or
removes pending stories, chapters, and member approvals.

## Engagement

Readers can leave kudos (once per story; guests keyed by IP), favorite
stories to a shelf, follow authors with per-follow notification modes
(site inbox, immediate email, digest), track reading progress with a
continue-reading list, and mark stories for later. Every engagement
event lands in the notification inbox at `/notifications`. Counts on
cached pages snapshot at fill time; per-reader state renders only on
the dynamic (cookie-carrying) path, so the static layer never serves
personal variants.

Coming from Substack: the audience is yours. Followers pick site
inbox, immediate email, or digest per author, and story, author, and
category feeds ship RSS (`/rss`, `/feed/author/{slug}`), so reach is
the archive's own member list rather than an algorithm's feed.

## Reviews and moderation

Members and guests review stories: markdown bodies with an optional
0-10 rating (clamped server side), guests supply a name and are
throttled to one review per story per day. Members can reply, and
replies thread one level under the root review with the story's author
marked. Members report stories and reviews; open reports land in the
moderation queue at `/queue` (moderator and admin roles) alongside the
validation work, where a moderator resolves or dismisses them. Authors
can mark a work restricted to registered readers: guests get a 404
before any content renders, so restricted pages never enter the static
cache and are skipped by `pages:build`. Stories carry a language tag
(filterable on `/browse`), an optional cover upload, and authors can
set a support link shown on their story pages. Members whose follows
are in digest mode (or who opted into favorite digests) receive one
batched email; run `php bin/kip digest:send` from cron (say, hourly)
to flush them. The app ships no scheduler of its own.

## Series, coauthors, and members

Authors assemble their works into series (`open`, `moderated`, or
`closed` membership): anyone's story joins an open series at once,
moderated series hold submissions as pending until the owner confirms,
and closed series accept additions from the owner only. Owners reorder
items with up/down swaps, and a story's author may pull their own work
out of any series. Story owners add coauthors by penname; coauthors
gain full authoring rights (story and chapter forms) and share the
byline, may leave at any time, and can be removed by the owner or an
admin. Reviews, kudos, and favorites notify the author and every
coauthor, each gated by that recipient's own notify preference.

Every member gets a public profile at `/user/view/{slug}` (bio in
markdown, avatar, support link, story and series counts) with stories
and favorites tabs, and a member directory at `/browse/authors` with
letter filters and a beta-reader filter. Account preferences cover the
bio and beta-reader flag, a default listing sort, the member's own
interface language and theme (see Per-member language, theme, and reader
preferences), a
table-of-contents first reading mode (a cookie, so the bare
`/story/read/{slug}` redirect costs zero queries), and notification
toggles for reviews, replies, and favorites. Members contact each other
through an
auth-gated form (CSRF, three messages per sender per hour); the
target's email address is never rendered, only mailed to.

## Challenges, scheduled releases, round robin, and gifts

### Challenges

Any member creates challenges at `/challenges`: a title (1-120
characters), a plain-text summary, and one of three membership modes,
`open`, `moderated`, or `closed`. The creator owns the challenge, and
the edit form manages the metadata plus a prompt list (add, remove,
reorder; a prompt is 1-500 characters of plain text, visible to
everyone). There is no claiming machinery: an author writes to any
prompt and joins the resulting story, the eFiction model.

Joining is story-side. The challenge page carries a join form for
members (open and moderated challenges) that takes a story slug; the
story's author or a coauthor submits it, and the challenge owner and
admins can add any story directly. Membership decides the outcome: an
open challenge confirms the story at once, a moderated challenge holds
it as pending until the owner confirms it on the same page, and a
closed challenge accepts joins from the owner and admins only. The
owner is notified of every pending submission, and the author is
notified when their story is confirmed. Pending and unvalidated
stories never show to guests; the owner and admins see pending items
flagged for confirmation. The story's author, the challenge owner, or
an admin can pull a story back out.

Challenge pages fill the anonymous static cache, and every challenge,
prompt, or item write purges both cached surfaces (the index and the
challenge's page). An itemless challenge renders `noindex` and never
caches. The `challenges` flag gates the whole module; see the flag
table.

### Scheduled releases

The chapter form carries an optional Publish-at field (a
`datetime-local` input). Leave it empty and nothing changes. Set it
and the chapter stores invisible: it stays out of the table of
contents, listings, feeds, and the sitemap until its moment, exactly
like a queued chapter, while the author still sees it on the edit
form. The input accepts `YYYY-MM-DDTHH:MM`, an optional seconds part,
and an optional UTC offset (`Z` or `+HH:MM`); every value is
normalized to UTC and stored in one canonical form, for example
`2027-03-01T09:00:00Z`, so release ordering compares exact instants.
Scheduling overrides direct-publish rights: even a validated author's
chapter waits when a date is set.

A date never replaces review. While chapters pass the moderation queue,
what a member without direct-publish rights schedules waits there, and
approving it before its time keeps the date: `release:due` publishes it
then. Changing the title, text or notes of an approved chapter before it
goes out sends it back to the queue.

Upgrading keeps a waiting schedule only where no writer who needs review
could have made it. The rest appear in the queue once, including a
moderator's own schedule on a member's story.

`php bin/kip release:due` releases every due chapter: it flips the
chapter live, clears the stored date, runs the same notification
fan-out as a queue approve (follower and favoriter inboxes plus the
immediate email), and purges the story's cached pages. It is
idempotent: a second run releases nothing. The app ships no scheduler
of its own, so run the arm from cron, every five minutes say:

    */5 * * * * cd /path/to/kiption && php bin/kip release:due

The `releases` flag gates the arm, never the input: with the flag
off, authors keep scheduling chapters, the arm prints `releases
feature is disabled` and exits 0, and nothing auto-releases.

### Round robin

The story form's Round-robin checkbox opens a story to the crowd:
while the `roundrobin` flag is on, any full member (approved,
verified, not locked) gains add-chapter access to that story, not just
the author, coauthors, and admins. The scope is add-only: contributors
write chapters, they do not gain the story edit form, metadata
changes, or coauthor management, and their chapters land in the
validation queue like any member chapter. Contributors reach the form
directly at `/chapter/new/{slug}`; the Add-chapter link on the story
form belongs to the owner surface. Turning the flag off closes the
expansion on the next request; chapters already contributed stay.

### Gifts

The story form's Gift-to field (120 characters, plain text) renders
one line under the byline: `A gift for {name}`. It is display
metadata only: no linking, no exchange machinery, no anonymous or
reveal states. Leave it empty and the line does not render.

## Private messages, author mute, and tag wrangling

### Private messages

Members write each other at `/messages` (the layout carries the link
beside Notifications). A conversation is a two-member thread: compose
at `/messages/new/{slug}`, read it at `/messages/view/{slug}`, and the
inbox folds each conversation into one row with the partner link, the
latest message as a preview, and an unread badge. Opening the thread
marks it read and clears the badge; the newest 200 messages render,
oldest first. Bodies are markdown at rest exactly like reviews, 1 to
5000 characters, and raw HTML cannot be stored. Every send drops one
`pm` notification in the recipient's inbox, `{actor} sent you a
message`, linking straight to the thread.

PMs are unthrottled on purpose: a rate limit taxes normal
back-and-forth conversation, and occasional first contact already has
the contact form (three per hour, mailed, never stored). Abuse rides
the existing moderation paths: the report queue covers stories and
reviews, the sender's account is lockable through the admin panel,
and the body pipeline blocks raw HTML by construction. Targets
resolve by profile slug; a self-send or an unknown slug 404s. The
`pms` flag gates the whole surface, inbox, threads, compose form, and
send POST alike: off answers 404 and the layout link hides.

### Author mute

The Mute button on profiles and directory rows adds an author to a
per-member mute list, managed under "Authors you mute" on the account
page. Muting is silent: the muted author receives no notification and
no indicator, ever. The list is private to the muter and unlimited,
and the toggle is idempotent.

Mute is a curation filter on listings, nothing more. It affects:

- `/browse` listings (recent, category, language) for the muter only
- `/search` results for the muter only
- the story lists inside challenge and series pages, same rule

It never affects:

- direct URLs: a story or author profile the muter visits explicitly
  always renders, and profile tabs stay intact
- the Atom and RSS feeds, the toplists hub, and the home featured
  list, which are anonymous surfaces
- exports and downloads: a downloaded work is a direct access
- the member directory: it lists authors, not stories, and it is
  where the mute button rides

Anonymous renders are byte-identical whether or not mute rows exist:
the filter clause is viewer-conditional by construction, so the
static cache and every cookieless path never filter and never
personalize. The `mute` flag gates the buttons and the filtering
together: with the flag off the toggle POSTs 404, the profile and
directory buttons and the account block hide, and listings stop
filtering for everyone, planted mute rows included.

### Tag wrangling

Tags are taxonomy. The story form carries tag checkboxes grouped by
type, and the story page renders the selected tags as inert badges
(`genre: Fantasy`), each name resolved through its canonical tag.
Authors pick from existing tags; creating and reshaping tags is the
wrangler's job, not the author's.

`/wrangling` (admins only, moderators get 403) lists every tag with
its type and live story count and groups synonyms under their
canonicals. Merging is a two-step form: pick the synonym, then the
canonical (the select offers same-type, unretired tags only). One
transaction runs the quadruple:

1. Every `story_tags` row carrying the synonym is re-pointed to the
   canonical with `INSERT OR IGNORE`, so a story already carrying the
   canonical loses nothing.
2. The synonym's own rows are deleted.
3. The synonym is retired: `canonical_id` is set, the tag itself is
   never deleted, so imports and stored references still resolve.
4. Any tag whose canonical was the synonym follows it to the new
   canonical (the chain move).

Merges are idempotent: running one again lands clean. Three guards
reject a merge before the transaction opens: a self-merge, a
cross-type merge, and a merge into an already-retired canonical each
answer 422. Story-form writes normalize synonym ids to their
canonicals, and retired tags drop out of the story-form checkboxes
and the canonical selects.

Unmerge clears the retirement only. The tag becomes a selectable
canonical again, but `story_tags` rows already moved to the canonical
stay moved: a story tagged only with the synonym ended up tagged with
the canonical, which is what a merge is for. Unmerge is for mistakes
caught early, not a time machine.

A merge or unmerge purges the static page cache (a merged tag can sit
on any story page, so the purge drops every cached file and the next
anonymous visit re-caches lazily). The `wrangling` flag gates the
surface, index, merge form, and both POSTs: off answers 404.

## Reading retention

The read beacon. Every chapter page, including statically cached copies,
embeds a 1x1 image at `/beacon/read/{story}/{chapter}`. Loading the page
counts one read into `page_stats`, a day-keyed aggregate table (a row per
chapter plus a story-level rollup). Reads are approximate and labeled as
such: no bot filtering, and nothing about the reader is ever recorded,
no account, no IP, no referrer. Restricted stories count too; the counts
surface only on the author's own dashboard, which the author already
gates. `php bin/kip logs:prune --days=N` prunes old `page_stats` days
alongside the request log.

Trending. `/top` carries a fifth section, Trending (last 7 days): reads
plus kudos inside the window, top ten. It is batch-stale like the
sitemaps: beacon hits never refresh it, while kudos, favorite, and
review writes do (they already purge the hub), and so does
`php bin/kip pages:build`. The section renders its own staleness note.

Author stats. `/stats` (members only) lists your own stories with total
reads, 30-day reads, kudos, and favorites. The scope is everything you
author or coauthor that is not deleted, so your restricted and pending
works appear here even though public surfaces hide them. All counts come
from the rollup rows, aggregate only; there is no per-reader data to
show because none is collected.

Whole-work reading and printing. `/story/whole/{slug}` renders every
validated chapter on one page behind the same gates as a chapter read
(the age cookie for adult works, a login for restricted ones). It is
noindex (chapters are the canonical units), never enters the static
cache (whole works are large), and records no reading progress. The page
doubles as the print view: a print-only stylesheet hides the site chrome
and breaks the page after the table of contents, so printing is simply
the browser print command, no JavaScript anywhere.

Downloads. Every story page offers three exports behind the identical
gates: a standalone HTML document that renders offline (its single
outbound link is the "exported from" attribution), the same document
served under Word headers as a .doc file, and an EPUB assembled
by a pure-PHP zip writer, no zip extension or third-party tool needed,
with `mimetype` stored first per the EPUB rule, the cover image when one
exists, and chapter prose rendered through the same markdown pipeline.
Exports are rate-unlimited; a download is a read with the same gates.

Reading lists. Members curate lists at `/lists`: create, edit, add any
validated story by slug, reorder, remove. Lists are private by default;
only ticking the public box makes the list page (`/lists/view/{slug}`)
visible to guests and anonymously cacheable. A listed restricted story
renders for the owner and members but never for guests on a public
list, and flipping a listed story restricted or deleting it purges every
public list containing it, so no stale guest copy survives.
A list can also hold whole series, added by their address.

Subscriptions. A member can subscribe to a single work or series without
following its author. `/subscriptions` lists them with a per-row alert
mode (site inbox, immediate email, digest) and an unsubscribe button.
New chapters notify work and series subscribers, and a work joining a
series notifies that series' subscribers. Subscriptions are private: no
public page counts or names them. Members can also add a note to a
favorite; it shows beside the work on their public profile.

## Operating the archive

The built-in panel at `/admin` edits database tables generically. It is a
power tool: it knows nothing about the app's invariants, so some rows are
dangerous to touch raw. Kiption ships targeted surfaces for exactly those
rows; use them first and the panel for everything else.

Member roles are the clearest case. The `users` table carries a `role`
string and an `is_admin` flag that must always agree (`role = 'admin'`
exactly when the flag is 1); every permission check leans on that
agreement, and editing either column raw in the panel can desync them.
`/adminmembers` (admin only) lists members in a searchable, paged table
with a role selector, writes through the one code path that keeps the
pair consistent, and rejects unknown roles with a 422 instead of a
crash. Moderators get no access: only admins change roles, so a
moderator can never mint an admin.

Profile fields (`/profilefields`, admin only) add extra details to member
profiles: a line of text, a web link, or a yes/no. Members fill them in on
their settings page. A field set by staff only is left off that page; an
admin sets it from the member's row menu in `/adminmembers`, and web links
saved that way carry no `nofollow`. A link a member typed before the field
became staff only keeps it until an admin saves that member's fields; a
ticked yes/no keeps showing, so check the existing answers. Server scripts
can set one value with `App\ProfileFields::set($userId, $fieldId, $value)`,
then run `php bin/kip cache:clear`. That clears the local cache only: a site
behind a CDN must purge the CDN too.

Story tools live at `/adminstories` (admin only): reassigning a story to
another author by penname (the move also cleans up both authors'
coauthor rows and purges every cached page it touches) and toggling the
featured flag that puts the story in the home page's Featured list.

News and pages: admins post and edit news at `/news` (markdown bodies;
members comment, throttled to one comment per member per item per hour)
and custom pages at `/page`, served at `/page/view/{slug}` with markdown
bodies. Nav links (`/nav`, admin only) are the menu entries that point
at pages or any other internal path; every write rebuilds a small JSON
artifact the layout reads, so no page pays a database query to render
the menu.

Mail: the transactional mails (verification, password reset, coauthor
invites, member contact, story updates, digests) render from editable
templates, and names you have not edited fall back to the built-in
literals, so mail works before you touch anything. Batch announcements
go through the CLI: `php bin/kip mail:users "Subject" "Body" --dry-run`
prints the eligible member count and the first five addresses (eligible
means approved, verified, unlocked, and carrying a penname); `--commit`
sends, and `--template=<name>` uses a saved template instead of the
literal pair.

Images (`/images`, admin only): upload PNG, JPG, WEBP, or GIF up to
2 MiB into the shared uploads directory, browse the library with sizes
and totals, and delete what nothing references; a file still used as an
avatar or cover refuses deletion with a 409.

Backups: `php bin/kip backup` snapshots every SQLite database online
(VACUUM INTO, safe while the archive serves traffic) into a dated zip
in `app/backups/` holding `data.sqlite`, `logs.sqlite`, and
`cache.sqlite`; restoring is unzipping the files back into place. Each
run prunes archives older than `backups.keep_days` (14 by default), so
it is safe in cron, and the `KIP_BACKUP_DIR` environment variable
redirects the archive directory. The archive name carries millisecond
resolution, so back-to-back runs never overwrite each other.

Rate limiting. Every non-GET request passes a fixed-window limiter keyed
on the first URL segment and the caller IP, counted in `rate_limits`
(migration 025; expired windows prune on the same index they seek). The
shipped `config.php` values: `auth` and `report` at 10 per minute,
`messages`, `account`, `user` contact and `challenges` at 20, `images`
at 10 (per-request upload cost), the moderation surfaces (`wrangling`,
`adminstories`, `notifications`) at 60 so bulk work never trips, and
every other writable segment (news comments included; the news surface
POSTs to `/news/comment/{id}`, so its bucket key is `news`) at 30. The
limit's 429 response carries `Retry-After` with the seconds left in the
window. GET renders are never counted, so the static cache and the
one-query page budget are untouched. Every POST-bearing first segment
has a bucket; a test drives `/auth/attempt` past the shipped map, so
deleting or misspelling an entry fails the suite rather than silently
disabling its limit.

### Footer copyright and legal links

The footer can carry one legal line after the secondary destinations: a
copyright holder plus a short list of legal links. Both are absent until
configured (the shipped `config.php` sets neither, so a fresh install
renders no legal line), the line is identical for every visitor, and the
year in it is the render date, so a cached page carries its build year
until the next build or purge. Three keys in `config.php`:

- `footer_copyright`: the holder, rendered as `© <year> <holder>`
  (plain text when no URL is set).
- `footer_copyright_url`: the holder's link target.
- `footer_links`: a list of `['label' => ..., 'url' => ...]` pairs,
  rendered in order before the copyright.

URLs link only when they are `https://` or site-relative (`/page/...`);
anything else (`javascript:`, `http:`, `//host`) renders as plain text,
never an anchor. Environment overrides: `KIP_FOOTER_COPYRIGHT`,
`KIP_FOOTER_COPYRIGHT_URL`, and `KIP_FOOTER_LINKS` (a JSON array of
`{"label":...,"url":...}` pairs; invalid JSON reads as no links). The
flagship values, as an example:

```php
'footer_copyright' => 'Hyperion360 Inc',
'footer_copyright_url' => 'https://hyperion360.com/',
'footer_links' => [
    ['label' => 'Terms', 'url' => '/page/view/terms'],
    ['label' => 'Privacy', 'url' => '/page/view/privacy'],
    ['label' => 'Content policy', 'url' => '/page/view/content-policy'],
    ['label' => 'Copyright and DMCA', 'url' => '/dmca'],
],
```

## Feature flags

Every discretionary surface is admin-togglable at `/features` (admins only;
moderators get 403). Defaults ship in `config.php` under `features` (all
on); the `feature_flags` table is the runtime surface, and the board writes
one row per flip, effective on the next request with no restart. Database
rows override the config defaults.

A disabled surface answers with the same 404 the router would return, at
the route and before any data work, and its cross-page links stop
rendering, so nothing dangles. Flags gate surfaces only, never security:
validated, deleted, restricted, and age gates run regardless of flag
state. Every toggle purges the whole static layer plus the framework page
cache and refreshes `sitemap.xml` on the spot, so no cached page outlives a
link it embeds, and the news sitemap segment drops out of the index the
moment news goes off.

| Flag | Gates | Off behavior |
|---|---|---|
| news | `/news`, item views, the post and edit forms, commenting | 404; the operator Post-news link hides |
| comments | comments on news items only | comment POST 404; the member form hides; existing comments and counts stay |
| contact | `/user/contact/{slug}` (GET and POST) | 404; the profile Contact link hides |
| stats | `/stats` | 404; the account Stats link hides |
| lists | `/lists`, public list views, all list write operations | 404; the story page Reading-lists link hides |
| search | `/search` | 404; the home page SearchAction JSON-LD suppresses |
| toplists | `/top` | 404 |
| exports | `/story/download/{slug}/{fmt}` and `/story/whole/{slug}` | 404; the story page Download and Whole-work links hide |
| feeds | `/feed`, `/rss`, `/feed/author/{slug}`, `/feed/category/{slug}` | 404; the layout autodiscovery link and the profile and category feed links hide |
| directory | `/browse/authors` and its letter pages | 404; profiles stay reachable (they are core) |
| digest | the `php bin/kip digest:send` job | prints `digest feature is disabled` and exits 0; immediate story-update emails are unaffected |
| analytics | `/analytics` | 404 |
| challenges | `/challenges`, challenge views, and all challenge write operations | 404 |
| releases | the `php bin/kip release:due` job | prints `releases feature is disabled` and exits 0; scheduling a chapter still stores, it just never auto-releases |
| roundrobin | the any-member chapter gate on round-robin stories | chapters on round-robin stories stay limited to the author, coauthors, and admins |
| pms | `/messages`, thread views, the compose form, and the send POST | 404 |
| mute | `/mute/add/{slug}` and `/mute/remove/{slug}` | 404; the profile and directory mute buttons and the account block hide, and listings stop filtering for everyone |
| wrangling | `/wrangling`, the merge form, and the merge and unmerge POSTs | 404 |
| peruserlang | the language select on the account page, the login's lang-cookie sync, and the save's lang column | the field hides and the stored preference goes inert; new logins stop syncing the lang cookie, and a browser already carrying it keeps it until the next logout or login (the documented window in Per-member language, theme, and reader preferences) |
| perusertheme | the theme radios on the account page, the login's theme sync, the save's theme column, and the settings POST's row write-through | the fields hide and the stored preference goes inert; `/reader/settings` keeps writing its cookies (guest core) and the cookie, then the OS, governs as before |

The two flags compose: `comments` is a sub-flag of `news`. News on with
comments off renders items with their existing comments and counts but no
member form, and the comment POST 404s; news off takes the whole surface,
commenting included, with it.

Never flaggable, by design. A flag is for discretionary surfaces, and
these are not discretionary:

- Reading (story and chapter pages), auth, account, profiles, series, and
  engagement (kudos, favorites, follows, reviews): core archive function.
  An archive that could turn reading off would just be in maintenance
  mode, which already exists.
- The validation queue, reports, and moderation: turning oversight off is
  not a feature.
- The read beacon: data collection, not a surface. The `stats` and
  `analytics` flags gate the views; the beacon keeps counting either way.
- Custom pages, images, and member notifications: content and core
  plumbing that other surfaces embed.
- Maintenance mode, `/features` itself, and the admin panel: the operator
  levers. Flagging them off would lock the operator out mid-operation.
- SEO furniture (sitemaps, robots.txt, canonicals) stays always-on.

Data collection stance: flags gate surfaces, never collection. The beacon
counts reads into `page_stats` regardless of any flag state, the table
stays aggregate-only (day-keyed counts, no identities), and it is pruned
with `php bin/kip logs:prune`. Turning `stats` or `analytics` off hides
the dashboards, not the counting.

Operator notes:

- To toggle flags while maintenance mode is on, put `'/features/'` in
  `maintenance_allow` in `config.php`; otherwise the maintenance 503
  intercepts the board itself.
- `php bin/kip mail:users` is flag-agnostic by design: batch announcements
  are an operator channel, and recipient eligibility (approved, verified,
  unlocked, carrying a penname) never depended on a feature flag.
- Nav menu links (`/nav`) are flag-agnostic too: the menu is curated by
  hand, so after disabling a surface, remove or repoint its menu entry
  yourself. A stale entry leads to the honest 404, nothing worse.

## Site analytics

`/analytics` (admins only) is the whole-archive companion to the author's
own `/stats` page. It reads only already-collected aggregates: reads,
kudos, favorites, and new members by day over the last 30 days, the top
ten stories by 30-day reads plus kudos (behind the same gates as public
listings), and totals: stories, validated chapters, members, reviews,
kudos, favorites, and all-time reads. Nothing new is collected, nothing
member-identifying is shown, and the page is noindex and never cached.

Reads carry the same approximate stance everywhere (see Reading
retention): no bot filtering, aggregate day-keyed counts only, labeled as
approximate on the dashboard. Kudos, favorites, and membership counts are
exact.

The author companion `/stats` (members only, covered under Reading
retention) shows each member their own works, including restricted and
pending ones the public surfaces hide. Both pages read the same rollup
rows; there is no per-reader data to show because none is collected.

## Migrating from eFiction

Old host first: if your host cannot run the exporter (it needs PHP 8.0+)
or the archive sits on hosting you are leaving anyway, do not modernize
the host — [Kiption Cloud](https://cloud.kiption.com) hosts the archive
and yearly plans include the eFiction migration (a database dump plus
your story files is all it needs). Individual writers who just
want a home for their fic can post free at
[kiption.com](https://kiption.com).

Every importable eFiction version keeps every member's password:

| Source version | Import path | Password outcome |
|---|---|---|
| 3.5.0 – 3.5.6 (MD5) | direct export → import | carried as `legacy_md5`, upgraded at first login |
| 3.5.7 and the maintained fork's upgrader output (bcrypt or mixed rows) | direct | carried as `legacy_bcrypt`, upgraded at first login |
| 3.0 – 3.4.x (older column sets) | direct; the manifest's `schema_gaps` lists the optional fields the source lacked | carried as `legacy_md5` |
| 1.1, 2.0.x | upgrade chain first: the fork's `install/upgrade11.php` (from 1.1) or `install/upgrade20.php` (from 2.0.x) — [github.com/Hyperion360/efiction](https://github.com/Hyperion360/efiction) — then direct. The chain step runs upstream's own upgraders and is documented there; the post-chain import shape is the 3.5.x row this suite pins | carried as `legacy_md5` |
| e107-eFiction line, 3.5.8 and 3.5.9 | direct; pinned by a round-trip test against that line's real deltas (the `varbinary(16)` INET6 log_ip; passwords are MD5 there) | carried as `legacy_md5` |
| Ami Sapphire's efiction3-mod line | direct; derives from the e107 3.5.9 schema (same pinned round-trip) with `varchar(255)` passwords: her installer writes bcrypt, upgraded sites carry mixed rows, and the bcrypt/mixed tests pin both shapes | carried, upgraded at first login |
| SourceForge-era 3.5.2 and earlier 3.5.x downloads | direct; the installer ALTERs nothing the importer reads (pinned by round-trip) | carried as `legacy_md5` |
| any future official release (3.5.8+) | direct — no upper gate; unknown extra columns ride through untouched | carried (bcrypt or argon) |
| 4.x / 5.x rewrites | not supported — never-stable lines with no upgrade path to 3.x; the exporter refuses with this runbook | — |

The export manifest records the source version and a password-format
census (md5 / bcrypt / other) for your records; neither the importer nor
anything security-relevant branches on them. Hash formats the mapper does
not recognize are counted in the import report and imported as
reset-required — surfaced, never guessed at.

Moving an archive off a live eFiction install is a two-stage
runbook: export a bundle from the old install, then import it here.
Steps 1-3 run on the old install, steps 4-7 on the new one.

Not ready to move? [Hyperion360/efiction](https://github.com/Hyperion360/efiction)
is a maintained PHP 8.3 compatibility fork of eFiction 3.5.5 (GPL, provenance
verified against upstream) that keeps existing archives running while you
decide. The importer below is the same team's migration path off it.

1. On the new archive, run `php bin/kip import:token`. It prints a
   one-time token plus the exact one-line contents for a file named
   `export-token.php`.
2. Upload `resources/efiction-export.php` from this repository to the
   old install's webroot (it needs PHP 8.0+ with the zlib and phar
   extensions), and create `export-token.php` beside it containing the
   printed line.
3. Open `efiction-export.php` in the browser and paste the token. Put
   the old archive in maintenance mode (Admin > Settings) first so the
   snapshot is consistent, or tick the force box to accept the risk,
   then run the export and download `kiption-export.tar.gz`.

Treat the downloaded bundle as a password file: it contains member
email addresses and legacy password hashes. When you are done, use the
exporter page's self-delete button (or delete by hand) to remove both
`efiction-export.php` and `export-token.php` from the old webroot.

4. On the new archive (after `php bin/kip migrate`), dry-run the
   import and save the report it prints:
   `php bin/kip import:efiction kiption-export.tar.gz --dry-run`.
   Nothing is written; the counts are real. Read it end to end:
   per-table counts, rejects with reasons, dropped features, missing
   chapter files, and extracted author responses. Chapters
   whose files are missing from the bundle reject by default; pass
   `--allow-missing-text` to import visible placeholder chapters
   instead. Then read the fidelity lines and decide with the archive's
   owner: `warning acknowledgment gates not migrated: N` counts legacy
   ratings whose warning bits asked for plain acknowledgment, a gate
   Kiption does not have (inspect each rating's bits 0..7 with the owner
   so nothing arrives more public than it lived); confirm member-only
   stories are hidden from guests (a bit-4 story answers 404 logged out
   and reads fine logged in); and require `cutover blockers: 0` before
   you change public links, unless the owner records an explicit
   exception for each visible restricted link.
5. If the report counts substituted characters (the samples section
   lists the affected text), the charset heuristic guessed wrong: pass
   `--encoding=latin1` (or `--encoding=utf8`) and repeat the dry run
   until the substituted-chars count reads zero and the samples read
   clean. Both dry-runs and commits under the same options are one
   family; the importer refuses to mix families.
6. Commit: `php bin/kip import:efiction kiption-export.tar.gz
   --commit`. A `pre-import-*.sqlite` snapshot of the database is
   written next to the bundle before anything else happens, then the
   whole import lands in one transaction. The command prints the
   report again plus a verification section (per-table manifest
   versus imported counts, and wordcount drift), writes the legacy
   301 map, and runs pages:build so the static cache comes up warm.
   An interrupted or partially failed commit can simply be re-run:
   already-imported rows are recognized and skipped. Repairing a live
   site: put maintenance mode on first (`touch app/maintenance.lock`)
   and keep it on through the commit and the cache rebuild, so no guest
   reads a cached page the import is about to restrict. On a scratch or
   offline copy, no maintenance window is needed.
7. Cutover checklist: spot-check story, profile, and series pages
   against the old archive (titles, chapter text, author notes,
   reviews); log in once with an old eFiction password (it works, is
   immediately rehashed the modern way, clears the legacy hash, and
   the member gets a short heads-up email); test old URL samples such
   as `viewstory.php?sid=<a real id>`, `viewuser.php?uid=`,
   `viewseries.php?seriesid=`, `browse.php?catid=`,
   `browse.php?id=<id>&type=categories`, `reviews.php?type=ST&item=<id>`,
   and `viewpage.php?page=<name>`, each as a logged-out GET, and confirm
   the 301; then commit the import, walk a few pages as a guest and as a
   member, and confirm restricted stories 404 for the guest and read for
   the member. Swap DNS or the docroot to the new install; decommission
   the old install once you are confident, and delete the bundle (it is
   a password file for as long as it exists). Keep the bundle in private
   storage until that final delete: custom profile fields beyond bio and
   series challenge values are counted in the report, never migrated,
   and their only surviving copy is the bundle itself.

Rollback: keep maintenance mode on, copy the `pre-import-*.sqlite`
snapshot over the database file, run `php bin/kip pages:prune` and
`php bin/kip pages:build`, then verify guest denial (open a formerly
public page logged out and confirm it serves the restored data) before
lifting maintenance (`rm app/maintenance.lock`). A failed import command
is not a rollback: a nonzero exit says the run stopped, not that the
database and cache came out clean. Leave the maintenance marker up until
either the snapshot restore or a cache purge and rebuild has finished
and the guest check passes.

What lands where: authors become members with pennames, bios, and
notification preferences (validated authors keep direct publishing;
legacy read counts import as page-stats baselines); categories,
classes (as tags), characters, and ratings import as taxonomy;
stories, chapters, series and their items, coauthors, reviews (with
author response blocks split out), favorites, news, the old
moderation log, and custom pages all import. Chapter and note HTML is
converted to the markdown subset and word counts are recomputed.

Rating semantics: eFiction packs each rating's warning bits into one
`ratingwarning` number (bit 1 acknowledgment request, bit 2 age
consent, bit 4 members only). The import reads the bits independently.
Bit 2 becomes the age gate (`ratings.is_adult`), so a bit-2 story asks
for the age confirmation; the warning text stays display content and
never turns a rating into an adult one by itself. Bit 4 becomes
`stories.is_restricted`, so every story carrying that rating arrives
members-only: 404 for guests on every surface (page, read, browse,
search, feed, sitemap, epub download, static cache), readable for
members. Bit 1 has no Kiption equivalent and is never promoted to a
gate; the report counts it (`warning acknowledgment gates not
migrated: N`) so the owner can decide what to do about those ratings.
Anything but a single digit 0..7 in `ratingwarning` rejects the bundle
before commit. Re-imports repair only upward: a bit-2 rating can raise
`is_adult` that an operator cleared, never lower one an operator set;
a conflicting operator edit is reported, not overwritten.

Custom pages (eFiction custpages) land as markdown pages and their
menu links as nav links, with the nav rebuilt on commit; re-running
the import never duplicates either. A menu link flagged members-only
or mods-only (`link_access` 1 or 2) imports hidden: it stays off the
public nav while its page remains public, exactly as in eFiction,
whose `link_access` never guarded the direct page URL either. A
restricted link whose label and URL an existing visible nav row
already occupies is left alone (the importer has no provenance over a
row it did not write) and reported as a `cutover blocker` with the
row's id and local URL; hide or remove the row, rebuild the nav, and
re-run the import until the report reads `cutover blockers: 0`, or
record an explicit owner exception for that link. Dropped features are
counted in the report rather than silently lost: custom profile
fields beyond bio, news author name strings, series challenges, and
the old install's mail texts (Kiption ships its own editable template
set instead); the report names fields and counts values but never
prints the stored values.

Legacy URL redirects (301, GET requests only) cover
`viewstory.php?sid=`, `viewuser.php?uid=`, `viewseries.php?seriesid=`,
`browse.php?catid=`, `browse.php?id=<id>&type=categories` (either
parameter order), `reviews.php?type=ST&item=` (also `type=SE` for
series), and `viewpage.php?page=<name>` for imported custpages.
Unmapped, POST, array-parameter, and deleted-target URLs fall through
to the app's honest 404; a redirect is only ever issued to a mapped
local target, never to a string from the request.

Hosting: the import runs anywhere Kiption itself runs, which per
INSTALL.md means PHP 8.3+ with `pdo_sqlite`, Composer and git for the
install, writable storage for the database, uploads, and cache, and a
web server (Apache or nginx with PHP-FPM) that routes to `index.php`.
A small VPS is the documented shape; the documentation does not claim
managed hosts without those requirements. If you would rather run
none of it, Kiption Cloud performs the eFiction migration on paid
tiers.

Admin roles: the importer upgrades members listed in the old
install's admins setting, which the exporter only began including
when the `admins` manifest key was added. Bundles exported by older
copies of `efiction-export.php` import zero admins (the report line
`admins upgraded from the manifest CSV: 0` says so); promote a member
through the built-in admin panel afterwards, or create a fresh
administrator with `php bin/kip user:create <email> [password]
--admin`.

### Migrating from an EPUB library

AO3 downloads, FanFicFare output, or any EPUB you own:

    php bin/kip import:epub ~/Downloads/ao3-exports/ --commit --author='Demo Author'

One story per file, chapters in spine order, summary and cover from the
EPUB's own metadata, each file imported once (re-runs skip by content
hash). Preview everything with `--dry-run`. Add `--unvalidated` to hold
each imported story and its chapters out of public view until a
moderator approves them.

## Migrating from OTW Archive

Use this importer if you run a site on the OTW Archive software and have
read access to its MySQL database. It cannot import an AO3 download.
We tested it with sample records in the published database schema. We
haven't tested it on a live archive yet.

1. Pause changes on the old site. Run the exporter from a private directory
   on a machine with PHP, PDO MySQL, Phar, and zlib. Set `OTW_DB_PASSWORD`
   in the environment. Add `--peppered` if your site uses a Devise pepper.

   ```sh
   php resources/otwarchive-export.php \
     --dsn='mysql:host=127.0.0.1;dbname=otwarchive_production' \
     --user=readonly --out=./export
   ```

2. Move `export/otwarchive-export.tar.gz` privately to the Kiption server.
   Keep the bundle and database snapshots outside the web root. They
   contain member emails and may contain password hashes.
3. Start with a blank, migrated Kiption database. Run
   `php bin/kip import:otwarchive otwarchive-export.tar.gz --dry-run`.
   Compare the source, exported, and imported counts. Check for duplicate
   emails. Kiption assigns those works to the existing account.
4. Run the same command with `--commit` in place of `--dry-run`. Kiption
   saves a database snapshot beside the bundle first. You can rerun the
   same bundle without duplicating records. Restore the original database
   before switching to another bundle.

Check a few works as a guest and as a member before reopening the site.
Old work and chapter links lead to the story page. Old profile, pseud,
and series links also redirect while their targets are public.

Kiption keeps each account's pseuds and the name every work was posted
under, approved coauthors, chapters,
tags, warnings, series order, comments, kudos, bookmarks, gifts,
collections, subscriptions to members, and news. Replies nest one level
deep.

Public bookmarks become favorites, and the ones marked Rec also become
recommendations with their notes. Other public bookmark notes stay
behind. Each member's private bookmarks of
works, with their notes, go to a private reading list. A collection
becomes a closed challenge holding its approved works, and gift
recipients show on the story. Icons, skins, gift exchange sign-ups,
work and series subscriptions, and private series bookmarks stay behind.
Run the export script from this release, so the bundle carries pseuds.

Anonymous works belong to a locked account. Their creators cannot edit
them here. Unrevealed works become drafts. Restricted works remain
members-only. Banned and suspended accounts stay locked.

Fandoms and tags used only on an unrevealed or hidden work can appear in
the browse filters with a count of zero. Its fandoms and characters also
appear in the character picker on the story form. None of them link to
the work. If a gift exchange must keep them secret, reveal it before you
export.

Standard Devise bcrypt passwords carry over. Members with older hashes
may need a password reset. Everyone needs a reset if the site used a
pepper. Delete the transfer files once you finish checking the import.

## Migrating from Fictioneer

Fictioneer is a WordPress theme, so the export path is WordPress's own:
in the old site's admin, run Tools > Export, choose All content, and
download the WXR file. All content is what carries the four Fictioneer
post types, their metadata, the fandom/genre/character/warning terms,
and the comments; a posts-only export loses the archive. The file can
stay gzipped (`export.wordpress.2026-10-21.xml.gz` works as-is).

1. On the new archive (after `php bin/kip migrate`), dry-run it:
   `php bin/kip import:fictioneer export.wordpress.2026-10-21.xml --dry-run`.
   Nothing is written; the report is real. Read it end to end: per-type
   counts, rejects with reasons, dropped features, and the era notes.
2. Accounts: the export's author block carries each author's login,
   email, and display name, so accounts arrive with real addresses and
   pennames. What it never carries is password material (WordPress
   stores account passwords in a form nobody can carry over), so every
   imported account is locked until the author uses password reset. An
   author with no usable email in the export gets a
   `{login}@wxr-import.invalid` placeholder, counted in the report; fix
   those under the admin roster before sending resets. Post passwords
   are different: a password-protected story or chapter keeps its
   original password and its readers keep their access (an expired
   password imports open, as it lived on the source).
3. Collections import as public reading lists owned by one existing
   member. If the run stops to ask for an owner, re-run with
   `--owner=<penname>` (a numeric `--owner=<id>` names the member by
   id).
4. Expect counted drops, all listed in the report: private, deleted,
   and unapproved comments (none were public on the source), co-author
   ids whose author record is missing from the export, story custom
   pages and per-story fields without a home (support links,
   changelogs, epub prefaces and afterwords), and http links upgraded
   to https. Unknown WordPress shortcodes stay literal in the text on
   purpose; they are visible, not counted. Media never moves: the
   export carries image URLs, not files, so inline images and links
   keep pointing at the old site and the report counts them. Keep the
   old uploads directory reachable (or rehost the images and edit the
   chapters) before you retire the WordPress install.
5. Commit: `php bin/kip import:fictioneer export.wordpress.2026-10-21.xml
   --commit --owner=<penname>`. A `pre-import-*.sqlite` snapshot of the
   database lands next to the export before anything else happens, then
   the whole import is one transaction. The report prints again plus a
   verification block (read versus imported per type), the legacy 301
   map is written, and pages:build warms the static cache. A failed or
   interrupted commit re-runs safely: already-mapped rows are
   recognized and skipped.
6. Cutover: point DNS at the new archive. `/story/{slug}`,
   `/chapter/{slug}`, `/story/{story}/{chapter}`, `/author/{login}`,
   recommendation pages, and the `?p=&post_type=` and `?fcn_chapter=`
   fallbacks 301 to their new URLs, so search rankings move with the
   archive. Spot-check a story, a profile, and a comment thread against
   the old site before you flip.

## Chapter Gates

`chapter_gate` in `config.php` names a class implementing
`App\Extension\ChapterGate`, which can treat chosen chapters differently. The
interface file describes every method. Unset, nothing changes, and a named
class that cannot load stops the boot.

A list composes several gates in order:

```php
'chapter_gate' => [First\Gate::class, Second\Gate::class],
```

A single class name keeps working, and `KIP_CHAPTER_GATE` names one only. In a
list, the first gate that gates a chapter supplies its badge and word count,
panels from every gate print one after another, the first redirect wins, and
every gate is asked before a delete. `app/src/Extension/GateChain.php` has the
full rules.

## Versioning and releases

Kiption is versioned for the people who run it. Tags are how self-hosters
pin, compare, and roll back an install (`git checkout v1.2.0`), and every
release gets a dated section in `CHANGELOG.md` assembled from reviewed
notes, in the Keep a Changelog format.

Development uses changelog fragments: each change lands with exactly one
`changelog.d/<slug>.md` file containing a single line such as
`Fixed: story feeds validate their language code before use`. The type is
one of Added, Changed, Fixed, Security, Deprecated, or Removed. Nobody
edits `CHANGELOG.md` by hand, so parallel branches never conflict on it.

A release is `php bin/release <x.y.z>`: the script combines the fragments
into a dated section, deletes them, commits, and writes an annotated tag.
The maintainer picks the number, reviews the printed notes, and pushes the
tag (`git push origin main --tags`) as a separate, explicit step. A fix
that must ship against an older release lands on `main` first and is
cherry-picked to a branch cut from that release's tag; nothing merges from
a release branch back to `main`.
