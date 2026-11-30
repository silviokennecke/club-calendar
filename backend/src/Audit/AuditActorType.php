<?php

declare(strict_types=1);

namespace App\Audit;

enum AuditActorType: string
{
    case User = 'user';
    case Mcp = 'mcp';
    case Cli = 'cli';
    case System = 'system';
    case Import = 'import';
}
