<?php // tests/Support/SecondGate.php
namespace App\Tests\Support;

use App\Extension\ChapterGate;
use Kip\Database;

/** A second gate to compose with FakeGate: gates chapters titled "Early Three" or "One", holds "Waiting" rows. */
final class SecondGate implements ChapterGate
{
    /** @var list<string> */
    public static array $calls = [];
    public static bool $refuseDelete = false;
    /** @var array<string, array<string, mixed>> */
    public static array $seen = [];

    public function __construct(private array $config = []) {}

    public static function reset(): void
    {
        self::$calls = [];
        self::$seen = [];
        self::$refuseDelete = false;
    }

    public function sql(string $slot, string $alias): string
    {
        return match ($slot) {
            'chapter' => "CASE WHEN {$alias}.title IN ('One', 'Early Three') THEN 'second:' || {$alias}.id END",
            'story' => "'two:' || {$alias}.slug",
            // Not a string: a chain must still hand the text back.
            'profile' => "json_object('u', {$alias}.id)",
            'queue_story' => "CASE WHEN {$alias}.title LIKE 'Waiting%' THEN 'w' || {$alias}.id END",
            'editor' => "'note2'",
            default => 'NULL',
        };
    }

    public function mark(string $value): array
    {
        return ['badge' => 'SECONDBADGE <' . $value . '>', 'words' => 99];
    }

    public function slot(string $name, array $context): string
    {
        self::$seen[$name] = $context;
        if ($name === 'export_label') return 'SECONDFREE';
        return '<i data-second="' . $name . '">' . htmlspecialchars((string) ($context['value'] ?? ''), ENT_QUOTES) . '</i>';
    }

    public function redirect(string $slot, array $context): ?string
    {
        self::$seen['redirect_' . $slot] = $context;
        $value = $context['value'] ?? null;
        return $value === null ? null : '/second/' . $slot . '/' . $value;
    }

    public function writeAs(Database $db, int $actor, \Closure $write): mixed
    {
        self::$calls[] = 'in:' . $actor;
        $result = $write();
        self::$calls[] = 'out';
        return $result;
    }

    public function beforeDelete(Database $db, string $kind, int $id): void
    {
        if (self::$refuseDelete) throw new \RuntimeException('second gate refuses');
        self::$calls[] = "delete:{$kind}:{$id}";
    }
}
