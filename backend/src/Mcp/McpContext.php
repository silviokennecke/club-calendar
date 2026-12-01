<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Entity\Calendar;
use App\Entity\Club;
use App\Entity\McpGrant;
use App\Entity\User;
use App\Exception\ApiProblemException;
use App\OAuth\McpScope;
use App\OAuth\ResolvedAccessToken;
use App\Permission\Scope;
use App\Permission\ScopeChecker;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Exception\ToolCallException;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * The authenticated MCP caller of the current request, filled by {@see Security\McpAuthenticator} (kept on the
 * request, so no state survives into the next one). Every tool starts with requireScope() (OAuth ceiling) and a
 * scope check against the user's CURRENT effective scopes (ScopeChecker, same source as the REST voters), never
 * the token. A club without `club.mcp.access` or a calendar without `calendar.read` is "not found".
 */
class McpContext
{
    public const string ATTRIBUTE = '_mcp_access';

    public function __construct(
        private readonly RequestStack $requests,
        private readonly EntityManagerInterface $em,
        private readonly ScopeChecker $scopes,
    ) {
    }

    public function token(): ResolvedAccessToken
    {
        $token = $this->requests->getMainRequest()?->attributes->get(self::ATTRIBUTE);
        if (!$token instanceof ResolvedAccessToken) {
            throw new ToolCallException('Not authenticated.');
        }

        return $token;
    }

    public function user(): User
    {
        return $this->token()->user;
    }

    public function grant(): McpGrant
    {
        return $this->token()->grant;
    }

    /** @throws ToolCallException when the grant does not carry the scope (`mcp:write` implies `mcp:read`) */
    public function requireScope(McpScope $scope): void
    {
        $this->recordScope($scope);
        if (!$this->token()->allows($scope)) {
            throw new ToolCallException(sprintf('The connection lacks the "%s" scope.', $scope->value));
        }
    }

    /** The strongest scope a tool asked for in this request (`read`|`write`), for telemetry; null if none. */
    public function requiredScope(): ?string
    {
        $scope = $this->requests->getMainRequest()?->attributes->get('_mcp_required_scope');

        return \is_string($scope) ? $scope : null;
    }

    public function resetRequiredScope(): void
    {
        $this->requests->getMainRequest()?->attributes->remove('_mcp_required_scope');
    }

    private function recordScope(McpScope $scope): void
    {
        $attributes = $this->requests->getMainRequest()?->attributes;
        if (null !== $attributes && 'write' !== $attributes->get('_mcp_required_scope')) {
            $attributes->set('_mcp_required_scope', McpScope::Write === $scope ? 'write' : 'read');
        }
    }

    /**
     * Club access: the caller must be a member with `club.mcp.access`, else "Club not found." (same as an unknown
     * id). A missing business scope is a "Forbidden" error.
     *
     * @throws ToolCallException
     */
    public function club(string $id, ?Scope $scope = null): Club
    {
        $club = $this->em->find(Club::class, $id);
        if (null === $club || !$this->scopes->hasClubScope($this->user(), $club, Scope::ClubMcpAccess)) {
            throw new ToolCallException('Club not found.');
        }
        if (null !== $scope) {
            $this->requireClubScope($club, $scope);
        }

        return $club;
    }

    public function hasClubScope(Club $club, Scope $scope): bool
    {
        return $this->scopes->hasClubScope($this->user(), $club, $scope);
    }

    /** @throws ToolCallException */
    public function requireClubScope(Club $club, Scope $scope): void
    {
        if (!$this->scopes->hasClubScope($this->user(), $club, $scope)) {
            throw new ToolCallException(sprintf('Forbidden: this action needs the "%s" permission.', $scope->value));
        }
    }

