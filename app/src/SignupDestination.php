<?php // app/src/SignupDestination.php
namespace App;

/** The pages a visitor can be sent to once signing up or signing in is done.
 *  A request, a form and a stored token carry only the short key, never a URL,
 *  so nothing a visitor or an email link supplies can choose where the
 *  redirect goes. A site adds its own pages with the `signup_destinations`
 *  setting (key => path on this site). */
final class SignupDestination
{
    /** The story form, offered by "Post a Story". A site cannot re-point it. */
    private const BUILT_IN = ['post' => '/story/new'];
    private const KEY = '/\A[a-z0-9][a-z0-9-]{0,31}\z/';
    /** One leading slash, then printable ASCII without backslashes. */
    private const PATH = '#\A/(?!/)[\x21-\x5B\x5D-\x7E]*\z#';

    /** @param array<string, string> $paths */
    private function __construct(private array $paths) {}

    public static function fromConfig(mixed $configured): self
    {
        $paths = self::BUILT_IN;
        foreach (is_array($configured) ? $configured : [] as $key => $path) {
            if (preg_match(self::KEY, (string) $key) === 1 && is_string($path) && preg_match(self::PATH, $path) === 1) {
                $paths += [(string) $key => $path];
            }
        }
        return new self($paths);
    }

    /** The value itself when it names a listed page, else null. */
    public function key(mixed $raw): ?string
    {
        return is_string($raw) && isset($this->paths[$raw]) ? $raw : null;
    }

    public function path(?string $key): ?string
    {
        return $key === null ? null : ($this->paths[$key] ?? null);
    }
}
