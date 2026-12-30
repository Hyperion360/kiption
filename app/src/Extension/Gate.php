<?php // app/src/Extension/Gate.php
namespace App\Extension;

use Kip\Database;

/**
 * Loads the configured ChapterGate once at bootstrap (the Features precedent)
 * and keeps the call sites short. Without a gate every helper is a no-op: no
 * SQL is added and no markup is printed.
 */
final class Gate
{
    private static ?ChapterGate $gate = null;

    /** Fail closed: a named class that cannot load must stop the boot, never
     *  quietly serve gated chapters as ordinary ones. */
    public static function init(array $config): void
    {
        self::$gate = null;
        $class = $config['chapter_gate'] ?? null;
        if ($class === null || $class === '') return;
        if (!is_string($class) || !class_exists($class) || !is_subclass_of($class, ChapterGate::class)) {
            throw new \RuntimeException('chapter_gate: ' . (is_string($class) ? $class : get_debug_type($class))
                . ' cannot be loaded as ' . ChapterGate::class);
        }
        self::$gate = new $class($config);
    }

    public static function current(): ?ChapterGate
    {
        return self::$gate;
    }

    public static function reset(): void
    {
        self::$gate = null;
    }

    public static function restore(?ChapterGate $gate): void
    {
        self::$gate = $gate;
    }

    /** The gate's expression for this row, or ''. */
    public static function expr(string $slot, string $alias): string
    {
        return self::$gate?->sql($slot, $alias) ?? '';
    }

    /** ", (expr) AS name" for a SELECT list, or ''. */
    public static function column(string $slot, string $alias, string $name): string
    {
        $expr = self::expr($slot, $alias);
        return $expr === '' ? '' : ", ({$expr}) AS {$name}";
    }

    /** The mark for a fetched chapter row, or null when it is ordinary. */
    public static function mark(array $row): ?array
    {
        $value = $row['gate'] ?? null;
        return self::$gate === null || $value === null ? null : self::$gate->mark((string) $value);
    }

    public static function slot(string $name, array $context = []): string
    {
        return self::$gate?->slot($name, $context) ?? '';
    }

    public static function redirect(string $slot, array $context): ?string
    {
        return self::$gate?->redirect($slot, $context);
    }

    /** Where a queued row is reviewed instead of being approved here, or null.
     *  $value is the row's 'queue_story' or 'queue_chapter' column. */
    public static function approval(string $kind, int $id, mixed $value): ?string
    {
        return $value === null ? null : self::redirect('approve_' . $kind, ['id' => $id, 'value' => (string) $value]);
    }

    public static function beforeDelete(Database $db, string $kind, int $id): void
    {
        self::$gate?->beforeDelete($db, $kind, $id);
    }
}
