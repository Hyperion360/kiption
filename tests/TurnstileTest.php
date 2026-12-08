<?php // tests/TurnstileTest.php
namespace App\Tests;
use App\Turnstile;
use PHPUnit\Framework\TestCase;

/** Turnstile::verify reads Cloudflare's answer; these cover the answers the
 *  contact form tests do not reach. */
final class TurnstileTest extends TestCase
{
    private function answering(callable $transport): Turnstile
    {
        return new Turnstile('site', 'secret', $transport);
    }

    public function test_a_transport_that_throws_counts_as_unreachable(): void
    {
        $t = $this->answering(function (): ?string { throw new \RuntimeException('socket closed'); });
        $this->assertSame(Turnstile::UNREACHABLE, $t->verify('tok', '203.0.113.9'));
    }

    public function test_a_missing_secret_counts_as_misconfigured(): void
    {
        $t = $this->answering(fn (): string => '{"success":false,"error-codes":["missing-input-secret"]}');
        $this->assertSame(Turnstile::MISCONFIGURED, $t->verify('tok', '203.0.113.9'));
    }

    public function test_a_success_flag_that_is_not_a_boolean_is_not_a_pass(): void
    {
        $t = $this->answering(fn (): string => '{"success":"true"}');
        $this->assertSame(Turnstile::UNREACHABLE, $t->verify('tok', '203.0.113.9'));
    }

    public function test_plausible_takes_up_to_2048_characters_and_nothing_empty(): void
    {
        $this->assertFalse(Turnstile::plausible(''));
        $this->assertTrue(Turnstile::plausible(str_repeat('a', 2048)));
        $this->assertFalse(Turnstile::plausible(str_repeat('a', 2049)));
    }
}
