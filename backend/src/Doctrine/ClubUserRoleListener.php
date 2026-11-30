<?php

declare(strict_types=1);

namespace App\Doctrine;

use App\Entity\ClubUser;
use App\Entity\ClubUserRole;
use App\Entity\Role;
use App\Enum\ClubRole;
use App\Permission\SystemRole;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PreFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Writes ClubUser::setRole() into club_user_role: replaces only the system role row (admin/editor/viewer, member
 * = none) and leaves every other assigned role alone.
 */
#[AsDoctrineListener(event: Events::preFlush)]
#[AsDoctrineListener(event: Events::onFlush)]
final class ClubUserRoleListener
{
    public function preFlush(PreFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        foreach ($em->getUnitOfWork()->getIdentityMap()[ClubUser::class] ?? [] as $clubUser) {
            $this->apply($em, $clubUser, false);
        }
    }

    /** New members cascaded in during the flush were not visible to preFlush. */
    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        foreach ($em->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof ClubUser) {
                $this->apply($em, $entity, true);
            }
        }
    }

    private function apply(EntityManagerInterface $em, ClubUser $clubUser, bool $inFlush): void
    {
        $target = $clubUser->takePendingRole();
        if (null === $target) {
            return;
        }
        $wanted = ClubRole::MEMBER === $target ? null : $target->systemRole();
        $found = false;
        foreach ($clubUser->getRoleAssignments()->toArray() as $assignment) {
            $key = $assignment->getRole()->getSystemKey();
            if (null === $key || SystemRole::Member === $key) {
                continue;
            }
            if ($key === $wanted) {
                $found = true;
            } else {
                $clubUser->getRoleAssignments()->removeElement($assignment);
            }
        }
        if (null === $wanted || $found) {
            return;
        }
        $row = new ClubUserRole($clubUser, $em->getReference(Role::class, $wanted->id()));
        $clubUser->getRoleAssignments()->add($row);
        $em->persist($row);
        if ($inFlush) {
            $em->getUnitOfWork()->computeChangeSet($em->getClassMetadata(ClubUserRole::class), $row);
        }
    }
}
