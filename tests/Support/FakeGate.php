<?php // tests/Support/FakeGate.php
namespace App\Tests\Support;

use App\Extension\ChapterGate;
use Kip\Database;

/** A stand-in gate: chapters whose title starts "Early" are gated, and so is one counting 777 words, which gates
 *  a chapter without changing anything its revision covers. */
final class FakeGate implements ChapterGate
{
    /** @var list<array{0: string, 1: int}> */
    public static array $deleted = [];
    public static bool $refuseDelete = false;
    /** The review screen has been passed: the queue's approval goes through. */
    public static bool $reviewed = false;
    /** @var list<int> who each wrapped cover or rating write was made by */
    public static array $writers = [];
    /** This gate has its own readers for the chapter in the editor. */
    public static bool $audience = false;
    /** @var list<array{0: int, 1: bool}> each save it was told about: chapter, held back */
    public static array $held = [];
    /** Runs before (true) and after (false) each wrapped write. */
    public static ?\Closure $around = null;

    /** @var array<string, array<string, mixed>> the last context per slot */
    public static array $seen = [];

    public function __construct(private array $config = []) {}

    public static function reset(): void
    {
        self::$deleted = [];
        self::$refuseDelete = false;
        self::$around = null;
        self::$reviewed = false;
        self::$seen = [];
        self::$writers = [];
        self::$audience = false;
        self::$held = [];
    }

    public function sql(string $slot, string $alias): string
    {
        return match ($slot) {
            'chapter' => "CASE WHEN {$alias}.title LIKE 'Early%' OR {$alias}.word_count = 777 THEN 'tag:' || {$alias}.id END",
            'story' => "'story:' || {$alias}.slug",
            'editor' => "'note:' || {$alias}.id",
            'profile' => "'profile:' || {$alias}.id",
            'queue' => "(SELECT 'queue:' || COUNT(*) FROM chapters qc WHERE qc.title LIKE 'Early%')",
            'queue_story' => "CASE WHEN {$alias}.title LIKE 'Held%' THEN 's' || {$alias}.id END",
            'queue_chapter' => "CASE WHEN {$alias}.title LIKE 'Early%' THEN 'c' || {$alias}.id END",
            default => '',
        };
    }

    public function audience(array $context): ?array
    {
        self::$seen['audience'] = $context;
        if (!self::$audience) return null;
        return ['label' => 'Club Members First', 'hint' => 'Members read it before anyone.', 'button' => 'Choose a Date',
            'saved' => static function (Database $db, int $chapterId, bool $held): string {
                self::$held[] = [$chapterId, $held];
                return '/gate/next/' . $chapterId;
            }];
    }

    public function writeAs(Database $db, int $actor, \Closure $write): mixed
    {
        self::$writers[] = $actor;
        if (self::$around !== null) (self::$around)($db, true);
        try {
            return $write();
        } finally {
            if (self::$around !== null) (self::$around)($db, false);
        }
    }

    public function mark(string $value): array
    {
        return ['badge' => 'GATEBADGE <' . $value . '>', 'words' => 4321];
    }

    public function slot(string $name, array $context): string
    {
        self::$seen[$name] = $context;
        if ($name === 'export_label') return 'GATEFREE';
        return '<span data-gate="' . $name . '">' . htmlspecialchars((string) ($context['value'] ?? ''), ENT_QUOTES) . '</span>';
    }

    public function redirect(string $slot, array $context): ?string
    {
        self::$seen['redirect_' . $slot] = $context;
        if ($slot === 'edit') return '/gate/edit?v=' . rawurlencode((string) $context['value']);
        if ($slot === 'new_chapter' && !isset($context['query']['answered'])) return '/gate/new/' . $context['slug'];
        if (str_starts_with($slot, 'approve_') && !self::$reviewed) return '/gate/review/' . $context['value'];
        return null;
    }

    public function beforeDelete(Database $db, string $kind, int $id): void
    {
        if (self::$refuseDelete) throw new \RuntimeException('gate refuses this delete');
        self::$deleted[] = [$kind, $id];
    }
}
