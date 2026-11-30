<?php

declare(strict_types=1);

namespace App\Entity;

use App\Audit\AuditActorType;
use App\Audit\AuditSource;
use Doctrine\ORM\Mapping as ORM;

/**
 * Append-only audit row, written only by App\Audit\AuditRecorder (plain insert). No FK to club, calendar or the
 * audited entity, so entries survive deletions; the actor is cleared when the account is deleted. Not UpdateAudited.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'audit_entry')]
#[ORM\Index(name: 'idx_audit_club_occurred', columns: ['club_id', 'occurred_at'])]
#[ORM\Index(name: 'idx_audit_calendar', columns: ['calendar_id'])]
#[ORM\Index(name: 'idx_audit_entity', columns: ['entity_type', 'entity_id'])]
#[ORM\Index(name: 'idx_audit_occurred', columns: ['occurred_at'])]
#[ORM\Index(name: 'idx_audit_batch', columns: ['batch_id'])]
class AuditEntry
{
    #[ORM\Id]
    #[ORM\Column(length: 36)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $occurredAt;

    #[ORM\Column(length: 36, nullable: true)]
    private ?string $clubId = null;

    #[ORM\Column(length: 36, nullable: true)]
    private ?string $calendarId = null;

    #[ORM\Column(length: 40)]
    private string $entityType;

    #[ORM\Column(length: 36)]
    private string $entityId;

    #[ORM\Column(length: 60)]
    private string $action;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'actor_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $actor = null;

    #[ORM\Column(length: 10, enumType: AuditActorType::class)]
    private AuditActorType $actorType;

    #[ORM\Column(length: 36, nullable: true)]
    private ?string $batchId = null;

    #[ORM\Column(length: 10, enumType: AuditSource::class)]
    private AuditSource $source;

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $context = null;

    #[ORM\Column(type: 'smallint', options: ['unsigned' => true])]
    private int $schemaVersion = 1;

    private function __construct()
    {
    }

    public function getId(): string
    {
        return $this->id;
    }
}
