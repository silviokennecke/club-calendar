<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/** Assignment of a stored role to a club member. The system role Member is implicit and never stored. */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uq_club_user_role', columns: ['club_id', 'user_id', 'role_id'])]
#[ORM\Index(name: 'idx_club_user_role_role', columns: ['role_id'])]
class ClubUserRole
{
    #[ORM\Id]
    #[ORM\Column(length: 36)]
    private string $id;

    #[ORM\ManyToOne(targetEntity: ClubUser::class)]
    #[ORM\JoinColumn(name: 'club_id', referencedColumnName: 'club_id', nullable: false, onDelete: 'CASCADE')]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private ClubUser $clubUser;

    #[ORM\ManyToOne(targetEntity: Role::class)]
    #[ORM\JoinColumn(name: 'role_id', nullable: false, onDelete: 'CASCADE')]
    private Role $role;

    public function __construct(ClubUser $clubUser, Role $role)
    {
        $this->id = Uuid::v7()->toRfc4122();
        $this->clubUser = $clubUser;
        $this->role = $role;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getClubUser(): ClubUser
    {
        return $this->clubUser;
    }

    public function getRole(): Role
    {
        return $this->role;
    }
}
