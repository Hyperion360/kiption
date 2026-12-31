# Changelog

All notable changes to Kiption are documented here. Formats follow Keep a Changelog; versions are semver. Entries arrive as `changelog.d/<slug>.md` fragments and are combined into dated sections at release time by `bin/release`; this initial Unreleased section is the one hand-written exception (it predates fragment adoption).

## [Unreleased]

## [0.6.0] - 2026-12-31

### Added
- `chapter_gate` can be a list of classes, composed in order. A single class name works as before.
- Members can post under more than one pen name. Each extra name shows as "Name (Pen Name)", is listed on the profile and in the staff member list, and can be chosen when posting a story or series.
- The OTW Archive import keeps each account's pseuds and the name every work was posted under.
- Members can subscribe to a single work or series and choose site, email, or digest alerts. Subscriptions are private.
- Favorites take a note, shown on the member's public profile.
- Private reading lists can hold whole series.

### Changed
- The OTW Archive importer also carries bookmarks with their notes, and subscriptions to works and series as well as members.

### Fixed
- A long note on a reading list item or series is shortened between characters, so a non-English note no longer hides that section of the list.
- An OTW Archive import no longer gives a new member the profile address of an author who has moved to another site.
- "Open the Whole Story" in the review queue opens the waiting story with every chapter sent for review. Before, it led to a "not found" page.
- Members who follow in digest mode now receive the digest even if they never saved a preference.

## [0.5.0] - 2026-12-31

### Security
- The Favorites page leaves out stories that are unpublished or waiting for approval. They return when the story is public.
- A member's profile now lists only recommendations for stories that visitors can open. Drafts, deleted stories, and members-only stories no longer show their titles there.
- Followers are not told about a new chapter while its story is hidden or waiting for approval.
- A story that is not public can no longer be added to favorites.
- An old site's address for a hidden or deleted story, or a locked member, now answers "not found". Before, it redirected to an address that gave away the title or the pen name.
- Work counts on series and challenge pages leave out works that the visitor cannot see.
- Scheduled chapters from members who need approval now wait in the moderation queue. An approved chapter still goes out at its set time. After upgrading, check the queue: some schedules already waiting are listed there for approval.
- Series and challenges no longer show the title of a draft or unapproved story to their owner. The owner cannot add one, and rows already there stay hidden until the story is published.
- Notifications and digest mail about a story that is not published, or is deleted, no longer name it to series owners, challenge owners or followers, including notices saved before the upgrade.
- Confirming a new account from a browser other than the one that signed up now asks for a new password, so nobody keeps access to an account made with an address that is not theirs. Opening the link alone, as mail scanners do, no longer confirms it.

### Added
- A `chapter_gate` setting (or `KIP_CHAPTER_GATE`) names a class that can treat chosen chapters differently: its own editor, a badge and word count in the contents, panels on story and account pages, and a say before anything is deleted. Kip refuses to start if the named class cannot load. A gate that asks something before a new chapter is asked on save too, and the writer keeps their text. With no class named, nothing changes.
- Comics: mark a story as a comic and read it episode by episode, scrolling down or page by page, left to right or right to left. Comic pages need no description or word count, and listings leave out their word counts. Story cards show episode progress instead.
- The image library records each upload's size.
- The episode editor talks about episodes and pages, and has an Add Pages button so pages can be picked from a phone's photo library.
- Owners of sites running OTW Archive can export their MySQL database and import the bundle with `php bin/kip import:otwarchive`. It carries gifts, private bookmarks, collections, and subscriptions to members. We tested the importer on sample records in the published schema. We haven't tested it on a live archive yet.
- The `chapter_gate` class can hold a waiting story or chapter for review on a screen of its own: the queue links there in place of Approve, and an approval posted to the queue goes there too.
- Owners can close registration and limit posting and editing to admins while keeping the archive open to readers.
- Check Your Email page after signup, with Resend the Email and Change Email.
- A Create an Account link on the login page while registration is open.
- Signup, email confirmation, sign in, and sign-in links keep the page you were heading for. Sites can list their own pages in `signup_destinations`.

### Changed
- The confirmation link now shows one button that confirms your address and signs you in, on any device. On a device you did not sign up on, you choose a new password first.
- The registration form no longer asks you to type your password twice.

