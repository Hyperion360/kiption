<?php // tests/GateChainTest.php
namespace App\Tests;

use App\Extension\Gate;
use App\Tests\Support\FakeGate;
use App\Tests\Support\SecondGate;
use App\Tests\Support\SilentGate;
use Kip\App;
use Kip\Database;
use Kip\Testing\TestClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** chapter_gate given as a list: several gates composed in order. */
final class GateChainTest extends TestCase
{
    private Database $db;

    protected function setUp(): void
    {
        FakeGate::reset();
        SecondGate::reset();
        Gate::reset();
        $this->db = new Database('sqlite::memory:');
        $this->db->query('CREATE TABLE c (id INTEGER PRIMARY KEY, title TEXT, slug TEXT, word_count INTEGER)');
        $this->db->query("INSERT INTO c VALUES (1, 'One', 'a', 1), (2, 'Early Two', 'b', 1), (3, 'Early Three', 'c', 1), (4, 'Four', 'd', 1)");
    }

    protected function tearDown(): void
    {
        Gate::reset();
        FakeGate::reset();
        SecondGate::reset();
    }

    private function chain(string ...$classes): void
    {
        Gate::init(['chapter_gate' => $classes === [] ? [FakeGate::class, SecondGate::class] : $classes]);
    }

    private function value(string $slot, int $id): ?string
    {
        $expr = Gate::expr($slot, 'c');
        return $this->db->one("SELECT ({$expr}) AS v FROM c WHERE id = ?", [$id])['v'];
    }

    public static function brokenLists(): array
    {
        return [
            'missing class second' => [[FakeGate::class, 'App\\Nope\\MissingGate']],
            'wrong interface' => [[\stdClass::class]],
            'empty name' => [[FakeGate::class, '']],
            'not a string' => [[FakeGate::class, null]],
            'keyed array' => [['paid' => FakeGate::class]],
        ];
    }

