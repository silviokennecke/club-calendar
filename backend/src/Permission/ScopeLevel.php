<?php

declare(strict_types=1);

namespace App\Permission;

enum ScopeLevel: string
{
    case Club = 'club';
    case Calendar = 'calendar';
    case Resource = 'resource';
}
