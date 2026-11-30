<?php

declare(strict_types=1);

namespace App\Audit;

enum AuditSource: string
{
    case Rest = 'rest';
    case Mcp = 'mcp';
    case Cli = 'cli';
    case Scheduler = 'scheduler';
}