    #[DataProvider('brokenLists')]
    public function test_a_list_with_a_broken_entry_refuses_to_boot(array $list): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('chapter_gate');
        Gate::init(['chapter_gate' => $list]);
    }

    public function test_an_empty_list_is_no_gate_and_one_entry_is_that_gate(): void
    {
        Gate::init(['chapter_gate' => []]);
        $this->assertNull(Gate::current());
        $this->chain(FakeGate::class);
        $this->assertInstanceOf(FakeGate::class, Gate::current());
    }

    public function test_an_ordinary_chapter_stays_null_and_each_gate_gets_only_its_own_value(): void
    {
        $this->chain();
        $this->assertNull($this->value('chapter', 4));
        // Only the second gates chapter 1, only the first chapter 2, both chapter 3.
        $this->assertSame('SECONDBADGE <second:1>', Gate::mark(['gate' => $this->value('chapter', 1)])['badge']);
        $this->assertSame('GATEBADGE <tag:2>', Gate::mark(['gate' => $this->value('chapter', 2)])['badge']);
        $this->assertSame('GATEBADGE <tag:3>', Gate::mark(['gate' => $this->value('chapter', 3)])['badge']);
    }

    public function test_slots_print_in_order_with_their_own_values(): void
    {
        $this->chain();
        $this->assertSame('<span data-gate="story">story:a</span><i data-second="story">two:a</i>',
            Gate::slot('story', ['value' => $this->value('story', 1), 'slug' => 'a']));
        $this->assertSame('a', SecondGate::$seen['story']['slug']);
        $this->assertSame('<span data-gate="profile">profile:1</span><i data-second="profile">{&quot;u&quot;:1}</i>',
            Gate::slot('profile', ['value' => $this->value('profile', 1)]));
        $this->assertSame('<span data-gate="menu"></span><i data-second="menu"></i>', Gate::slot('menu', ['place' => 'sheet']));
        Gate::slot('editor', ['value' => $this->value('chapter', 1), 'note' => $this->value('editor', 1)]);
        $this->assertNull(FakeGate::$seen['editor']['value']);
        $this->assertSame('note:1', FakeGate::$seen['editor']['note']);
        $this->assertSame('second:1', SecondGate::$seen['editor']['value']);
        $this->assertSame('note2', SecondGate::$seen['editor']['note']);
        $this->assertSame('GATEFREE', Gate::slot('export_label'), 'the one plain-text slot takes the first answer');
    }

    public function test_the_first_redirect_wins_and_a_gate_that_holds_nothing_passes(): void
    {
        $this->chain();
        $this->assertSame('/gate/edit?v=tag%3A3', Gate::redirect('edit', ['value' => $this->value('chapter', 3)]));
        $this->chain(SecondGate::class, FakeGate::class);
        $this->assertSame('/second/edit/second:3', Gate::redirect('edit', ['value' => $this->value('chapter', 3)]));
        // The second has no value for chapter 2, so the first still answers.
        $this->assertSame('/gate/edit?v=tag%3A2', Gate::redirect('edit', ['value' => $this->value('chapter', 2)]));
        $this->assertNull($this->value('queue_story', 1), 'no gate holds it, so the queue may approve');
    }

    public function test_every_gate_sees_a_delete_in_order_and_any_may_refuse(): void
    {
        $this->chain();
        Gate::beforeDelete($this->db, 'story', 7);
        $this->assertSame([['story', 7]], FakeGate::$deleted);
        $this->assertSame(['delete:story:7'], SecondGate::$calls);
        SecondGate::$refuseDelete = true;
        $this->expectException(\RuntimeException::class);
        Gate::beforeDelete($this->db, 'story', 8);
    }

    public function test_write_as_passes_through_every_gate_that_has_it(): void
    {
        $this->chain(FakeGate::class, SecondGate::class, SilentGate::class);
        $result = Gate::writeAs($this->db, 5, function (): string {
            SecondGate::$calls[] = 'write';
            return 'done';
        });
        $this->assertSame('done', $result);
        $this->assertSame(['in:5', 'write', 'out'], SecondGate::$calls);
    }

    public function test_pages_carry_both_gates(): void
    {
        $path = \App\Tests\Support\SchemaTemplate::seededPath('kiption-chain-');
        $db = new Database('sqlite:' . $path);
        (new \Kip\Migrations\Migrator($db, \App\Tests\Support\AppLayout::migrations()))->migrate();
        $db->query("INSERT INTO stories (title, slug, summary, author_id, rating_id, validated, word_count) VALUES ('Gated', 'gx', 's.', 1, (SELECT id FROM ratings LIMIT 1), 1, 9)");
        $story = (int) $db->lastInsertId();
        foreach ([[1, 'One'], [2, 'Early Two']] as [$position, $title]) {
            $db->query("INSERT INTO chapters (story_id, position, title, content, validated, word_count) VALUES (?, ?, ?, 'Words.', 1, 3)", [$story, $position, $title]);
        }
        $config = ['app_dir' => dirname(__DIR__) . '/app', 'env' => 'prod', 'views' => dirname(__DIR__) . '/app/views',
            'db' => ['dsn' => 'sqlite:' . $path], 'log_db' => ['dsn' => 'sqlite::memory:'],
            'mail' => ['transport' => 'log', 'log_path' => sys_get_temp_dir() . '/kiption-chain.log', 'from' => 'noreply@kiption.test'],
            'uploads' => ['dir' => sys_get_temp_dir() . '/kiption-chain-upl']];
        \App\Settings::apply($config);
        \App\Features::init($db, []);
        try {
            $this->chain();
            $page = (new TestClient(new App($config)))->get('/story/view/gx')->body;
            $this->assertStringContainsString('SECONDBADGE &lt;second:', $page);
            $this->assertStringContainsString('GATEBADGE &lt;tag:', $page);
            $this->assertStringContainsString('data-gate="story">story:gx</span><i data-second="story">two:gx</i>', $page);
        } finally {
            \App\Features::reset();
            unset($db);
            @unlink($path); @unlink($path . '-wal'); @unlink($path . '-shm');
        }
    }
}
