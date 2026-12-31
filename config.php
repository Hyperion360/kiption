<?php
// Deployment seams (shared-host split layout): a stable web/CLI wrapper
// defines KIPTION_SHARED_DIR and KIPTION_PUBLIC_DIR, and the browser setup
// writes a private deployment.php into the shared data directory. Flat
// development defines neither and ships no deployment file, so every default
// below resolves exactly as it always has.
$dataDir = defined('KIPTION_SHARED_DIR') ? KIPTION_SHARED_DIR : __DIR__ . '/app';
$deploymentFile = $dataDir . '/deployment.php';
$deployment = is_file($deploymentFile) ? (require $deploymentFile) : [];
$publicDir = defined('KIPTION_PUBLIC_DIR') ? KIPTION_PUBLIC_DIR : ($deployment['public_dir'] ?? __DIR__ . '/public');
$uploadsDir = defined('KIPTION_UPLOADS_DIR') ? KIPTION_UPLOADS_DIR : ($deployment['uploads_dir'] ?? $publicDir . '/uploads');
// The footer legal line's links: KIP_FOOTER_LINKS carries them as a JSON
// array of {label,url} pairs; unreadable JSON reads as no links (the
// FooterLegal init filters malformed pairs itself, the NavLinks stance).
$footerLinks = json_decode((string) (getenv('KIP_FOOTER_LINKS') ?: '[]'), true);
$footerLinks = is_array($footerLinks) ? $footerLinks : [];
return [
    'env'     => getenv('KIP_ENV') ?: 'prod', // prod default, D4 info-disclosure rule
    'data_dir' => $dataDir, // the private writable tree: databases, backups, nav, setup state (release layout: site/shared; flat layout: app/)
    'site_text_dir' => getenv('KIP_SITE_TEXT_DIR') ?: $dataDir . '/site-text', // compiled owner text (App\SiteText\Compiler); KIP_SITE_TEXT_DIR: tests/CLI point it at a throwaway dir
    'site_look_dir' => getenv('KIP_SITE_LOOK_DIR') ?: $dataDir . '/site-look', // compiled owner colors and layout (App\Look\Compiler); KIP_SITE_LOOK_DIR: tests/CLI point it at a throwaway dir
    'db'      => ['dsn' => getenv('KIP_DB_DSN') ?: 'sqlite:' . $dataDir . '/data.sqlite'], // KIP_DB_DSN: tests/CLI point bin/kip at a throwaway DB
    'migration_lock_file' => getenv('KIP_MIGRATION_LOCK_FILE') ?: null, // optional pre-created private v1 flock file shared with an external code switch
    'log_db'  => ['dsn' => 'sqlite:' . $dataDir . '/logs.sqlite', 'retention_days' => 30],
    'cache_db' => ['dsn' => getenv('KIP_CACHE_DB_DSN') ?: 'sqlite:' . $dataDir . '/cache.sqlite', 'ttl_seconds' => 3600], // KIP_CACHE_DB_DSN: tests/CLI point kip cache:clear at a throwaway file
    'rate_limit' => [   // per first URL segment, fixed window, non-GET/HEAD only; table rate_limits (migration 025)
        // Explicit entries are the DIFFERENTIATED budgets only; everything
        // else rides the '*' fallback (kip >= 0.5.1), which charges under
        // the request's own canonical prefix so per-surface buckets stay
        // independent. A new POST-bearing segment inherits 30/min without
        // a config edit; tighten it here when a surface needs its own.
        'auth'      => ['max' => 10, 'window' => 60],  // login/register/remind
        'report'    => ['max' => 10, 'window' => 60],
        'warning'   => ['max' => 10, 'window' => 60],  // the age gate's continue (POST since the cross-site-img fix)
        'images'    => ['max' => 10, 'window' => 60],  // per-request upload cost
        'messages'  => ['max' => 20, 'window' => 60],
        'account'   => ['max' => 20, 'window' => 60],
        'user'      => ['max' => 20, 'window' => 60],  // member contact (messaging-class)
        'challenges' => ['max' => 20, 'window' => 60],
        'notifications' => ['max' => 60, 'window' => 60],
        'wrangling' => ['max' => 60, 'window' => 60],  // bulk moderation never trips
        'adminstories' => ['max' => 60, 'window' => 60],
        '*'         => ['max' => 30, 'window' => 60],  // reader, kudos, review, favorites, follow, recommend, story, news, lists, series, chapter, coauthor, mute, page, nav, queue, templates, features, settings, invites, adminmembers
    ],
    'app_dir' => __DIR__ . '/app',
    'trusted_proxy' => (bool) getenv('KIP_TRUSTED_PROXY'),
    'admin'   => ['enabled' => true],   // /admin CRUD panel, gate: users.is_admin = 1
    'uploads' => ['dir' => $uploadsDir, 'max_bytes' => 2097152, // the stored cap
                  'intake_max_bytes' => 10485760, // chapter images may arrive up to this and are shrunk to the stored cap
                  'ext' => ['png', 'jpg', 'jpeg', 'webp', 'gif']],
    'base_url' => getenv('KIP_BASE_URL') ?: ($deployment['base_url'] ?? 'http://localhost:8080'),   // absolute links in emails; setup records the canonical HTTPS URL in deployment.php
    'mail'     => $deployment['mail'] ?? ['transport' => 'log', 'log_path' => $dataDir . '/mail.log', 'from' => 'noreply@localhost'],
    'signup_terms_url' => getenv('KIP_SIGNUP_TERMS_URL') ?: '', // when set, the register form links it (https or /-relative only)
    'mail_daily_cap' => (int) (getenv('KIP_MAIL_DAILY_CAP') ?: 0), // the provider's daily send cap; 0 = no guard. Non-critical mail pauses near the cap, verification and resets have their own daily bucket (App\MailGuard).
    'mail_monthly_cap' => (int) (getenv('KIP_MAIL_MONTHLY_CAP') ?: 0), // optional monthly cap on bulk mail (the site administrator may set this key); 0 = off. Counts the bulk rows of the UTC month, never verification mail
    'storage_cap_bytes' => (int) (getenv('KIP_STORAGE_CAP_BYTES') ?: 0), // optional cap on total uploaded bytes under public/uploads; 0 = off. New uploads are refused at the cap, nothing is ever deleted (App\StorageQuota)
    'site_name' => 'Kiption',
    'adult_rta' => '',   // site-wide RTA label (the RTA-5042 declaration, e.g. 'RTA-5042-1996-1400-1577-RTA'); empty = off. The /settings board's adult_rta row overrides
    'ui_lang' => getenv('KIP_UI_LANG') ?: 'en', // UI language pack (App\Lang, app/lang/{code}.php); KIP_UI_LANG overrides
    'og_image' => '',   // absolute or root-relative path; renders og:image/twitter cards when set
    'powered_by' => true,   // footer attribution; the /settings board's powered_by row (or this key set false) opts out
    'powered_by_url' => getenv('KIP_POWERED_BY_URL') ?: 'https://cloud.kiption.com',
    'footer_copyright' => getenv('KIP_FOOTER_COPYRIGHT') ?: '',   // footer copyright holder (e.g. 'Hyperion360 Inc'); empty = no legal line. KIP_FOOTER_COPYRIGHT overrides
    'footer_copyright_url' => getenv('KIP_FOOTER_COPYRIGHT_URL') ?: '',   // the holder's link target; only https:// or /-relative values link (the nav stance)
    'footer_links' => $footerLinks,   // legal links (label/url pairs) before the copyright span; KIP_FOOTER_LINKS carries them as a JSON string
    'feeds_full_text' => (bool) getenv('KIP_FEEDS_FULL_TEXT') ?: false, // Atom entries carry the first chapter in <content type="html">
    'ai_crawlers' => getenv('KIP_AI_CRAWLERS') === false || (bool) getenv('KIP_AI_CRAWLERS'), // robots.txt stance; KIP_AI_CRAWLERS=0 disallows GPTBot & co
    // Extra pages that signup and sign in may return a visitor to, as key => path
    // on this site: link to /auth/register?to={key} or /auth/login?to={key}.
    // The story form (?to=post) is built in.
    'signup_destinations' => [],
    'registration_mode' => $deployment['registration_mode'] ?? 'verify',   // open | verify | approval | invite; a browser install starts invite-only
    'validation_required' => true,     // false: authors self-publish
    'features' => ['news' => true, 'comments' => true, 'contact' => true, 'stats' => true, 'lists' => true, 'search' => true, 'toplists' => true, 'exports' => true, 'feeds' => true, 'directory' => true, 'digest' => true, 'analytics' => true, 'challenges' => true, 'releases' => true, 'roundrobin' => true, 'pms' => true, 'mute' => true, 'wrangling' => true, 'peruserlang' => true, 'perusertheme' => true], // flag deploy defaults; feature_flags DB rows are the runtime surface
    'maintenance' => is_file($dataDir . '/maintenance.lock') || (bool) getenv('KIP_MAINTENANCE'), // the committed-import marker lives with the data, shared across releases
    'maintenance_allow' => [],
    // Optional class implementing App\Extension\ChapterGate. Unset: no chapter is
    // treated differently. A named class that cannot load stops the boot.
    // A list composes several in order: [First::class, Second::class].
    // KIP_CHAPTER_GATE names one class only.
    'chapter_gate' => getenv('KIP_CHAPTER_GATE') ?: null,
    'static_cache' => ['enabled' => true, 'dir' => getenv('KIP_STATIC_CACHE_DIR') ?: $publicDir . '/cache'], // KIP_STATIC_CACHE_DIR: tests/imports point pages:build at a throwaway dir
    'public_dir' => $publicDir, // web-served root: sitemap/robots regeneration target (never derived from the cache dir, env-free like app_dir)
    'nav_file' => getenv('KIP_NAV_FILE') ?: $dataDir . '/nav.json', // KIP_NAV_FILE: tests/imports point the nav artifact at a throwaway path
    'backups' => ['dir' => getenv('KIP_BACKUP_DIR') ?: $dataDir . '/backups', 'keep_days' => 14], // KIP_BACKUP_DIR: tests/CLI point kip backup at a throwaway dir
    'cdn' => ['enabled' => false, 'zone_id' => '', 'api_token' => '', 'purge_host' => ''],   // optional CDN purge (Cloudflare-compatible purge_cache endpoint), default-off; purge_host is the host prefix purged on every cache-purging write. Leave empty on a plain install: nothing changes until all four keys are set
    'items_per_page' => 20,
    'skin' => 'default',   // operator skin: app/skins/{name}/views overrides the app views when not 'default'; the /settings board writes this key
    // Where the simplified /cloud page links ("Want Kiption hosted for you?").
    'cloud_url' => 'https://kiption.com/cloud',
    // The official site's full /cloud landing (hero, features, plans, FAQ).
    // All copy, links, and pricing live in config.marketing.php (gitignored),
    // never in this file; absent, /cloud renders the simplified page.
    'cloud_marketing' => is_file(__DIR__ . '/config.marketing.php') ? (array) require __DIR__ . '/config.marketing.php' : [],
];
