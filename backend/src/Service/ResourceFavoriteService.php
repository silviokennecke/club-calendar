<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Club;
use App\Entity\Resource;
use App\Entity\ResourceFavorite;
use App\Entity\User;
use App\Enum\ClubRole;
use App\Enum\ResourceVisibility;
use App\Exception\ApiProblemException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Personal favourites of resources, per user and club. Visible resources = the ones of the resource list:
 * staff (viewer+) all, a plain member only `members` ones; everything else is 404 `resource_not_found`.
 */
readonly class ResourceFavoriteService
{
    public function __construct(
        private EntityManagerInterface $em,
        private ResourceCalendarService $access,
    ) {
    }

    public function add(Club $club, string $resourceId, User $user): void
    {
        $resource = $this->visibleResource($club, $resourceId, $user);
        $repo = $this->em->getRepository(ResourceFavorite::class);
        if (null !== $repo->findOneBy(['user' => $user, 'resource' => $resource])) {
            return;
        }

        $count = (int) $this->em->createQuery('SELECT COUNT(f.id) FROM '.ResourceFavorite::class.' f JOIN f.resource r WHERE f.user = :user AND r.club = :club')
            ->setParameter('user', $user)->setParameter('club', $club)->getSingleScalarResult();
        $limit = Quota::LIMITS[Quota::RESOURCE_FAVORITES_PER_USER_AND_CLUB];
        if ($count + 1 > $limit) {
            throw new ApiProblemException(422, sprintf('Limit reached: at most %d %s', $limit, Quota::RESOURCE_FAVORITES_PER_USER_AND_CLUB), Quota::CODE, null, [], null, ['resource' => Quota::RESOURCE_FAVORITES_PER_USER_AND_CLUB, 'limit' => $limit]);
        }

        try {
            $this->em->persist(new ResourceFavorite($user, $resource));
            $this->em->flush();
        } catch (UniqueConstraintViolationException) {
            // a parallel request made the same favourite: idempotent
        }
    }

    public function remove(Club $club, string $resourceId, User $user): void
    {
        $resource = $this->visibleResource($club, $resourceId, $user);
        $this->em->createQuery('DELETE FROM '.ResourceFavorite::class.' f WHERE f.user = :user AND f.resource = :resource')
            ->setParameter('user', $user)->setParameter('resource', $resource)->execute();
    }

    /**
     * Ids of the user's favourite resources in the club (one query); the caller only looks up resources it may show.
     *
     * @return array<string, true>
     */
    public function idsOf(Club $club, User $user): array
    {
        $rows = $this->em->createQuery('SELECT IDENTITY(f.resource) AS id FROM '.ResourceFavorite::class.' f JOIN f.resource r WHERE f.user = :user AND r.club = :club')
            ->setParameter('user', $user)->setParameter('club', $club)->getScalarResult();

        return array_fill_keys(array_column($rows, 'id'), true);
    }

    public function removeAllOfUserInClub(Club $club, User $user): void
    {
        $this->em->createQuery('DELETE FROM '.ResourceFavorite::class.' f WHERE f.user = :user AND f.resource IN (SELECT r.id FROM '.Resource::class.' r WHERE r.club = :club)')
            ->setParameter('user', $user)->setParameter('club', $club)->execute();
    }

    private function visibleResource(Club $club, string $id, User $user): Resource
    {
        $role = $this->access->role($club, $user);
        $staff = null !== $role && $role->atLeast(ClubRole::VIEWER);
        $resource = $this->em->getRepository(Resource::class)->find($id);
        if (!$resource || $resource->getClub()->getId() !== $club->getId()
            || (!$staff && ResourceVisibility::MEMBERS !== $resource->getVisibility())) {
            throw new ApiProblemException(404, 'Resource not found', ResourceCalendarService::CODE_NOT_FOUND);
        }

        return $resource;
    }
}
