<?php
declare(strict_types=1);

namespace App;

/** Link relation for third-party destinations in operator-configured links. */
final class ExternalLinks
{
    public static function rel(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return '';
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || $host === 'kiption.com' || str_ends_with($host, '.kiption.com')
            || $host === 'hyperion360.com' || str_ends_with($host, '.hyperion360.com')) {
            return '';
        }
        return ' rel="nofollow"';
    }
}
