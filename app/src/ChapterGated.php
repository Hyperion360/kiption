<?php
namespace App;

/** The chapter gate took the chapter while its save was in flight; the save is rolled back. */
final class ChapterGated extends \RuntimeException
{
    public function __construct(public readonly string $url)
    {
        parent::__construct('chapter gated');
    }
}
