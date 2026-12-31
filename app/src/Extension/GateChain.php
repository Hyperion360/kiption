<?php // app/src/Extension/GateChain.php
namespace App\Extension;

use Kip\Database;

/**
 * Several gates as one, built when config['chapter_gate'] is a list. Each gate
 * sees only the values of its own SQL expressions: they travel together as one
 * JSON array per slot, NULL when every gate answered NULL. In list order:
 *
 *   mark()          the first gate with a value for the chapter
 *   slot()          every gate's HTML, joined; 'export_label' is plain text,
 *                   so the first gate with one names the export
 *   redirect()      the first URL. 'edit', 'approve_story' and
 *                   'approve_chapter' ask only the gates that have a value for
 *                   the row; 'new_chapter' asks all of them
 *   writeAs()       gates that declare it wrap the write, the first outermost
 *   audience()      the first gate that declares it and answers
 *   beforeDelete()  every gate; any one may throw to stop the delete
 */
final class GateChain implements ChapterGate
{
    /** @param list<ChapterGate> $gates */
    public function __construct(private readonly array $gates) {}

    public function sql(string $slot, string $alias): string
    {
        $exprs = array_map(static fn (ChapterGate $g): string => $g->sql($slot, $alias), $this->gates);
        if (implode('', $exprs) === '') return '';
        // || '' makes every answer plain text, so a gate's own JSON stays a string.
        $values = implode(', ', array_map(static fn (string $e): string => $e === '' ? 'NULL' : "({$e}) || ''", $exprs));
        $none = implode(', ', array_fill(0, count($exprs), 'NULL'));
        return "NULLIF(json_array({$values}), json_array({$none}))";
    }

    public function mark(string $value): array
    {
        foreach ($this->split($value) as $i => $own) {
            if ($own !== null) return $this->gates[$i]->mark($own);
        }
        return ['badge' => '', 'words' => 0];
    }

    public function slot(string $name, array $context): string
    {
        $html = '';
        foreach ($this->contexts($context) as $i => $own) {
            $part = $this->gates[$i]->slot($name, $own);
            if ($name === 'export_label' && $part !== '') return $part;
            $html .= $part;
        }
        return $html;
    }

    public function redirect(string $slot, array $context): ?string
    {
        $rowOnly = $slot === 'edit' || str_starts_with($slot, 'approve_');
        foreach ($this->contexts($context) as $i => $own) {
            if ($rowOnly && ($own['value'] ?? null) === null) continue;
            if (($to = $this->gates[$i]->redirect($slot, $own)) !== null) return $to;
        }
        return null;
    }

    public function writeAs(Database $db, int $actor, \Closure $write): mixed
    {
        foreach (array_reverse($this->gates) as $gate) {
            if (method_exists($gate, 'writeAs')) $write = static fn (): mixed => $gate->writeAs($db, $actor, $write);
        }
        return $write();
    }

    public function audience(array $context): ?array
    {
        foreach ($this->contexts($context) as $i => $own) {
            if (method_exists($this->gates[$i], 'audience') && ($audience = $this->gates[$i]->audience($own)) !== null) return $audience;
        }
        return null;
    }

    public function beforeDelete(Database $db, string $kind, int $id): void
    {
        foreach ($this->gates as $gate) $gate->beforeDelete($db, $kind, $id);
    }

    /** The caller's context once per gate, with that gate's 'value' and 'note'.
     *  @return list<array<string, mixed>> */
    private function contexts(array $context): array
    {
        $contexts = array_fill(0, count($this->gates), $context);
        foreach (['value', 'note'] as $key) {
            if (!isset($context[$key])) continue;
            foreach ($this->split((string) $context[$key]) as $i => $own) $contexts[$i][$key] = $own;
        }
        return $contexts;
    }

    /** @return list<?string> */
    private function split(string $value): array
    {
        $parts = json_decode($value, true);
        // Fail closed: a value this chain did not build must not read as ungated.
        if (!is_array($parts) || count($parts) !== count($this->gates)) throw new \RuntimeException('chapter_gate: unreadable value');
        return $parts;
    }
}
