<?php
namespace App;

/** How a story names its author when it was posted under a pseud. Pseuds are
 *  extra pen names, not anonymity: the byline always carries the account's pen
 *  name, as an OTW Archive's does. */
final class Pseud
{
    /** SQL for the byline: "Pseud (penname)", or the pen name alone. $user is
     *  the alias of the joined users row, $pseudId the pseud_id column. The
     *  owner check means a story that moved to another account (deletion,
     *  reassignment) never shows the old owner's pseud. Both arguments are
     *  fixed column names written in source, never input. */
    public static function byline(string $user, string $pseudId): string
    {
        return "COALESCE((SELECT pn.name || ' (' || {$user}.penname || ')' FROM pseuds pn
            WHERE pn.id = {$pseudId} AND pn.user_id = {$user}.id AND pn.name <> {$user}.penname COLLATE NOCASE), {$user}.penname)";
    }
}
