<?php // tests/SignupDestinationTest.php
namespace App\Tests;

use App\SignupDestination;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
final class SignupDestinationTest extends TestCase
{
    public function test_the_story_form_is_built_in(): void
    {
        $destinations = SignupDestination::fromConfig([]);
        $this->assertSame('post', $destinations->key('post'));
        $this->assertSame('/story/new', $destinations->path('post'));
    }

    public function test_a_site_can_add_its_own_local_pages(): void
    {
        $destinations = SignupDestination::fromConfig(['series' => '/series/new', 'named-list' => '/lists/new?from=signup']);
        $this->assertSame('/series/new', $destinations->path($destinations->key('series')));
        $this->assertSame('/lists/new?from=signup', $destinations->path('named-list'));
    }

    public function test_anything_not_listed_is_nothing(): void
    {
        $destinations = SignupDestination::fromConfig(['series' => '/series/new']);
        foreach (['', 'elsewhere', '/series/new', 'https://evil.test', '//evil.test', 'Series', "series\n"] as $raw) {
            $this->assertNull($destinations->key($raw), var_export($raw, true));
        }
        $this->assertNull($destinations->key(null));
        $this->assertNull($destinations->path(null));
        $this->assertNull($destinations->path('elsewhere'), 'a stored key that was later removed from the list');
    }

    /** @return iterable<string, array{mixed}> */
    public static function unsafePaths(): iterable
    {
        yield 'absolute URL' => ['https://evil.test/x'];
        yield 'protocol relative' => ['//evil.test'];
        yield 'backslash' => ['/\\evil.test'];
        yield 'relative' => ['story/new'];
        yield 'script scheme' => ['javascript:alert(1)'];
        yield 'header injection' => ["/a\r\nSet-Cookie: x=1"];
        yield 'trailing newline' => ["/a\n"];
        yield 'empty' => [''];
        yield 'not a string' => [['/a']];
    }

    #[DataProvider('unsafePaths')]
    public function test_a_configured_path_that_could_leave_the_site_is_ignored(mixed $path): void
    {
        $destinations = SignupDestination::fromConfig(['bad' => $path]);
        $this->assertNull($destinations->key('bad'));
        $this->assertNull($destinations->path('bad'));
    }

    public function test_bad_keys_and_a_non_list_setting_are_ignored_and_the_built_in_cannot_be_redirected(): void
    {
        $destinations = SignupDestination::fromConfig(['Bad Key' => '/a', str_repeat('k', 33) => '/a', 'post' => '/elsewhere']);
        $this->assertNull($destinations->key('Bad Key'));
        $this->assertNull($destinations->key(str_repeat('k', 33)));
        $this->assertSame('/story/new', $destinations->path('post'));
        $this->assertSame('/story/new', SignupDestination::fromConfig('nonsense')->path('post'));
    }
}
