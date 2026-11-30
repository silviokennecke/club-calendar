<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Calendar;
use App\Entity\Club;
use App\Entity\Resource;
use App\Entity\User;
use App\Permission\Scope;
use App\Permission\ScopeChecker;
use App\Permission\ScopeLevel;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Generic scope check: attribute `scope:<scope value>` (see {@see self::attribute()}), subject Club, Calendar or
 * Resource. The club is derived from the subject; the scope's level decides how it is evaluated (club scope: club
 * of the subject, calendar/resource scope: that very calendar/resource incl. per-entity grants).
 *
 * @extends Voter<string, Club|Calendar|resource>
 */
class ScopeVoter extends Voter
{
    public const string PREFIX = 'scope:';

    public function __construct(private readonly ScopeChecker $scopes)
    {
    }

    public static function attribute(Scope $scope): string
    {
        return self::PREFIX.$scope->value;
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return str_starts_with($attribute, self::PREFIX)
            && ($subject instanceof Club || $subject instanceof Calendar || $subject instanceof Resource);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        $scope = Scope::tryFrom(substr($attribute, \strlen(self::PREFIX)));
        if (!$user instanceof User || null === $scope) {
            return false;
        }

        return match ($scope->level()) {
            ScopeLevel::Club => $this->scopes->hasClubScope($user, $subject instanceof Club ? $subject : $subject->getClub(), $scope),
            ScopeLevel::Calendar => $subject instanceof Calendar && $this->scopes->hasCalendarScope($user, $subject, $scope),
            ScopeLevel::Resource => $subject instanceof Resource && $this->scopes->hasResourceScope($user, $subject, $scope),
        };
    }
}