    /**
     * Read access to the club's shared lists (locations, target groups): MCP access plus `calendar.read` on at least
     * one calendar of the club (like the REST voter CLUB_CALENDAR_ACCESS).
     */
    public function clubForCalendarAccess(string $id): Club
    {
        $club = $this->club($id);
        if (!$this->scopes->effective($this->user(), $club)->hasAnyCalendar(Scope::CalendarRead)) {
            throw new ToolCallException(sprintf('Forbidden: this action needs the "%s" permission.', Scope::CalendarRead->value));
        }

        return $club;
    }

    /**
     * Looks the calendar up and checks MCP access of its club and `calendar.read` (else "Calendar not found.", like
     * an unknown id), then the given scope (else "Forbidden").
     */
    public function calendar(string $id, Scope $scope = Scope::CalendarRead): Calendar
    {
        $calendar = $this->em->find(Calendar::class, $id);
        if (null === $calendar
            || !$this->scopes->hasClubScope($this->user(), $calendar->getClub(), Scope::ClubMcpAccess)
            || !$this->scopes->hasCalendarScope($this->user(), $calendar, Scope::CalendarRead)) {
            throw new ToolCallException('Calendar not found.');
        }
        $this->requireCalendarScope($calendar, $scope);

        return $calendar;
    }

    /** Like calendar(), for writes: an archived calendar is read-only (same rule as ArchivedCalendarVoter). */
    public function writableCalendar(string $id, Scope $scope): Calendar
    {
        $calendar = $this->calendar($id, $scope);
        if (null !== $calendar->getArchivedAt()) {
            throw new ToolCallException('Calendar is archived and read-only.');
        }

        return $calendar;
    }

    /** @throws ToolCallException */
    public function requireCalendarScope(Calendar $calendar, Scope $scope): void
    {
        if (!$this->hasCalendarScope($calendar, $scope)) {
            throw new ToolCallException(sprintf('Forbidden: this action needs the "%s" permission.', $scope->value));
        }
    }

    /** True when the caller currently holds the scope on the calendar (no exception, e.g. to decide whether drafts are visible). */
    public function hasCalendarScope(Calendar $calendar, Scope $scope): bool
    {
        return $this->scopes->hasCalendarScope($this->user(), $calendar, $scope);
    }

    /** @return list<string> ids of the club's calendars the caller may read */
    public function visibleCalendarIds(Club $club): array
    {
        return $this->visibleCalendarIdsOf($club->getId());
    }

    /** @return list<string> */
    public function visibleCalendarIdsOf(string $clubId): array
    {
        $effective = $this->scopes->effective($this->user(), $clubId);
        $ids = $this->em->getConnection()->fetchFirstColumn('SELECT id FROM calendar WHERE club_id = ?', [$clubId]);

        return array_values(array_filter(array_map('strval', $ids), static fn (string $id): bool => $effective->hasCalendar($id, Scope::CalendarRead)));
    }

    /** @return list<string> ids of the clubs where the caller is a member with `club.mcp.access` */
    public function accessibleClubIds(): array
    {
        $ids = $this->em->getConnection()->fetchFirstColumn('SELECT club_id FROM club_user WHERE user_id = ?', [$this->user()->getId()]);

        return array_values(array_filter(array_map('strval', $ids), fn (string $id): bool => $this->scopes->hasClubScope($this->user(), $id, Scope::ClubMcpAccess)));
    }

    /**
     * Runs a service call and turns the API's HTTP errors into tool errors (code and field kept in the message).
     *
     * @template T
     *
     * @param callable(): T $call
     *
     * @return T
     *
     * @throws ToolCallException
     */
    public function run(callable $call): mixed
    {
        try {
            return $call();
        } catch (ApiProblemException $e) {
            throw new ToolCallException(sprintf('%s [%s%s]', $e->getMessage(), $e->getErrorCode(), $e->getField() ? ', field '.$e->getField() : ''), 0, $e);
        } catch (HttpExceptionInterface $e) {
            throw new ToolCallException(404 === $e->getStatusCode() ? $e->getMessage() : sprintf('Request failed (%d).', $e->getStatusCode()), 0, $e);
        }
    }
}
