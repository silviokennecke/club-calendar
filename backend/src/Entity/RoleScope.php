<?php

declare(strict_types=1);

namespace App\Entity;

use App\Permission\Scope;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * A scope granted by a role. entityId null = global; otherwise the id of the calendar or resource (by the
 * scope's level). Club scopes always have null. Not audited.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uq_role_scope', columns: ['role_id', 'scope', 'entity_id'])]
class RoleScope
{
    #[ORM\Id]
    #[ORM\Column(length: 36)]
    private string $id;

    #[ORM\ManyToOne(targetEntity: Role::class)]
    #[ORM\JoinColumn(name: 'role_id', nullable: false, onDelete: 'CASCADE')]
    private Role $role;

    #[ORM\Column(length: 40, enumType: Scope::class)]
    private Scope $scope;

    #[ORM\Column(length: 36, nullable: true)]
    private ?string $entityId;

    public function __construct(Role $role, Scope $scope, ?string $entityId = null)
    {
        $this->id = Uuid::v7()->toRfc4122();
        $this->role = $role;
        $this->scope = $scope;
        $this->entityId = $entityId;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getRole(): Role
    {
        return $this->role;
    }

    public function getScope(): Scope
    {
        return $this->scope;
    }

    public function getEntityId(): ?string
    {
        return $this->entityId;
    }
}
