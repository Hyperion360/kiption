<?php // app/Features/Reader/Tests/ChapterLabelTest.php
namespace App\Features\Reader\Tests;
use PHPUnit\Framework\Attributes\Small;
use App\Features\Reader\ChapterLabel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// A chapter title that opens with its own label ("CHAPTER IV. THE LITTLE
// ATTIC ROOM") printed that label twice in the reader: once as the kicker
// built from the chapter's position, once inside the heading. The split
// hands the book's own label to the kicker and the rest to the heading.
// The shapes below are the ones the public domain classics carry.
#[Small]
final class ChapterLabelTest extends TestCase
{
    /** @return list<array{0: string, 1: string, 2: string}> title, label, text */
    public static function titles(): array
    {
        return [
            ['CHAPTER IV. THE LITTLE ATTIC ROOM', 'Chapter IV', 'THE LITTLE ATTIC ROOM'],
            ['CHAPTER I. Looking-Glass House', 'Chapter I', 'Looking-Glass House'],
            ['CHAPTER I—M. MYRIEL', 'Chapter I', 'M. MYRIEL'],
            ['CHAPTER III I FORM MY RESOLUTION', 'Chapter III', 'I FORM MY RESOLUTION'],
            ['CHAPTER I. THE GRAND HALL.', 'Chapter I', 'THE GRAND HALL'],
            ['Chapter 5: The Ball', 'Chapter 5', 'The Ball'],
            ['CHAPTER XL', 'Chapter XL', ''],
            ['PART ONE, Chapter 1', 'Part One, Chapter 1', ''],
            ['BOOK ONE: 1805, CHAPTER I', 'Book One: 1805, Chapter I', ''],
            ['BOOK FIVE: 1806 - 07, CHAPTER I', 'Book Five: 1806 - 07, Chapter I', ''],
            ['PART I, II.', 'Part I, II', ''],
            ['VOLUME I, CHAPTER VIII', 'Volume I, Chapter VIII', ''],
            ['ACT II, SCENE IV. A Street.', 'Act II, Scene IV', 'A Street'],
            ['Stave One: Marley’s Ghost', 'Stave One', 'Marley’s Ghost'],
            // no label: the title is left whole
            ['Through', '', 'Through'],
            ['PREFACE.', '', 'PREFACE.'],
            ['LETTER TO M. DAELLI', '', 'LETTER TO M. DAELLI'],
            ['Chapterhouse Dune', '', 'Chapterhouse Dune'],
            ['Chapter Idle Thoughts', '', 'Chapter Idle Thoughts'],
            ['Part Ivy, Part Oak', '', 'Part Ivy, Part Oak'],
            ['The Last Chapter', '', 'The Last Chapter'],
            ['Chapter Mix Tape', '', 'Chapter Mix Tape'],
            ['', '', ''],
            // an abbreviation keeps its period
            ['CHAPTER TEN THE P.C. AND P.O.', 'Chapter Ten', 'THE P.C. AND P.O.'],
            ['CHAPTER II. A VISIT TO ST. JOHN ST.', 'Chapter II', 'A VISIT TO ST. JOHN ST.'],
        ];
    }

    #[DataProvider('titles')]
    public function test_a_title_splits_into_its_own_label_and_text(string $title, string $label, string $text): void
    {
        $this->assertSame(['label' => $label, 'text' => $text], ChapterLabel::split($title));
    }

    public function test_the_bar_line_joins_label_and_text_and_falls_back_to_the_position(): void
    {
        $this->assertSame('Chapter IV · THE LITTLE ATTIC ROOM', ChapterLabel::line('CHAPTER IV. THE LITTLE ATTIC ROOM', 4));
        $this->assertSame('Part One, Chapter 1', ChapterLabel::line('PART ONE, Chapter 1', 7));
        $this->assertSame('II · Through', ChapterLabel::line('Through', 2));
        $this->assertSame('Chapter II', ChapterLabel::line('', 2));
    }

    public function test_the_kicker_carries_the_label_once(): void
    {
        $this->assertSame('Chapter IV', ChapterLabel::kicker('CHAPTER IV. THE LITTLE ATTIC ROOM', 4));
        $this->assertSame('', ChapterLabel::kicker('CHAPTER XL', 40), 'a bare label is the heading itself');
        $this->assertSame('Chapter II', ChapterLabel::kicker('Through', 2));
        $this->assertSame('Chapter II', ChapterLabel::kicker('', 2));
    }

    public function test_a_list_row_shows_the_text_and_never_repeats_the_label(): void
    {
        $this->assertSame('THE LITTLE ATTIC ROOM', ChapterLabel::name('CHAPTER IV. THE LITTLE ATTIC ROOM', 4));
        $this->assertSame('Part One, Chapter 1', ChapterLabel::name('PART ONE, Chapter 1', 7));
        $this->assertSame('Through', ChapterLabel::name('Through', 2));
        $this->assertSame('Chapter 2', ChapterLabel::name('', 2));
    }
}
