<?php

declare(strict_types=1);

namespace App\Permission;

/** Effective scopes of one user in one club (immutable result of ScopeChecker). */
final class EffectiveScopes
{
    /** @var list<string>|null */
    private ?array $calendarIds = null;
    /** @var list<string>|null */
    private ?array $resourceIds = null;

    /**
     * @param bool                               $member          user belongs to the club
     * @param array<string, true>                $club            scope values
     * @param array<string, true>                $calendarGlobal
     * @param array<string, array<string, true>> $calendarEntity  calendar id => scope values
     * @param array<string, true>                $resourceGlobal
     * @param array<string, array<string, true>> $resourceEntity
     * @param \Closure(): list<string>           $loadCalendarIds ids of all calendars of the club (lazy)
     * @param \Closure(): list<string>           $loadResourceIds
     */
    public function __construct(
        private readonly bool $member,
        private readonly array $club,
        private readonly array $calendarGlobal,
        private readonly array $calendarEntity,
        private readonly array $resourceGlobal,
        private readonly array $resourceEntity,
        private readonly \Closure $loadCalendarIds,
        private readonly \Closure $loadResourceIds,
        private readonly bool $canDeleteClub = false,
    ) {
    }

    public function isMember(): bool
    {
        return $this->member;
    }

    /** Deleting the club is a flag of the system role Admin, not a scope. */
    public function canDeleteClub(): bool
    {
        return $this->member && $this->canDeleteClub;
    }

    public function hasClub(Scope $scope): bool
    {
        return isset($this->club[$scope->value]);
    }

    public function hasCalendar(string $calendarId, Scope $scope): bool
    {
        if (!$this->member || ScopeLevel::Calendar !== $scope->level()) {
            return false;
        }
        if (!isset($this->calendarGlobal[$scope->value]) && !isset($this->calendarEntity[$calendarId][$scope->value])) {
            return false;
        }

        return \in_array($calendarId, $this->calendarIds(), true);
    }

    public function hasResource(string $resourceId, Scope $scope): bool
    {
        if (!$this->member || ScopeLevel::Resource !== $scope->level()) {
            return false;
        }
        if (!isset($this->resourceGlobal[$scope->value]) && !isset($this->resourceEntity[$resourceId][$scope->value])) {
            return false;
        }

        return \in_array($resourceId, $this->resourceIds(), true);
    }

    /** Scope on at least one calendar of the club (a global grant counts without loading the calendars). */
    public function hasAnyCalendar(Scope $scope): bool
    {
        if (!$this->member || ScopeLevel::Calendar !== $scope->level()) {
            return false;
        }
        if (isset($this->calendarGlobal[$scope->value])) {
            return true;
        }
        foreach ($this->calendarEntity as $calendarId => $scopes) {
            $calendarId = (string) $calendarId;
            if (isset($scopes[$scope->value]) && \in_array($calendarId, $this->calendarIds(), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Calendars of the club the scope applies to: null = all of them (global grant), else the ids with an entity entry.
     *
     * @return list<string>|null
     */
    public function calendarIdsWith(Scope $scope): ?array
    {
        if (!$this->member || ScopeLevel::Calendar !== $scope->level()) {
            return [];
        }
        if (isset($this->calendarGlobal[$scope->value])) {
            return null;
        }
        $ids = [];
        foreach ($this->calendarEntity as $calendarId => $scopes) {
            if (isset($scopes[$scope->value]) && \in_array((string) $calendarId, $this->calendarIds(), true)) {
                $ids[] = (string) $calendarId;
            }
        }

        return $ids;
    }

    /** @return list<string> */
    private function calendarIds(): array
    {
        return $this->calendarIds ??= ($this->loadCalendarIds)();
    }

    /** @return list<string> */
    private function resourceIds(): array
    {
        return $this->resourceIds ??= ($this->loadResourceIds)();
    }
}
