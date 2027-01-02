<?php
declare(strict_types=1);

use App\ExternalLinks;
use PHPUnit\Framework\TestCase;

final class ExternalLinksTest extends TestCase
{
    public function test_only_third_party_web_links_get_nofollow(): void
    {
        self::assertSame('', ExternalLinks::rel('/contact'));
        self::assertSame('', ExternalLinks::rel('javascript://outside.example/run'));
        self::assertSame('', ExternalLinks::rel('https://kiption.com/cloud'));
        self::assertSame('', ExternalLinks::rel('https://cloud.kiption.com/docs'));
        self::assertSame('', ExternalLinks::rel('https://hyperion360.com/'));
        self::assertSame(' rel="nofollow"', ExternalLinks::rel('https://outside.example/guide'));
        self::assertSame(' rel="nofollow"', ExternalLinks::rel('https://kiption.com.evil.example/'));
    }
}
