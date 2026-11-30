<?php

declare(strict_types=1);

namespace App\Audit;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/** Deletes entries older than the retention; with retention 0 (audit log off) it deletes every entry. */
class AuditPruner
{
    public const int BATCH = 5000;

    public function __construct(
        private readonly Connection $connection,
        private readonly AuditConfig $config,
        private readonly ClockInterface $clock,
    ) {
    }

    public function prune(): int
    {
        if ($this->config->isEnabled()) {
            $before = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->modify('-'.$this->config->retentionDays().' days')->format('Y-m-d H:i:s');
            $sql = 'DELETE FROM audit_entry WHERE occurred_at < ? LIMIT '.self::BATCH;
            $params = [$before];
        } else {
            $sql = 'DELETE FROM audit_entry LIMIT '.self::BATCH;
            $params = [];
        }

        $total = 0;
        do {
            $deleted = (int) $this->connection->executeStatement($sql, $params);
            $total += $deleted;
        } while (self::BATCH === $deleted);

        return $total;
    }
}
