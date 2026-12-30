<?php // app/src/ReadOnlyMode.php
declare(strict_types=1);

namespace App;

use Kip\{Http\Request, Http\Response, Session, View};

/**
 * The owner's read-only switch (/settings, setting read_only_on), for an
 * archive whose community is no longer active. Readers keep browsing and
 * reading; only an admin can change anything.
 *
 * The gate runs once per request, ahead of routing: every method other than
 * GET and HEAD is refused unless its route is in OPEN, so a route added later
 * is refused without anyone remembering to. Views ask locked() to leave out
 * what the gate would refuse.
 */
final class ReadOnlyMode
{
    /** The writes that stay open, as "controller/action" (an index action is the bare controller). */
    public const OPEN = [
        // Signing in and out, and getting back into an account.
        'auth/attempt', 'auth/logout', 'auth/remind', 'auth/confirm', 'auth/send', 'auth/enter',
        // Rights holders, authors, and readers can still reach the owner.
        'contact/send', 'takedown', 'report/story', 'report/review',
        // A member can still delete their own account and data.
        'account/destroy',
        // What it takes to read: preferences, a story password, the age gate.
        'reader/settings', 'reader/unlock', 'warning/accept',
    ];

    /** Pages reached by GET that only lead to a refused write, or that write
     *  on arrival (auth/verify finishes a sign-up). A bare name closes the
     *  whole controller. */
    public const CLOSED_PAGES = [
        'auth/register', 'auth/verify', 'auth/check', 'story/new', 'story/edit', 'chapter/new', 'chapter/edit',
        'series/new', 'series/edit', 'lists/new', 'lists/edit', 'challenges/new', 'challenges/edit',
        'review/remove', 'messages/new', 'user/contact', 'account/emailconfirm',
        'images', 'queue', 'tagqueue',
    ];

    private const GIF = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    public static function on(): bool
    {
        return Settings::on('read_only_on');
    }

    /** On, and the viewer is not an admin. Costs no query: the role rides the session check already made. */
    public static function locked(): bool
    {
        return self::on() && SessionGuard::role() !== 'admin';
    }

    /** The answer for a request the switch refuses, else null. */
    public static function gate(array $config, Request $request, Session $session, \Kip\App $app): ?Response
    {
        // public/index.php has already validated the session and loaded its role.
        if (!self::locked()) return null;
        $parts = array_values(array_filter(explode('/', $request->path), static fn (string $p): bool => $p !== ''));
        $controller = $parts[0] ?? '';
        $route = implode('/', array_slice($parts, 0, 2));
        $reading = $request->method === 'GET' || $request->method === 'HEAD';
        $beacon = $reading && $route === 'beacon/read';
        if ($reading) {
            if (!$beacon && !\in_array($route, self::CLOSED_PAGES, true) && !\in_array($controller, self::CLOSED_PAGES, true)) return null;
        } elseif ($request->method === 'POST' && \in_array($route, self::OPEN, true)) {
            return null;
        }
        // The read counter's image stays, without the count.
        if ($beacon) return new Response(base64_decode(self::GIF), 200, ['Content-Type' => 'image/gif', 'Cache-Control' => 'no-store']);
        return self::stopPage($config, $request, $session, $app);
    }

    private static function stopPage(array $config, Request $request, Session $session, \Kip\App $app): Response
    {
        $title = Lang::t('posting.readonly_title');
        $member = SessionGuard::role() !== '';
        return new Response($app->container->make(View::class)->render('settings/readonly', [
            'title' => $title,
            'head' => Seo\Head::make(
                siteName: (string) ($config['site_name'] ?? 'Kiption'),
                ogImage: (string) ($config['og_image'] ?? ''),
                baseUrl: rtrim((string) ($config['base_url'] ?? ''), '/'),
            )->withTitle($title)->withNoindex(),
            'theme' => Theme::current($request),
            'request' => $request,
            'navFile' => (string) ($config['nav_file'] ?? ''),
            'path' => $request->path,
            'loggedIn' => $member,
            'csrf' => $member ? $session->csrfToken() : '',
        ]), 403);
    }
}
