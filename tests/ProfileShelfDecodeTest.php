<?php // tests/ProfileShelfDecodeTest.php
namespace App\Tests;
use App\Repositories\UserRepository;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/** The profile page reads its story and favorite shelves from one JSON
 *  column; decodeShelf turns that column into card rows plus a "more" flag. */
#[Small]
final class ProfileShelfDecodeTest extends TestCase
{
    public function test_a_missing_or_empty_shelf_has_no_cards_and_no_more_link(): void
    {
        $this->assertSame([[], false], UserRepository::decodeShelf(null, 6));
        $this->assertSame([[], false], UserRepository::decodeShelf('', 6));
        $this->assertSame([[], false], UserRepository::decodeShelf('[]', 6));
    }

    public function test_broken_json_reads_as_an_empty_shelf(): void
    {
        $this->assertSame([[], false], UserRepository::decodeShelf('[{"slug":', 6));
    }

    public function test_a_card_without_slug_or_title_is_skipped(): void
    {
        $json = json_encode([
            ['slug' => 'no-title'],
            ['title' => 'No Slug'],
            'not-a-card',
            ['slug' => 'the-glass-orchard', 'title' => 'The Glass Orchard'],
        ]);

        [$cards, $more] = UserRepository::decodeShelf($json, 6);

        $this->assertSame(['the-glass-orchard'], array_column($cards, 'slug'));
        $this->assertFalse($more);
    }

    public function test_absent_card_fields_get_typed_defaults(): void
    {
        [$cards] = UserRepository::decodeShelf('[{"slug":"harrowgate","title":"Harrowgate"}]', 6);

        $this->assertSame([
            'slug' => 'harrowgate', 'title' => 'Harrowgate', 'summary' => '',
            'completed' => 0, 'word_count' => 0, 'updated_at' => '', 'penname' => '',
            'rating_label' => null, 'comic_view' => null, 'fav_note' => '',
        ], $cards[0]);
    }

    public function test_one_card_past_the_page_size_turns_on_the_more_link(): void
    {
        $json = json_encode([
            ['slug' => 'a', 'title' => 'A'], ['slug' => 'b', 'title' => 'B'], ['slug' => 'c', 'title' => 'C'],
        ]);

        [$cards, $more] = UserRepository::decodeShelf($json, 2);

        $this->assertSame(['a', 'b'], array_column($cards, 'slug'));
        $this->assertTrue($more);
    }

    public function test_exactly_a_page_of_cards_has_no_more_link(): void
    {
        $json = json_encode([['slug' => 'a', 'title' => 'A'], ['slug' => 'b', 'title' => 'B']]);

        [$cards, $more] = UserRepository::decodeShelf($json, 2);

        $this->assertCount(2, $cards);
        $this->assertFalse($more);
    }

    public function test_a_page_size_below_one_still_shows_one_card(): void
    {
        $json = json_encode([['slug' => 'a', 'title' => 'A'], ['slug' => 'b', 'title' => 'B']]);

        [$cards, $more] = UserRepository::decodeShelf($json, 0);

        $this->assertSame(['a'], array_column($cards, 'slug'));
        $this->assertTrue($more);
    }
}
