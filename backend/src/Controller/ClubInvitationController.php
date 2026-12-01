<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\Club\InviteMemberDto;
use App\Entity\Club;
use App\Enum\ClubRole;
use App\Exception\ApiProblemException;
use App\Permission\ClubRoleReader;
use App\Permission\Scope;
use App\Security\AuthRateLimiter;
use App\Security\CurrentUserResolver;
use App\Service\ClubInvitationService;
use App\Service\ClubService;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\Exception\ExceptionInterface as SerializerException;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/** Invitations of a club (`club.members.invite`; roles above member also need `club.permissions.manage`). */
#[Route('/api/clubs/{clubId}/invitations')]
class ClubInvitationController extends AbstractApiController
{
    public function __construct(
        private readonly ClubInvitationService $invitations,
        private readonly CurrentUserResolver $userResolver,
        private readonly ValidatorInterface $validator,
        private readonly SerializerInterface $serializer,
        private readonly AuthRateLimiter $rateLimiter,
        private readonly ClubRoleReader $roleReader,
    ) {
    }

    #[Route('', methods: ['GET'])]
    public function list(#[MapEntity(id: 'clubId')] Club $club): JsonResponse
    {
        $this->requireScope(Scope::ClubMembersInvite, $club);

        return new JsonResponse($this->invitations->listForClub($club));
    }

    /** 204 for every valid address (unknown, registered, already a member, already invited): no enumeration. */
    #[Route('', methods: ['POST'])]
    public function invite(#[MapEntity(id: 'clubId')] Club $club, Request $request): JsonResponse
    {
        $this->requireScope(Scope::ClubMembersInvite, $club);
        $user = $this->userResolver->resolve();
        try {
            $dto = $this->serializer->deserialize($request->getContent(), InviteMemberDto::class, 'json');
        } catch (SerializerException $e) {
            throw self::invalidJson('Invalid JSON body: '.$e->getMessage(), $e);
        }
        $this->validateDto($dto, $this->validator);
        $canAssignRoles = $this->hasScope(Scope::ClubPermissionsManage, $club);
        $role = null === $dto->role ? ($canAssignRoles ? ClubRole::EDITOR : ClubRole::MEMBER) : ClubRole::from($dto->role);
        if (ClubRole::MEMBER !== $role && !$canAssignRoles) {
            throw new ApiProblemException(403, 'Only the role member can be invited without permission management', ClubService::FORBIDDEN_CODE);
        }
        if (ClubRole::ADMIN === $role && ClubRole::ADMIN !== $this->roleReader->role($club, $user)) {
            throw new ApiProblemException(403, 'Only admins can invite with the Admin role', ClubService::FORBIDDEN_CODE);
        }
        $this->rateLimiter->assertInvitationAllowed($user->getId(), $club->getId());
        $this->invitations->invite($club, $user, $dto->email, $role);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    /** Pending or expired; at most once per minute per invitation. */
    #[Route('/{invitationId}/resend', methods: ['POST'])]
    public function resend(#[MapEntity(id: 'clubId')] Club $club, string $invitationId): JsonResponse
    {
        $this->requireScope(Scope::ClubMembersInvite, $club);
        $user = $this->userResolver->resolve();
        $this->rateLimiter->assertInvitationResendAllowed($invitationId);
        $this->rateLimiter->assertInvitationAllowed($user->getId(), $club->getId());
        $this->invitations->resend($club, $user, $invitationId);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/{invitationId}', methods: ['DELETE'])]
    public function revoke(#[MapEntity(id: 'clubId')] Club $club, string $invitationId): JsonResponse
    {
        $this->requireScope(Scope::ClubMembersInvite, $club);
        $this->invitations->revoke($club, $invitationId);

        return new JsonResponse(['ok' => true]);
    }
}
