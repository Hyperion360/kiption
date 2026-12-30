<?php // tests/ChapterGateCssTest.php
namespace App\Tests;
use PHPUnit\Framework\TestCase;

// The styles a chapter gate's markup relies on. A gate prints its own HTML into
// public pages, so reader.css carries the classes it may use.
final class ChapterGateCssTest extends TestCase
{
    private static function css(): string
    {
        return (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(dirname(__DIR__) . '/public/assets/reader.css'));
    }

    /** @return list<array{string}> */
    public static function rules(): array
    {
        return [
            'panel follows the chapters' => ['~\.story-hero \.chapter-gate-panel\s*\{[^}]*order:\s*3~'],
            'panel has a tablet grid row' => ['~\.story-hero:has\(\.chapter-gate-panel\)\s*\{[^}]*grid-template-areas:[^;}]*"gate gate"~'],
            'tap-floor links at every width' => ['~\.site-main :is\(a, \.link-btn\)\.tap-floor:not\(\.btn\)\s*\{[^}]*min-height:\s*44px~'],
            'a primary link keeps its text colour' => ['~a\.btn\.btn-primary,\s*a\.btn\.btn-primary:hover\s*\{[^}]*color:\s*var\(--btn-ink\)~'],
            'a chapter badge takes its own line on phones' => ['~@media \(max-width:\s*767px\)\s*\{\s*\.chapter-list \.ch-title \.badge\s*\{[^}]*display:\s*block~'],
            'space stays under the last checkbox before a button' => ['~label:has\(> input:is\(\[type="checkbox"\], \[type="radio"\]\)\):has\(\+ :is\(button, p, div\)\)\s*\{[^}]*margin-block-end:\s*12px~'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('rules')]
    public function test_reader_css_carries_the_rule(string $pattern): void
    {
        $this->assertMatchesRegularExpression($pattern, self::css());
    }
}
