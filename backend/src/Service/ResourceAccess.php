<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Resource;
use App\Entity\User;
use App\Permission\Scope;
use App\Permission\ScopeChecker;

/** Scope rules of resources: who sees one, who sees its calendar and in which detail. */
readonly class ResourceAccess
{
    public function __construct(private ScopeChecker $scopes)
    {
    }

    /** In the list: the calendar right on the resource or the club-wide management right (which gives no calendar access). */
    public function canSee(User $user, Resource $resource): bool
    {
        return $this->canReadCalendar($user, $resource)
            || $this->scopes->hasClubScope($user, $resource->getClub(), Scope::ClubResourcesManage);
    }

    public function canReadCalendar(User $user, Resource $resource): bool
    {
        return $this->scopes->hasResourceScope($user, $resource, Scope::ResourceCalendarRead);
    }

    /** Full list shape: management right or event details on the resource. */
    public function hasFullView(User $user, Resource $resource): bool
    {
        return $this->scopes->hasClubScope($user, $resource->getClub(), Scope::ClubResourcesManage)
            || $this->scopes->hasResourceScope($user, $resource, Scope::ResourceCalendarDetails);
    }

    public function hasDetails(User $user, Resource $resource): bool
    {
        return $this->scopes->hasResourceScope($user, $resource, Scope::ResourceCalendarDetails);
    }
}
