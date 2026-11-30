<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\Calendar\CreateCalendarDto;
use App\Entity\Calendar;
use App\Entity\Club;
use App\Enum\ClubRole;
use App\Permission\Scope;
use App\Security\ArchivedCalendarVoter;
use App\Security\CalendarMemberVoter;
use App\Security\ClubMemberVoter;
use App\Security\CurrentUserResolver;
use App\Service\CalendarMemberService;
use App\Service\CalendarService;
use App\Service\Input;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\Exception\ExceptionInterface as SerializerException;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[Route('/api/clubs/{clubId}/calendars')]
class CalendarController extends AbstractApiController
{
    public function __construct(
        private readonly CalendarService $calendarService,
        private readonly ValidatorInterface $validator,
        private readonly SerializerInterface $serializer,
        private readonly CurrentUserResolver $userResolver,
        private readonly CalendarMemberService $calendarMembers,
    ) {
    }

    /** Staff see all calendars; a plain member with calendar permissions only those. */
    #[Route('', methods: ['GET'])]
    #[IsGranted(ClubMemberVoter::CLUB_CALENDAR_ACCESS, subject: 'club')]
    public function list(#[MapEntity(id: 'clubId')] Club $club, Request $request): JsonResponse
    {
        $includeArchived = 'true' === $request->query->get('includeArchived');
        $user = $this->userResolver->resolve();
        $onlyIds = $this->calendarMembers->role($club, $user)?->atLeast(ClubRole::VIEWER) ? null : $this->calendarMembers->calendarIds($club, $user);

        return new JsonResponse($this->calendarService->listCalendars($club, $includeArchived, $onlyIds));
    }

    #[Route('', methods: ['POST'])]
    public function create(#[MapEntity(id: 'clubId')] Club $club, Request $request): JsonResponse
    {
        $this->requireScope(Scope::ClubCalendarsManage, $club);
        try {
            $dto = $this->serializer->deserialize($request->getContent(), CreateCalendarDto::class, 'json');
        } catch (SerializerException $e) {
            throw self::invalidJson('Invalid JSON body: '.$e->getMessage(), $e);
        }
        $this->validateDto($dto, $this->validator);

        return new JsonResponse(
            $this->calendarService->createCalendar($club, $dto->name, $dto->timezone),
            Response::HTTP_CREATED,
        );
    }

    #[Route('/{calendarId}', methods: ['GET'])]
    #[IsGranted(ClubMemberVoter::CLUB_CALENDAR_ACCESS, subject: 'club')]
    public function getOne(
        #[MapEntity(id: 'clubId')] Club $club,
        #[MapEntity(expr: 'repository.findByIdAndClubId(calendarId, clubId)')] Calendar $calendar,
    ): JsonResponse {
        $this->denyAccessUnlessGranted(CalendarMemberVoter::CALENDAR_MEMBER, $calendar);

        return new JsonResponse($this->calendarService->serializeCalendar($calendar));
    }

    // Archived calendars are read-only: renaming / changing the zone is denied (403). Deliberately NOT guarded:
    // DELETE, duplicate, archive and unarchive (an archived calendar may be deleted, copied and restored).
    #[Route('/{calendarId}', methods: ['PATCH'])]
    #[IsGranted(ArchivedCalendarVoter::NOT_ARCHIVED, subject: 'calendar')]
    public function update(
        #[MapEntity(id: 'clubId')] Club $club,
        #[MapEntity(expr: 'repository.findByIdAndClubId(calendarId, clubId)')] Calendar $calendar,
        Request $request,
    ): JsonResponse {
        $this->requireScope(Scope::CalendarSettingsEdit, $calendar);
        $data = $this->decodeJson($request);

        return new JsonResponse($this->calendarService->updateCalendar($calendar, $data));
    }

    #[Route('/{calendarId}', methods: ['DELETE'])]
    public function delete(
        #[MapEntity(id: 'clubId')] Club $club,
        #[MapEntity(expr: 'repository.findByIdAndClubId(calendarId, clubId)')] Calendar $calendar,
    ): JsonResponse {
        $this->requireScope(Scope::ClubCalendarsManage, $club);
        $this->calendarService->deleteCalendar($calendar);

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/{calendarId}/archive', methods: ['POST'])]
    public function archive(
        #[MapEntity(id: 'clubId')] Club $club,
        #[MapEntity(expr: 'repository.findByIdAndClubId(calendarId, clubId)')] Calendar $calendar,
    ): JsonResponse {
        $this->requireScope(Scope::ClubCalendarsManage, $club);

        return new JsonResponse($this->calendarService->archiveCalendar($calendar));
    }

    #[Route('/{calendarId}/unarchive', methods: ['POST'])]
    public function unarchive(
        #[MapEntity(id: 'clubId')] Club $club,
        #[MapEntity(expr: 'repository.findByIdAndClubId(calendarId, clubId)')] Calendar $calendar,
    ): JsonResponse {
        $this->requireScope(Scope::ClubCalendarsManage, $club);

        return new JsonResponse($this->calendarService->unarchiveCalendar($calendar));
    }

    #[Route('/{calendarId}/duplicate', methods: ['POST'])]
    public function duplicate(
        #[MapEntity(id: 'clubId')] Club $club,
        #[MapEntity(expr: 'repository.findByIdAndClubId(calendarId, clubId)')] Calendar $calendar,
        Request $request,
    ): JsonResponse {
        $this->requireScope(Scope::ClubCalendarsManage, $club);
        // Optional body {name}: the client sends the localized name of the copy
        $data = '' === trim($request->getContent()) ? [] : $this->decodeJson($request);
        $name = array_key_exists('name', $data) && null !== $data['name'] ? Input::string($data, 'name') : null;

        return new JsonResponse($this->calendarService->duplicateCalendar($calendar, $name), Response::HTTP_CREATED);
    }
}
