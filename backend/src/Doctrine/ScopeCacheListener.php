<?php

declare(strict_types=1);

namespace App\Doctrine;

use App\Entity\Calendar;
use App\Entity\CalendarMember;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\ClubUserRole;
use App\Entity\Resource;
use App\Entity\Role;
use App\Entity\RoleScope;
use App\Permission\ScopeChecker;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Drops the ScopeChecker cache after a flush that touched membership, role or calendar/resource rows, so rights
 * checked later in the same request see the change. Bulk DQL/SQL (not seen here) must call ScopeChecker::reset().
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class ScopeCacheListener
{
    private const array RELEVANT = [ClubUser::class, ClubUserRole::class, CalendarMember::class, Calendar::class, Role::class, RoleScope::class, Resource::class, Club::class];

    private bool $dirty = false;

    public function __construct(private readonly ScopeChecker $scopes)
    {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $uow = $args->getObjectManager()->getUnitOfWork();
        foreach ([$uow->getScheduledEntityInsertions(), $uow->getScheduledEntityUpdates(), $uow->getScheduledEntityDeletions()] as $entities) {
            foreach ($entities as $entity) {
                if ($this->relevant($entity)) {
                    $this->dirty = true;

                    return;
                }
            }
        }
    }

    private function relevant(object $entity): bool
    {
        foreach (self::RELEVANT as $class) {
            if ($entity instanceof $class) {
                return true;
            }
        }

        return false;
    }

    public function postFlush(): void
    {
        if ($this->dirty) {
            $this->dirty = false;
            $this->scopes->reset();
        }
    }
}
