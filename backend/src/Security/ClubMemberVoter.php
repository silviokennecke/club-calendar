<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Club;
use App\Entity\User;
use App\Permission\Scope;
use App\Permission\ScopeChecker;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Club rights by role: CLUB_ANY_MEMBER (any role incl. plain `member`: only for the explicit allow-list), CLUB_MEMBER (staff, viewer or above: read), CLUB_EDITOR (editor or admin: change content),
 * CLUB_ADMIN (admin: manage the club, members, invitations, calendars and feeds). Non-members get 403 for all.
 * CLUB_CALENDAR_ACCESS (read-only club data for the calendar form: staff, or any member holding a CalendarMember row
 * in this club).
 *
 * @extends Voter<string, Club>
 */
class ClubMemberVoter extends Voter
{
    public const string CLUB_ANY_MEMBER = 'CLUB_ANY_MEMBER';
    public const string CLUB_MEMBER = 'CLUB_MEMBER';
    public const string CLUB_EDITOR = 'CLUB_EDITOR';
    public const string CLUB_ADMIN = 'CLUB_ADMIN';
    public const string CLUB_CALENDAR_ACCESS = 'CLUB_CALENDAR_ACCESS';
    /** Deleting the club: system role Admin only, no scope. */
    public const string CLUB_DELETE = 'CLUB_DELETE';

    private const array REQUIRED = [
        self::CLUB_ANY_MEMBER => null,
        self::CLUB_MEMBER => Scope::ClubMembersRead,
        self::CLUB_EDITOR => Scope::ClubLocationsManage,
        self::CLUB_ADMIN => Scope::ClubPermissionsManage,
        self::CLUB_CALENDAR_ACCESS => Scope::CalendarRead,
        self::CLUB_DELETE => null,
    ];

    public function __construct(private readonly ScopeChecker $scopes)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return \array_key_exists($attribute, self::REQUIRED) && $subject instanceof Club;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        $effective = $this->scopes->effective($user, $subject);
        if (self::CLUB_DELETE === $attribute) {
            return $effective->canDeleteClub();
        }
        $scope = self::REQUIRED[$attribute];
        if (null === $scope) {
            return $effective->isMember();
        }

        // Transition mapping (see backend/AGENTS.md "Scope checker"); club-level scopes stand in for the old roles.
        return self::CLUB_CALENDAR_ACCESS === $attribute ? $effective->hasAnyCalendar($scope) : $effective->hasClub($scope);
    }
}