### Fixed
- Comic pages pasted or added in the chapter editor publish without a description. Before, the editor refused the upload.
- When the editor refuses a save, its reason shows right away and Publish works again. Before, it sat behind the publish dialog with the status stuck on Saving.
- Visitors who carry only Cloudflare's own cookies, such as the one set after a security check, get the fast cached page again. Before, those cookies turned the page cache off for them and started a session.
- Pages served by the optional Apache cache block carry the same caching headers as pages served by PHP, so browsers recheck a page instead of keeping an old copy.
- The guides no longer say eFiction is unmaintained. It started releasing again in October 2026.
- The OTW Archive importer turns the HTML codes in titles into plain characters, so `Salt &amp; Smoke` arrives as "Salt & Smoke" with the address `salt-smoke`.
- The writing pages have a page heading for screen readers.
- On narrow phones, the top bar fits the screen for signed-in members. Before, the page scrolled sideways.
- The OTW Archive import report counts the second bookmark when a member bookmarked one work twice. Before, it left it out without a word.
- When you import a newer OTW Archive export into a site that already holds one, the refusal says what to do next and which backup copy to restore.
- The OTW Archive importer finds existing accounts by email much faster on large sites.
- In every importer, a scene break followed directly by a paragraph stays a scene break. Before, the page showed three hyphens at the start of that paragraph.
- Redirects from an old site's addresses now answer link checkers that send HEAD requests. Before, those requests got a "not found" answer.
- The names of locked accounts, and of the Anonymous account an import creates, no longer link to a missing profile page.
- The review queue names the pictures in an excerpt instead of printing their Markdown.
- The page of a series you own, or administer, now has the form to add a story to it. Before, only other members saw it.

## [0.4.0] - 2026-12-19

### Added
- Authors can add pictures to chapters. The site owner turns on "Chapter images" in Settings, and then the chapter editor can upload PNG, JPEG, WebP, and GIF files up to 2 MiB each to the author's own library. Readers see the pictures on the web; downloads and feeds show the description text instead.
- The chapter editor saves over a retry-safe request, so a dropped connection never creates a second copy of a chapter.
- Every install ships a short, editable /cloud page ("Want Kiption hosted for you?") with a link to the hosted service. The link target is the `cloud_url` setting. Edit it, hide it from search engines, or delete it like any page; a deleted page is not brought back.
- Word (.doc) joins HTML and EPUB as a whole-work download format (the same standalone document served under Word headers).
- Word-count browse chips now cover the whole range: Under 10k, 10k to 50k, Over 50k (plus the existing complete/in-progress filters).
- Series covers: owners and admins upload a cover image on the series edit form (the story-cover validation chain: PNG/JPG/WEBP/GIF, max 2 MiB); the series page renders it, the admin image library refuses deletion of in-use files, and EPUB-style purges keep the cached series page fresh.
- `import:epub` takes `--unvalidated`: the story and its chapters stay hidden until an admin approves them.
- A Project Gutenberg EPUB now imports as a clean book. The license text, the title page, and the table of contents are left out, and chapters follow the book's own chapter headings even when the file packs several chapters together or cuts one in half.
- Site owners can now change the look of the archive. A new "Colors and Layout" page in the admin menu lets you pick an accent, background, and text color, and choose a reading width, text size, density, and header style. A night palette is worked out from your colors, and a preview shows both before you save.
- Colors that would make text hard to read are refused with a plain message that shows the contrast.
- A Reset to Default button returns the built-in look.
- Owners can write the welcome, help, rules, terms and notice messages, set footer links and a share picture, switch on a maintenance page, block spam words, and reach every owner screen from one Manage page.
- Members can sign in from a one-time emailed link ("Email me a sign-in link" on the login page). The link works once, for 30 minutes, and opens a page with a Sign in button, so mail scanners that open links can't use it up. An expired or used link offers a new one.
- `bin/kip auth:link <email> [--hours=1..168]` mints a sign-in link for a member, to paste into a support reply.
- Site owners can now edit the words the archive shows. A new "Site text" page in the admin menu lists every interface string by group, with search. Change a string, save, and the new wording appears everywhere it is used.
- Owners can add languages, translate them in the same editor, and export or import a language as a JSON file.
- Site settings has a new default language choice, used for visitors who have not picked one.
- Text with markup, or with a placeholder missing or added, is rejected with a plain message before it is saved.
- A public `/takedown` form for copyright and content complaints. The reporter gives the address of the image, and the image comes down at once and waits in the moderation queue's Takedowns tab until a moderator restores or removes it. The terms, privacy, DMCA and content policy pages are rewritten, with placeholders for the operator's own contact details.

