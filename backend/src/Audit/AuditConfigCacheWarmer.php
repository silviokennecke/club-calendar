<?php

declare(strict_types=1);

namespace App\Audit;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;

/** Not optional: an invalid AUDIT_RETENTION_DAYS fails cache:warmup. Logs one notice when the audit log is off. */
class AuditConfigCacheWarmer implements CacheWarmerInterface
{
    public function __construct(
        private readonly AuditConfig $config,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function isOptional(): bool
    {
        return false;
    }

    public function warmUp(string $cacheDir, ?string $buildDir = null): array
    {
        if (!$this->config->isEnabled()) {
            $this->logger->notice('AUDIT_RETENTION_DAYS=0: the audit log is off, role changes and confirmed double bookings are not recorded.');
        }

        return [];
    }
}
