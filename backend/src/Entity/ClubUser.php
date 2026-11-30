<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\ClubRole;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class ClubUser implements UpdateAudited
{
    use Trait\HasUpdateAudit;

    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: Club::class, inversedBy: 'users')]
    #[ORM\JoinColumn(name: 'club_id', onDelete: 'CASCADE')]
    private Club $club;

    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: User::class, inversedBy: 'clubs')]
    #[ORM\JoinColumn(name: 'user_id', onDelete: 'CASCADE')]
    private User $user;

    /**
     * The calendar this member opened last in this club. A plain ID without foreign key: a deleted (or
     * moved) calendar is simply ignored when the value is read (see ClubService::listClubs).
     */
    #[ORM\Column(length: 36, nullable: true)]
    private ?string $lastCalendarId = null;

    /**
     * Role assignments (club_user_role): the only stored source of the member's system role. Member is implicit.
     *
     * @var Collection<int, ClubUserRole>
     */
    #[ORM\OneToMany(targetEntity: ClubUserRole::class, mappedBy: 'clubUser', cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $roleAssignments;

    /**
     * System role requested by setRole() and not yet written; ClubUserRoleListener turns it into the
     * club_user_role row on flush. The constructor default only keeps fixtures and tests working (full rights);
     * every production path sets the role explicitly.
     */
    private ?ClubRole $pendingRole = null;

    public function __construct()
    {
        $this->roleAssignments = new ArrayCollection();
        $this->pendingRole = ClubRole::ADMIN;
    }

    public function getClub(): Club
    {
        return $this->club;
    }

    public function setClub(Club $club): static
    {
        $this->club = $club;

        return $this;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function setUser(User $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function getLastCalendarId(): ?string
    {
        return $this->lastCalendarId;
    }

    public function setLastCalendarId(?string $lastCalendarId): static
    {
        $this->lastCalendarId = $lastCalendarId;

        return $this;
    }

    /** Highest system role (Member when there is no system role row). */
    public function getRole(): ClubRole
    {
        if (null !== $this->pendingRole) {
            return $this->pendingRole;
        }
        $best = ClubRole::MEMBER;
        foreach ($this->roleAssignments as $assignment) {
            $role = $assignment->getRole()->getSystemKey()?->clubRole();
            if (null !== $role && $role->level() > $best->level()) {
                $best = $role;
            }
        }

        return $best;
    }

    /** Replaces the system role only; other assigned roles stay. Written on the next flush. */
    public function setRole(ClubRole $role): static
    {
        $this->pendingRole = $role;

        return $this;
    }

    public function takePendingRole(): ?ClubRole
    {
        $role = $this->pendingRole;
        $this->pendingRole = null;

        return $role;
    }

    /** @return Collection<int, ClubUserRole> */
    public function getRoleAssignments(): Collection
    {
        return $this->roleAssignments;
    }
}
