<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Club;
use App\Permission\Scope;
use App\Security\ClubMemberVoter;
use App\Service\TargetGroupService;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/clubs/{clubId}/target-groups')]
class TargetGroupController extends AbstractApiController
{
    public function __construct(
        private readonly TargetGroupService $targetGroupService,
    ) {
    }

    #[Route('', methods: ['GET'])]
    #[IsGranted(ClubMemberVoter::CLUB_CALENDAR_ACCESS, subject: 'club')]
    public function list(#[MapEntity(id: 'clubId')] Club $club): JsonResponse
    {
        return new JsonResponse($this->targetGroupService->list($club));
    }

    #[Route('', methods: ['POST'])]
    public function create(#[MapEntity(id: 'clubId')] Club $club, Request $request): JsonResponse
    {
        $this->requireScope(Scope::ClubGroupsManage, $club);
        $data = $this->decodeJson($request);

        return new JsonResponse($this->targetGroupService->create($club, $data), Response::HTTP_CREATED);
    }

    #[Route('/{id}', methods: ['PATCH'])]
    public function update(#[MapEntity(id: 'clubId')] Club $club, string $id, Request $request): JsonResponse
    {
        $this->requireScope(Scope::ClubGroupsManage, $club);
        $data = $this->decodeJson($request);

        return new JsonResponse($this->targetGroupService->update($id, $club, $data));
    }

    #[Route('/{id}', methods: ['DELETE'])]
    public function delete(#[MapEntity(id: 'clubId')] Club $club, string $id): JsonResponse
    {
        $this->requireScope(Scope::ClubGroupsManage, $club);
        $this->targetGroupService->delete($id, $club);

        return new JsonResponse(['ok' => true]);
    }
}
