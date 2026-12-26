<?php // tests/EdgeCookiesTest.php
namespace App\Tests;
use PHPUnit\Framework\Attributes\{DataProvider, Medium};

use App\EdgeCookies;
use App\Tests\Support\{DevServerHttp, SchemaTemplate};
use PHPUnit\Framework\TestCase;

/** Cloudflare puts its own cookies in a visitor's browser. They say nothing
 *  about the reader, so they must not cost the visitor the page cache or start
 *  a session. Every other cookie still makes the request personal. */
#[Medium]
final class EdgeCookiesTest extends TestCase
{
    use DevServerHttp;

    private const PAGE = '/story/view/the-rabbit-hole';

    private string $home = '';

    protected function tearDown(): void
    {
        if ($this->home !== '') exec('rm -rf ' . escapeshellarg($this->home));
    }

    public function test_a_visitor_with_only_cloudflare_cookies_fills_and_reads_the_page_cache(): void
    {
        $this->onSeededSite(function (int $port): void {
            $edge = ['Cookie' => 'cf_clearance=abc; __cf_bm=def'];

            [$status, , $first] = $this->httpFetch($port, self::PAGE, $edge);
            $this->assertSame(200, $status);
            $this->assertArrayNotHasKey('set-cookie', $first, 'no session starts for a visitor who only carries edge cookies');
            $this->assertSame('public, no-cache', $first['cache-control'] ?? '');
            $this->assertArrayNotHasKey('x-static-cache', $first, 'the first visit renders the page');

            [$status, , $second] = $this->httpFetch($port, self::PAGE, $edge);
            $this->assertSame(200, $status);
            $this->assertSame('HIT', $second['x-static-cache'] ?? '', 'the second visit is served from the file the first one stored');
        });
    }

    public function test_a_personal_cookie_beside_a_cloudflare_cookie_still_skips_the_page_cache(): void
    {
        $this->onSeededSite(function (int $port): void {
            $this->httpFetch($port, self::PAGE); // an anonymous visit fills the cache
            foreach (['theme=sepia', 'PHPSESSID=abcdefghijklmnopqrstuvwxyz', 'age_ok=1'] as $personal) {
                [$status, , $headers] = $this->httpFetch($port, self::PAGE, ['Cookie' => 'cf_clearance=abc; ' . $personal]);
                $this->assertSame(200, $status, $personal);
                $this->assertArrayNotHasKey('x-static-cache', $headers, $personal);
                $this->assertSame('private, no-store', $headers['cache-control'] ?? '', $personal);
            }
        });
    }

    #[DataProvider('edgeCookieNames')]
    public function test_strip_drops_the_cookies_cloudflare_sets_for_itself(string $name): void
    {
        $this->assertSame(['theme' => 'sepia'], EdgeCookies::strip([$name => 'x', 'theme' => 'sepia']));
    }

    public static function edgeCookieNames(): array
    {
        $names = ['__cf_bm', '__cfruid', '__cfseq', '__cflb', '__cfwaitingroom', '_cfuvid', 'cf_clearance',
            'cf_chl_rc_i', 'cf_chl_rc_m', 'cf_chl_rc_ni', 'cf_ob_info', 'cf_use_ob'];
        return array_combine($names, array_map(static fn (string $n): array => [$n], $names));
    }

    /** Cloudflare Access cookies identify a signed-in person, and a name that
     *  only looks like Cloudflare's could belong to anything. */
    public function test_strip_keeps_access_cookies_and_lookalike_names(): void
    {
        $kept = ['CF_Authorization' => 'jwt', 'CF_AppSession' => 'x', 'cf_theme' => 'x', 'CF_CLEARANCE' => 'x', 'cf_clearance2' => 'x', 0 => 'x'];
        $this->assertSame($kept, EdgeCookies::strip($kept));
    }

    /** Boots public/index.php on a throwaway seeded site. */
    private function onSeededSite(callable $check): void
    {
        $this->home = sys_get_temp_dir() . '/kiption-edge-cookies-' . bin2hex(random_bytes(4));
        mkdir($this->home . '/shared', 0775, true);
        mkdir($this->home . '/public', 0775, true);
        $seeded = SchemaTemplate::seededPath('kiption-edge-cookies-');
        rename($seeded, $this->home . '/shared/data.sqlite');
        unlink(substr($seeded, 0, -7)); // the tempnam stub beside it

        $router = $this->home . '/router.php';
        file_put_contents($router, '<?php
define("KIPTION_ROOT", ' . var_export(dirname(__DIR__), true) . ');
define("KIPTION_SHARED_DIR", ' . var_export($this->home . '/shared', true) . ');
define("KIPTION_PUBLIC_DIR", ' . var_export($this->home . '/public', true) . ');
return require ' . var_export(dirname(__DIR__) . '/public/index.php', true) . ';');

        $port = $this->freePort();
        $server = $this->startServer($port, $this->home . '/public', $router);
        try {
            $check($port);
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }
}
