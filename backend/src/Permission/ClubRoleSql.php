<?php

declare(strict_types=1);

namespace App\Permission;

/** SQL fragment: the highest system role of a club_user row, as the legacy role string. */
final class ClubRoleSql
{
    /** @param string $alias alias of the club_user table in the query */
    public static function expr(string $alias = 'cu'): string
    {
        $when = '';
        foreach ([SystemRole::Admin, SystemRole::Editor, SystemRole::Viewer] as $role) {
            $when .= sprintf(
                " WHEN EXISTS (SELECT 1 FROM club_user_role r_%1\$s WHERE r_%1\$s.club_id = %2\$s.club_id AND r_%1\$s.user_id = %2\$s.user_id AND r_%1\$s.role_id = '%3\$s') THEN '%1\$s'",
                $role->value,
                $alias,
                $role->id(),
            );
        }

        return 'CASE'.$when." ELSE 'member' END";
    }
}
