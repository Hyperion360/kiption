<?php // app/src/Turnstile.php
declare(strict_types=1);

namespace App;

/** The optional Cloudflare Turnstile check on the contact form. Off until the
 *  owner saves both a site key and a secret key on the settings board; with
 *  either missing the form carries no script and makes no outside request.
 *  The widget needs scripting, so when it is on a visitor with scripting off
 *  cannot send the form (the form says so). */
final class Turnstile
{
    public const FIELD = 'cf-turnstile-response';
    public const SCRIPT = 'https://challenges.cloudflare.com/turnstile/v0/api.js';
    private const VERIFY = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
    private const MAX_TOKEN = 2048;

    public const PASSED = 'passed';
    public const REJECTED = 'rejected';       // the visitor's token failed
    public const UNREACHABLE = 'unreachable'; // no answer, or one we could not read
    public const MISCONFIGURED = 'misconfigured'; // Cloudflare refused the secret key

    /** @param (callable(string $url, string $body): ?string)|null $transport answers the raw JSON body, or null on failure */
    public function __construct(private string $siteKey, private string $secret, private $transport = null) {}

    public static function fromSettings(mixed $transport = null): self
    {
        return new self(Settings::get('turnstile_site_key'), Settings::get('turnstile_secret'),
            \is_callable($transport) ? $transport : null);
    }

    public function on(): bool { return $this->siteKey !== '' && $this->secret !== ''; }

    public function siteKey(): string { return $this->siteKey; }

    /** Is the token worth an outside call? An empty or oversized token is refused here, for free. */
    public static function plausible(string $token): bool
    {
        return $token !== '' && \strlen($token) <= self::MAX_TOKEN;
    }

    /** One siteverify call. Tokens are single use, so call this once per submission. */
    public function verify(string $token, string $ip): string
    {
        $body = http_build_query(['secret' => $this->secret, 'response' => $token, 'remoteip' => $ip]);
        try {
            $raw = ($this->transport ?? $this->post(...))(self::VERIFY, $body);
        } catch (\Throwable) {
            $raw = null;
        }
        $json = \is_string($raw) ? json_decode($raw, true) : null;
        if (!\is_array($json) || !\is_bool($json['success'] ?? null)) return self::UNREACHABLE;
        if ($json['success'] === true) return self::PASSED;
        $codes = \is_array($json['error-codes'] ?? null) ? $json['error-codes'] : [];
        if (array_intersect(['missing-input-secret', 'invalid-input-secret'], $codes) !== []) return self::MISCONFIGURED;
        if (\in_array('internal-error', $codes, true)) return self::UNREACHABLE;
        return self::REJECTED;
    }

    /** The raw transport: one form-encoded POST, 5 seconds total, TLS verified. */
    private function post(string $url, string $body): ?string
    {
        $ctx = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => 'Content-Type: application/x-www-form-urlencoded',
            'content' => $body,
            'timeout' => 5,
            'ignore_errors' => true, // a 4xx body still carries the error codes
        ], 'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        $raw = @file_get_contents($url, false, $ctx);
        return $raw === false ? null : $raw;
    }
}
