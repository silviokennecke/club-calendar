<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Club;
use App\Entity\Resource;
use App\Entity\User;
use App\Exception\ApiProblemException;
use App\Permission\Scope;
use App\Permission\ScopeChecker;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Read side of the resource calendar: all events of the club at the resource's location, over ALL calendars of
 * the club including archived ones (they still occupy the place in the past), as plain array rows.
 * Needs `resource.calendar.read` on the resource, else 404 `resource_not_found` (a hidden resource's existence
 * is not leaked). With `resource.calendar.details` the items carry names and ids; drafts only of calendars where the
 * user has `calendar.drafts.read`. Without details only busy times.
 */
readonly class ResourceCalendarService
{
    public const CODE_NOT_FOUND = 'resource_not_found';

    public function __construct(
        private EntityManagerInterface $em,
        private ResourceAccess $access,
        private ScopeChecker $scopes,
    ) {
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function events(Club $club, string $id, User $user, array $query): array
    {
        $resource = $this->em->getRepository(Resource::class)->find($id);
        if (!$resource || $resource->getClub()->getId() !== $club->getId()
            || !$this->access->canReadCalendar($user, $resource)) {
            throw new ApiProblemException(404, 'Resource not found', self::CODE_NOT_FOUND);
        }
        $staff = $this->access->hasDetails($user, $resource);

        $from = Input::optionalDate($query['from'] ?? null, 'from') ?? throw Input::invalid('from', 'from is required');
        $to = Input::optionalDate($query['to'] ?? null, 'to') ?? throw Input::invalid('to', 'to is required');
        Input::assertDateRange($from, $to);
        Input::assertMaxRange($from, $to, EventService::LIST_MAX_RANGE_DAYS);
        $limit = Input::optionalInt($query['limit'] ?? null, 'limit', 1, EventService::LIST_MAX_LIMIT) ?? EventService::LIST_MAX_LIMIT;
        $offset = Input::optionalInt($query['offset'] ?? null, 'offset', 0, PHP_INT_MAX) ?? 0;

        $draftCalendars = $staff ? $this->draftCalendarIds($club, $user) : [];
        $where = ' FROM event e JOIN calendar cal ON cal.id = e.calendar_id JOIN club ON club.id = cal.club_id'
            .' WHERE e.type = \'event\' AND e.location_id = :loc AND e.date <= :to AND COALESCE(e.date_end, e.date) >= :from'
            .([] === $draftCalendars ? ' AND e.is_draft = 0' : ' AND (e.is_draft = 0 OR e.calendar_id IN (:draftCals))');
        $params = ['loc' => $resource->getLocation()->getId(), 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')];
        $types = [];
        if ([] !== $draftCalendars) {
            $params['draftCals'] = $draftCalendars;
            $types['draftCals'] = ArrayParameterType::STRING;
        }

        $conn = $this->em->getConnection();
        $total = (int) $conn->fetchOne('SELECT COUNT(*)'.$where, $params, $types);
        $rows = $conn->fetchAllAssociative(
            'SELECT e.id, e.name, e.calendar_id, cal.name AS calendar_name, e.date, e.date_end, e.time_begin, e.time_end,'
            .' e.is_all_day, e.is_draft, COALESCE(e.timezone, cal.timezone, club.timezone) AS tz'
            .$where.' ORDER BY e.date, e.time_begin, e.id LIMIT :limit OFFSET :offset',
            $params + ['limit' => $limit, 'offset' => $offset],
            $types + ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        );

        $items = [];
        foreach ($rows as $r) {
            $item = [
                'calendarName' => $r['calendar_name'],
                'date' => (string) $r['date'],
                'dateEnd' => null !== $r['date_end'] ? (string) $r['date_end'] : null,
                'timeBegin' => $r['time_begin'],
                'timeEnd' => $r['time_end'],
                'isAllDay' => (bool) $r['is_all_day'],
                'timezone' => $r['tz'],
            ];
            if ($staff) {
                $item = ['id' => $r['id'], 'name' => $r['name'], 'calendarId' => $r['calendar_id']] + $item + ['isDraft' => (bool) $r['is_draft']];
            }
            $items[] = $item;
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Calendars of the club on which the user may read drafts.
     *
     * @return list<string>
     */
    private function draftCalendarIds(Club $club, User $user): array
    {
        $effective = $this->scopes->effective($user, $club);
        $ids = $this->em->getConnection()->fetchFirstColumn('SELECT id FROM calendar WHERE club_id = ?', [$club->getId()]);

        return array_values(array_filter(array_map('strval', $ids), static fn (string $id) => $effective->hasCalendar($id, Scope::CalendarDraftsRead)));
    }
}
