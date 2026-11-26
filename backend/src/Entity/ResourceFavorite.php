<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * A user's personal favourite resource. Private to the user and not audited (like a join entity); a row for a
 * resource the user may no longer see is ignored on read.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uq_resource_favorite_user_resource', columns: ['user_id', 'resource_id'])]
#[ORM\Index(name: 'idx_resource_favorite_resource', columns: ['resource_id'])]
class ResourceFavorite
{
    #[ORM\Id]
    #[ORM\Column(length: 36)]
    private string $id;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\ManyToOne(targetEntity: Resource::class)]
    #[ORM\JoinColumn(name: 'resource_id', nullable: false, onDelete: 'CASCADE')]
    private Resource $resource;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(User $user, Resource $resource)
    {
        $this->id = Uuid::v7()->toRfc4122();
        $this->user = $user;
        $this->resource = $resource;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getResource(): Resource
    {
        return $this->resource;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
