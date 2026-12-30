<?php // app/src/Repositories/StoryGate.php
namespace App\Repositories;

final class StoryGate
{
    /** SQL that is true when the viewer may see the title of the story row
     *  aliased $story: it is published, or the viewer is its author, one of
     *  its coauthors or an admin. Running a series or challenge that lists
     *  the story grants nothing. Soft-delete and members-only gates are the
     *  caller's. $viewer is one bound placeholder, or a user id column. */
    public static function visible(string $story, string $viewer = 'CAST(? AS INTEGER)'): string
    {
        return "({$story}.validated = 1 OR EXISTS (SELECT 1 FROM users gu WHERE gu.id = {$viewer}
                 AND (gu.role = 'admin' OR gu.id = {$story}.author_id
                      OR EXISTS (SELECT 1 FROM coauthors gc WHERE gc.story_id = {$story}.id AND gc.user_id = gu.id))))";
    }
}
