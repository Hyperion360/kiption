<?php // tests/Support/SilentGate.php
namespace App\Tests\Support;

use App\Extension\ChapterGate;
use Kip\Database;

/** A gate with nothing to add: pages must not change at all. */
final class SilentGate implements ChapterGate
{
    public function sql(string $slot, string $alias): string { return ''; }
    public function mark(string $value): array { return ['badge' => '', 'words' => 0]; }
    public function slot(string $name, array $context): string { return ''; }
    public function redirect(string $slot, array $context): ?string { return null; }
    public function beforeDelete(Database $db, string $kind, int $id): void {}
}