### Changed
- The admin menu folds: only the group you are in stays open, and a folded group shows how many things are waiting inside it.
- The admin home lists what is waiting, one row per kind of work, each with its own button.
- The review queue shows one tab at a time with a list and a detail pane. Remove opens its reason in place, with ready-made reasons to pick from.
- The member list has filters with counts, searches by email as well as pen name, and sets a role from a select. Each account shows one plain status, and Lock and Delete sit in a small menu.
- Deleting a member shows the facts first, then what happens to their stories.
- The /cloud page renders a full landing layout (page nav, hero, feature blocks, offer, plans, FAQ, close) only when the gitignored marketing config carries a landing array. All copy, links, and prices come from that file.
- The one-line description reads "An open source fiction archive, built with Kip."
- The search page is wider, with the filters set beside the results on the page instead of in a box, a larger matching-stories heading, and square filter chips.
- The header search field keeps its text and the slash hint inside the field at the drawn size.
- Admin screens use a smaller page heading with no rule under it, and text screens use more of the width beside the sidebar. On the Archive Admin home, each waiting row's button is the filled button.
- On the hosting page, the launch offer band runs the full width of the window, the questions sit beside their heading on a wide screen, and the closing call sits on the page with a rule above it.
- The footer links Reading Lists and Contact Form now use headline case.
- Chapter images can now be up to 10 MiB. Kiption stores them as WebP of at most 2 MiB when `php-gd` is installed, and refuses images over 2 MiB when it is not. Self-hosters should set `upload_max_filesize = 12M` and `post_max_size = 14M`; INSTALL.md has the details.
- When chapter images are off, the editor now tells administrators to turn on Allow Images in Chapters under Settings, Stories, and tells authors that the administrator has not turned images on.
- The framework pin moves to kip v0.8.0. The jobs-claim index and retry changes do not apply, since Kiption does not use the framework job queue, and the full suite passes unchanged.
- Each row in the review queue says how long ago it was sent, who wrote it, how long it is and what is known about the author. A line of keyboard hints (J and K to move, A to approve, R to remove) shows when scripts are on, and the keys never fire while you type.
- The queue's detail pane shows the author's history in three figures and links to the whole story. Remove opens a reason panel with ready-made reasons to pick from and a box to edit the words.
- Deleting a member opens a card that names who is going, lists their email, stories, open reports and join date, and offers the two choices for their stories as cards. The red button says who it deletes.
- The account menu shows how many messages are new beside Messages. On phones, the Inbox tile says how many are new, the Settings tile says what it holds, and the Read list for members is short, with the rest under a More line.
- The framework pin moves to kip v0.5.1 and the rate_limit config collapses from 33 explicit prefixes to the differentiated budgets plus the '*' fallback (10/min: auth, report, warning, images; 20/min: messages, account, user, challenges; 60/min: notifications, wrangling, adminstories; everything else 30/min), so a new POST-bearing segment is throttled without a config edit
- The search filters now show Status as a three-part control with counts, put each count on the right of its row, fold extra categories under Show More, and add a tag finder with click-to-cycle tag chips. Without scripting the plain include and leave-out checkboxes still work.
- Search results have a Best Match and Recently Updated toggle, and the phone filter sheet shows how many stories Apply will show.
- On the hosting page, the first question starts open and the recommended plan is outlined with its badge at the right.
- Error messages such as "Page not found" and form validation notes now come from the language pack, so they can be edited and translated like the rest.
- The framework pin moves to kip v0.8.1. The admin form now accepts empty optional fields on tables with `NOT NULL` columns instead of failing on save, and the admin table list leaves out virtual tables and their shadow tables.

