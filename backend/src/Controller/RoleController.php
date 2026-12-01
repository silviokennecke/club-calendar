<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Club;
use App\Permission\Scope;
use App\Security\CurrentUserResolver;
use App\Service\MemberRoleService;
use App\Service\RoleService;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Role management of a club; every route needs `club.permissions.manage`. */
class RoleController extends AbstractApiController
{
    public function __construct(
        private readonly RoleService $roles,
        private readonly MemberRoleService $memberRoles,
        private readonly CurrentUserResolver $userResolver,
    ) {
    }

    /** Static scope registry and the resolved scope sets of the system roles (any signed-in user). */
    #[Route('/api/permissions/scopes', methods: ['GET'])]
    public function registry(): JsonResponse
    {
        return new JsonResponse($this->roles->registry());
    }

    #[Route('/api/clubs/{clubId}/roles', methods: ['GET'])]
    public function list(#[MapEntity(id: 'clubId')] Club $club): JsonResponse
    {
        $this->requireScope(Scope::ClubPermissionsManage, $club);

        return new JsonResponse($this->roles->list($club));
    }

    #[Route('/api/clubs/{clubId}/roles', methods: ['POST'])]
    public function create(#[MapEntity(id: 'clubId')] Club $club, Request $request): JsonResponse
    {
        $this->requireScope(Scope::ClubPermissionsManage, $club);

        return new JsonResponse($this->roles->create($club, $this->decodeJson($request)), Response::HTTP_CREATED);
    }

    #[Route('/api/clubs/{clubId}/roles/{roleId}', methods: ['PATCH'])]
    public function rename(#[MapEntity(id: 'clubId')] Club $club, string $roleId, Request $request): JsonResponse
    {
        $this->requireScope(Scope::ClubPermissionsManage, $club);

        return new JsonResponse($this->roles->rename($club, $roleId, $this->decodeJson($request)));
    }

    #[Route('/api/clubs/{clubId}/roles/{roleId}/scopes', methods: ['PUT'])]
    public function replaceScopes(#[MapEntity(id: 'clubId')] Club $club, string $roleId, Request $request): JsonResponse
    {
        $this->requireScope(Scope::ClubPermissionsManage, $club);

        return new JsonResponse($this->roles->replaceScopes($club, $roleId, $this->decodeJson($request)));
    }

    #[Route('/api/clubs/{clubId}/roles/{roleId}', methods: ['DELETE'])]
    public function delete(#[MapEntity(id: 'clubId')] Club $club, string $roleId): JsonResponse
    {
        $this->requireScope(Scope::ClubPermissionsManage, $club);
        $this->roles->delete($club, $roleId);

        return new JsonResponse(['ok' => true]);
    }

    /** Replaces the stored roles of a member (`{roleIds: [...]}`; the implicit Member role may be listed). */
    #[Route('/api/clubs/{clubId}/members/{userId}/roles', methods: ['PUT'])]
    public function setMemberRoles(#[MapEntity(id: 'clubId')] Club $club, string $userId, Request $request): JsonResponse
    {
        $this->requireScope(Scope::ClubPermissionsManage, $club);
        $data = $this->decodeJson($request);

        return new JsonResponse($this->memberRoles->setRoles($club, $userId, $data['roleIds'] ?? null, $this->userResolver->resolve()));
    }
}
