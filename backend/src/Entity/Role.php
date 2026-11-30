<?php

declare(strict_types=1);

namespace App\Entity;

use App\Permission\SystemRole;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * A role: club null + systemKey = one of the four system roles (default scopes come from SystemRole::scopes(),
 * only entity additions are stored); club set = custom role of that club.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uq_role_club_name', columns: ['club_id', 'name'])]
#[ORM\UniqueConstraint(name: 'uq_role_system_key', columns: ['system_key'])]
class Role implements UpdateAudited
{
    use Trait\HasUpdateAudit;

    #[ORM\Id]
    #[ORM\Column(length: 36)]
    private string $id;

    #[ORM\ManyToOne(targetEntity: Club::class)]
    #[ORM\JoinColumn(name: 'club_id', nullable: true, onDelete: 'CASCADE')]
    private ?Club $club;

    #[ORM\Column(length: 60)]
    private string $name;

    #[ORM\Column(length: 10, nullable: true, enumType: SystemRole::class)]
    private ?SystemRole $systemKey;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(?Club $club, string $name, ?SystemRole $systemKey = null)
    {
        $this->id = $systemKey?->id() ?? Uuid::v7()->toRfc4122();
        $this->club = $club;
        $this->name = trim($name);
        $this->systemKey = $systemKey;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getClub(): ?Club
    {
        return $this->club;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = trim($name);

        return $this;
    }

    public function getSystemKey(): ?SystemRole
    {
        return $this->systemKey;
    }

    public function isSystem(): bool
    {
        return null !== $this->systemKey;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