### Fixed
- The archive's own name, set on Site settings, now shows in the header, the footer, the home page heading and the reader bar. Before, those spots always said "Kiption", and only the browser tab used the saved name.
- The home page tagline now reads "Original stories and fan fiction, read a chapter at a time or all at once." instead of naming only original fiction.
- A line that ends in two spaces now keeps its line break when a chapter is shown, so poems, songs, and addresses no longer run together into one paragraph.
- Imported verse keeps one line per line. A line break followed by the file's own line ending used to become a paragraph break, and stacked spacer breaks became a run of empty paragraphs.
- An EPUB with many small files no longer runs out of memory during import.
- Imported italics and bold that run over a wrapped line or a line break now show as italics and bold, not as stray asterisks. An asterisk or underscore in the prose itself, such as a row of stars between scenes, stays as written.
- No mail is sent to a placeholder address (one under the reserved `.invalid` domain). A password reset or sign-in link asked for such an account answers as usual and sends nothing.
- EPUB import: verse set one `div` per line (Project Gutenberg's Beowulf) keeps its lines instead of running them together. Verse line numbers are dropped, and a marginal note becomes a short italic paragraph.
- EPUB import: the stray "Original" link left under a removed Project Gutenberg picture is dropped.
- Import: spaces before a line end in the source file no longer turn into a line break.
- Import: a book's name printed again at the foot of a chapter's file no longer closes the chapter.
- Using a sign-in link, or finishing a password reset, now verifies the member's email. Someone who never got the verification mail is no longer stuck at "Please verify your email first."
- In the formatted chapter editor, the mode button no longer does nothing on a chapter it cannot show as formatted text or would have to rewrite, such as one with a * * * scene break. It now says why, and offers to convert the chapter when that is possible.
- The formatted chapter editor now follows the site theme. With Night chosen on a computer set to light mode, the chapter text was dark gray on a near-black page and almost impossible to read. The editor also uses its full width again instead of a narrow column.
- Form fields have a clearer edge in every theme, and placeholder text is easier to read on Sepia and Night. Custom site colors get the same: the field edge and placeholder text are worked out from the chosen colors, so they stay readable even when the text color is only just dark enough to pass, and the Colors and Layout preview now shows a sample field.
- On phones, the header logo, the menu's theme buttons, the search Filters link, the member list controls and the hosting page's top links are now easier to tap. A signed-in member's phone header no longer scrolls sideways by a pixel.

## [0.3.0] - 2026-10-25

### Added
- eFiction 3.5.7 imports: bcrypt password hashes are carried in `users.legacy_bcrypt`, verified at first login (rehashed, both legacy columns cleared), alongside the existing MD5 path. Version coverage widens to every importable release: 3.0-3.4.x schemas export with their gaps recorded in the manifest's `schema_gaps` and normalized, pre-3.0 archives are refused with the upgrade-chain runbook (the maintained fork's install/upgrade11.php / upgrade20.php) instead of a broken bundle, and any future official 3.5.x release imports with no upper gate (unknown extra columns ride through; hash detection covers the whole `password_hash()` family). The manifest records the source version and a password-format census; unknown formats are counted and imported as reset-required.
- import:fictioneer, a WordPress/Fictioneer WXR importer (streaming reader with hostile-file bounds, era-tolerant row mapper covering every 5.x schema, channel-author and declared-extension handling, WordPress-era HTML and shortcode conversion on the way in, categories resuming by slug, a legacy-URL 301 map consulted after 404s, and a verify block reporting adoption and gaps; dry-run by default, --commit writes).
- a config-driven footer legal line (`footer_copyright`, `footer_copyright_url`, `footer_links` in config.php; `KIP_FOOTER_COPYRIGHT`, `KIP_FOOTER_COPYRIGHT_URL`, `KIP_FOOTER_LINKS` as JSON overrides): a copyright holder and legal links render as one `foot-legal` paragraph after the foot-nav, absent when unconfigured, escaped, identical bytes for every visitor. Only https and site-relative URLs link (the nav stance); `javascript:`, `http:`, and `//host` values render their labels as plain text. The year is the render date, so a cached page carries its build year until the next build or purge. README's Operating the archive section documents the keys with the flagship example values.
- the logomark: the K in the brand serif as favicon.svg (carrying the site's own font stack), a 16/32/48 favicon.ico raster of Iowan Old Style, and a full-bleed 180x180 apple-touch-icon; every layout links all three.
- an email daily-send cap (mail_daily_cap / KIP_MAIL_DAILY_CAP, 0 = off): non-critical mail pauses as the cap approaches with a log line, verification and password-reset mail always send (App\MailGuard).
- a per-page noindex flag (admin checkbox on the page form, pages.noindex via migration 045): a flagged page carries the meta tag and X-Robots-Tag on both its /page/view and top-level marketing spelling and leaves the sitemap and the static-cache build.
- a post-password gate on stories and chapters (per-work access password; a locked work stays listed with title and summary while the prose is withheld, unlock markers are bound to the hash, and locked works leave the sitemap).
- a config-gated signup terms line on the register form (signup_terms_url / KIP_SIGNUP_TERMS_URL): https and site-relative URLs link, any other scheme renders the label as plain text, unconfigured renders nothing.

### Changed
- every syndication feed identifies itself: each Atom feed's id and rel=self are its own address and its alternate link points at its page (profile or category) instead of the site root, RSS carries the advisory's atom:link rel=self, and the layout's autodiscovery link keeps the feed's own title instead of borrowing the page title.
- the caching contract: the syndication XML answers public max-age=300/s-maxage=3600 with 304 revalidations repeating the stored policy, page-shape 304s repeat the page bound, HEAD polls revalidate like GETs, and under Apache the docroot's real files get pinned types (image/webp, text/javascript), nosniff, per-type lifetimes (images and svg one day, unversioned assets four hours, robots and sitemaps hourly), and a refusal of direct /cache/ URLs in every spelling.

### Removed
- the /compare/* marketing pages; the platform comparison lives in docs/COMPARE.md (the Fictioneer section included) as documentation instead of routed site surface.

### Fixed
- cache-policy edges: a 304 no longer flips a stored CDN entry to no-store on first revalidation (feed or page), empty feeds pin a stable updated instant so their ETag stops churning every second, and images lost their year-long immutable lifetime in favor of one day (a moderated or deleted upload stops serving from caches within a day).
- Fictioneer import fidelity: split-file imports seed chapter positions from the database rather than the file alone, the summary fallback caps at the form's 1000 characters, adoption only adopts the same run's prior accounts, and legacy slug rows and shortlinks redirect correctly.
- the dev-server passthrough serves real files under a symlinked docroot (both sides resolved through realpath, so a /var-style symlink no longer routes assets into the application) and covers every extension the uploads allowlist accepts plus nosniff parity with the Apache path.
- robots.txt regeneration writes an absolute Sitemap URL (RFC 9309; crawlers ignore a relative one), and a build whose base_url is the unconfigured default skips sitemap and robots regeneration entirely so local runs never rewrite the committed seed.

## [0.2.0] - 2026-10-21

### Security
- admin surfaces route through one epoch-checked gate, Adminness::requireAdmin (valid session, then the role row, fail-closed 403 on any arm), replacing the twelve copies of the raw COUNT idiom; an authorized pentest pass over the result returned no exploitable findings.

### Added
- a seeded copyright and DMCA page at /dmca on every install (migration 037 backfills existing archives, INSERT OR IGNORE preserves an operator's own page): what a takedown notice must contain, counter-notice handling per 17 U.S.C. 512(g), account termination after three sustained notices, and a designated-agent contact block the operator fills in through the admin page forms.
- import:epub, a bulk EPUB importer (AO3 downloads, FanFicFare output, any EPUB library) with dry-run, author resolution, covers, and per-file idempotency.
- top-level marketing paths served from page rows (/cloud, /dmca, and /compare/ for eFiction, Wattpad, Webnovel, Royal Road, FanFiction.net, AO3, and Substack); each mapped slug carries one canonical URL, /page/view/{slug} 301-redirects to it, the sitemap advertises only the canonical spellings, and the static-cache build warms the compare paths.
- an original-work attestation on the story form (migration 039 adds the flag to existing stories and imports as unchecked): checking it states the work is entirely the author's own, and it gates the monetization surfaces.

### Changed
- the story-page support link renders only on attested original works, never on fan-work story pages; author profiles keep it for every author.

### Fixed
- the powered-by footer's default product URL is cloud.kiption.com; the kiption.cloud spelling it replaced never existed as a domain (one hosted domain, owner-confirmed).
- the release builder's staging copy carries its directory prefix, so root-relative exclusion paths (app/backups/, app/nav.json) match again; the install tree, the manifest, and the upgrade ZIP agree on one payload.

## [0.1.1] - 2026-10-15

### Added
- Launch: shared-host deployment, browser setup, web upgrades, and the eFiction import fidelity fixes. The release builder (scripts/build-release.php) produces a verified off-host install ZIP (site/releases/<digest>/ with a stable public wrapper, plain-text current pointer, and a site/bin/kip launcher; the checker pins the release id to the RELEASE.json hash); one install service backs both the CLI and the locked one-use browser setup (owner secret, CSRF, live WAL preflight). The web upgrade coordinator stages a digest-verified release, snapshots databases and assets under an exclusive lease, swaps assets in two journaled steps, migrates on a fresh request, and restores from snapshots without booting either release; the CLI runs the same lifecycle. The eFiction importer now maps rating-warning bits to member/age gates (imported adult stories arrive restricted), hides restricted navigation links, redirects legacy custom-page and category URLs (migration 035), and names every account a bundle's manifest promoted to admin. New: an invite-code admin surface, a settings-gated site-wide RTA label, a seeded content-policy page (migration 036 backfills existing installs), tag merges purge the static cache, and backup filenames no longer collide within a second. Security review fixes: the setup session cookie carries real Secure/HttpOnly/SameSite flags, the invites gate validates the session epoch, anonymous upgrade visits learn nothing, wrapper sessions run strict mode, the CLI launcher rechecks maintenance under the lease, upgrade failure detail goes to the log instead of the response, and the dev-server passthrough never serves PHP source. The authorized pentest pass hardened the import path against hostile bundles (member-count, decompressed-size, and row-length bounds; a bounded review scan; constant-time-uniquing loops), made the eFiction exporter's self-delete remove the exported bundle directory, sweeps orphaned upgrade work directories, and gates the wrangling and moderator surfaces on the session epoch. 1074 tests.

### Fixed
- Search: the FTS ranking statement no longer re-runs the match set once per story. The old shape (join stories, group by the ten story columns, order by rank, limit) let SQLite flip stories to the outer loop, so a query whose token matches many chapters re-executed the FTS co-routine once per grouped row: 10.0-13.1s median for a common token and 0.78s for a rare one on a 1,500-story / 6,000-chapter archive. The aggregate now folds per story in a fts_matches CTE pinned as the outer loop with CROSS JOIN; the same archive answers in 1.4-15.0ms across all search variants. Bind order, results, and the one-query budget are unchanged; a regression test pins the loop order.

## [0.1.0] - 2026-10-06

### Added
- Cache-Control decided at the static-cache seam; the one response shape the layer stores answers public with s-maxage=14400, everything else private no-store, and webserver-served cache files get the same header from an env-gated Header set in public/.htaccess
- optional CDN purge hook behind cdn.* config keys (default-off); the flag-board purge set fires it deferred, so a slow or failed purge never fails the write
- audience guides for authors, moderators, and readers under docs/guides, linked from the README
- bin/kip doctor validates the install environment (PHP, pdo_sqlite, FTS5, config sanity, writables, migrations) with a fix per failure and --json output
- bin/kip version reports the app version, the locked framework pin (git/path/tag renderings from composer.lock), and PHP; INSTALL.md documents install, permissions, web servers, SMTP, cron, first run, troubleshooting, and upgrades
- bin/publish-audit publish gate (protected paths in tree and history, secret shapes, private-cloud boundary strings incl. the hosted pipe prose stems, required docs; --json mode; exit 0 only when publishable)
- operator skins (classic, manuscript) as view-override directories under app/skins with the views_override boot seam in both entrypoints, a skin select on the /settings board that purges the static layer on save, and SKINS.md as the authoring guide
- changelog.d fragment workflow and bin/release; releases combine reviewed fragments into a dated CHANGELOG section and an annotated tag
- `bin/kip db:blank`: fresh-install bootstrap data (ratings ladder, starter tags, one category, five-link nav) without demo content.
- Powered-by footer behind the `powered_by` config switch.
- Full archive feature set through milestone 14 (see README for the tour); eFiction 3.5.5 migration path (exporter, importer, legacy redirects).
