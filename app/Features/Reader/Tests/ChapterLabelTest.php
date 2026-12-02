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
            ['FIRST EPILOGUE: 1813 - 20, CHAPTER I', 'First Epilogue: 1813 - 20, Chapter I', ''],
            ['SECOND EPILOGUE, CHAPTER XII', 'Second Epilogue, Chapter XII', ''],
            ['First Epilogue Thoughts', '', 'First Epilogue Thoughts'],
            ['VOLUME I, CHAPTER VIII', 'Volume I, Chapter VIII', ''],
            ['ACT II, SCENE IV. A Street.', 'Act II, Scene IV', 'A Street'],
            ['Stave One: Marley’s Ghost', 'Stave One', 'Marley’s Ghost'],
            ['chapter iv. the attic', 'Chapter IV', 'the attic'],
            ['Chapter 5 - The Ball', 'Chapter 5', 'The Ball'],
            ['Chapter 1, In Which Pooh Goes Visiting', 'Chapter 1', 'In Which Pooh Goes Visiting'],
            ['Chapter VIII The Baker Street Irregulars', 'Chapter VIII', 'The Baker Street Irregulars'],
            ['Scene 3 - ', 'Scene 3', ''],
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
            ['   ', '', '   '],
            // a label word, then words that only look like a number after it
            ['Part I Am Not Afraid', '', 'Part I Am Not Afraid'],
            ['Letter I Never Sent', '', 'Letter I Never Sent'],
            ['Section 8 Housing', '', 'Section 8 Housing'],
            ['Chapter 1.5', '', 'Chapter 1.5'],
            ['Chapter 5-The Ball', '', 'Chapter 5-The Ball'],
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

    public function test_has_label_tells_a_labelled_title_from_a_plain_one(): void
    {
        $this->assertTrue(ChapterLabel::hasLabel('CHAPTER IV. THE LITTLE ATTIC ROOM'));
        $this->assertTrue(ChapterLabel::hasLabel('PART TWO, Chapter 1'));
        $this->assertFalse(ChapterLabel::hasLabel('Part I Am Not Afraid'));
        $this->assertFalse(ChapterLabel::hasLabel(''));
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

    public function test_the_end_line_names_the_chapter_in_the_books_own_words(): void
    {
        $this->assertSame('End of Chapter IV · THE LITTLE ATTIC ROOM', ChapterLabel::endLabel('CHAPTER IV. THE LITTLE ATTIC ROOM', 4));
        $this->assertSame('End of Part Two, Chapter 1', ChapterLabel::endLabel('PART TWO, Chapter 1', 7));
        $this->assertSame('End of Chapter II · Through', ChapterLabel::endLabel('Through', 2));
        $this->assertSame('End of Chapter II', ChapterLabel::endLabel('', 2));
    }

    public function test_the_next_link_leads_with_the_books_label(): void
    {
        $this->assertSame(['kicker' => 'Chapter V continues below', 'title' => 'THE GAME'], ChapterLabel::next('CHAPTER V. THE GAME', 5));
        $this->assertSame(['kicker' => 'Part Two, Chapter 1 continues below', 'title' => ''], ChapterLabel::next('PART TWO, Chapter 1', 7));
        $this->assertSame(['kicker' => 'Chapter III continues below', 'title' => 'Down'], ChapterLabel::next('Down', 3));
        $this->assertSame(['kicker' => 'Chapter III continues below', 'title' => 'Chapter 3'], ChapterLabel::next('', 3));
    }

    public function test_a_list_row_shows_the_text_and_never_repeats_the_label(): void
    {
        $this->assertSame('THE LITTLE ATTIC ROOM', ChapterLabel::name('CHAPTER IV. THE LITTLE ATTIC ROOM', 4));
        $this->assertSame('Part One, Chapter 1', ChapterLabel::name('PART ONE, Chapter 1', 7));
        $this->assertSame('Through', ChapterLabel::name('Through', 2));
        $this->assertSame('Chapter 2', ChapterLabel::name('', 2));
    }
}
