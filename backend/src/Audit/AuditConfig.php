<?php

declare(strict_types=1);

namespace App\Audit;

/** AUDIT_RETENTION_DAYS: days to keep entries; 0 switches the audit log off (and the prune job deletes everything). */
final class AuditConfig
{
    private readonly int $retentionDays;

    public function __construct(string $retentionDays)
    {
        $value = trim($retentionDays);
        if (1 !== preg_match('/^\d{1,5}$/', $value)) {
            throw new \InvalidArgumentException(sprintf('AUDIT_RETENTION_DAYS must be an integer >= 0 (0 = audit log off), got "%s".', $retentionDays));
        }
        $this->retentionDays = (int) $value;
    }

    public function isEnabled(): bool
    {
        return $this->retentionDays > 0;
    }

    public function retentionDays(): int
    {
        return $this->retentionDays;
    }
}
