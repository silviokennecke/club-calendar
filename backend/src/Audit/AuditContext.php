<?php

declare(strict_types=1);

namespace App\Audit;

use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Service\ResetInterface;

/** Per-request (reset between worker messages and CLI runs) settings that the recorder applies to every entry. */
final class AuditContext implements ResetInterface
{
    private ?string $batchId = null;
    private ?AuditSource $source = null;
    private ?AuditActorType $actorType = null;
    /** @var array<string, mixed> */
    private array $extra = [];

    /** Starts a batch: all entries recorded until reset() share the returned id (bulk, series, import). */
    public function beginBatch(): string
    {
        return $this->batchId = Uuid::v7()->toRfc4122();
    }

    public function batchId(): ?string
    {
        return $this->batchId;
    }

    public function setSource(?AuditSource $source): void
    {
        $this->source = $source;
    }

    public function source(): ?AuditSource
    {
        return $this->source;
    }

    public function setActorType(?AuditActorType $actorType): void
    {
        $this->actorType = $actorType;
    }

    public function actorType(): ?AuditActorType
    {
        return $this->actorType;
    }

    /** @param array<string, mixed> $extra merged into the context of every entry */
    public function addExtra(array $extra): void
    {
        $this->extra = $extra + $this->extra;
    }

    /** @return array<string, mixed> */
    public function extra(): array
    {
        return $this->extra;
    }

    public function reset(): void
    {
        $this->batchId = null;
        $this->source = null;
        $this->actorType = null;
        $this->extra = [];
    }
}
