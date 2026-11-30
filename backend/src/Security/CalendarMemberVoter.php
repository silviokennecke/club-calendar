<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Calendar;
use App\Entity\User;
use App\Permission\Scope;
use App\Permission\ScopeChecker;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Calendar rights by the role in the calendar's club (see {@see ClubMemberVoter}): CALENDAR_MEMBER (staff: viewer or above; a plain `member` is always denied),
 * CALENDAR_EDITOR (editor or admin) and CALENDAR_ADMIN (admin). A club member with a {@see CalendarMember} row for
 * the calendar also passes CALENDAR_MEMBER and CALENDAR_EDITOR (whatever the club role). CALENDAR_STAFF_EDITOR is
 * the editor role only (no row): for settings that a calendar member must not change, e.g. holiday calendars.
 *
 * @extends Voter<string, Calendar>
 */
class CalendarMemberVoter extends Voter
{
    public const string CALENDAR_MEMBER = 'CALENDAR_MEMBER';
    public const string CALENDAR_EDITOR = 'CALENDAR_EDITOR';
    public const string CALENDAR_ADMIN = 'CALENDAR_ADMIN';
    public const string CALENDAR_STAFF_EDITOR = 'CALENDAR_STAFF_EDITOR';

    private const array REQUIRED = [
        self::CALENDAR_MEMBER => Scope::CalendarRead,
        self::CALENDAR_EDITOR => Scope::CalendarEventsWrite,
        self::CALENDAR_STAFF_EDITOR => Scope::CalendarHolidaysManage,
    ];

    public function __construct(private readonly ScopeChecker $scopes)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return (isset(self::REQUIRED[$attribute]) || self::CALENDAR_ADMIN === $attribute) && $subject instanceof Calendar;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        // Transition mapping (see backend/AGENTS.md "Scope checker"): admin = manage calendars (club level).
        if (self::CALENDAR_ADMIN === $attribute) {
            return $this->scopes->hasClubScope($user, $subject->getClub(), Scope::ClubCalendarsManage);
        }

        return $this->scopes->hasCalendarScope($user, $subject, self::REQUIRED[$attribute]);
    }
}
