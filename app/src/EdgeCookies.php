<?php // app/src/EdgeCookies.php
namespace App;

/** The cookies Cloudflare sets for its own use on a site behind it: bot
 *  checks, rate limits, load balancing, the waiting room. The app never reads
 *  them, and they say nothing about the reader, so the front controller drops
 *  them before the request is built. Left in, one of them makes an anonymous
 *  visitor look personal: a session starts and every page skips the cache.
 *  Exact names only. Cloudflare Access cookies (CF_Authorization and its
 *  kin) identify a person, so they stay. */
final class EdgeCookies
{
    /** https://developers.cloudflare.com/fundamentals/reference/policies-compliances/cloudflare-cookies/ */
    private const NAMES = [
        '__cf_bm', '__cflb', '__cfruid', '__cfseq', '__cfwaitingroom', '_cfuvid',
        'cf_chl_rc_i', 'cf_chl_rc_m', 'cf_chl_rc_ni', 'cf_clearance', 'cf_ob_info', 'cf_use_ob',
    ];

    /** @param array<array-key,mixed> $cookies */
    public static function strip(array $cookies): array
    {
        return array_diff_key($cookies, array_flip(self::NAMES));
    }
}
