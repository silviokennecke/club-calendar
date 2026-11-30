<?php

declare(strict_types=1);

namespace App\Tests\Permission;

use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\ClubUserRole;
use App\Entity\Role;
use App\Entity\User;
use App\Enum\ClubRole;
use App\Permission\ClubRoleReader;
use App\Permission\RoleBackfill;
use App\Permission\SystemRole;
use App\Permission\SystemRoleSeeder;
use App\Service\ClubService;
use App\Tests\Helper\DatabaseResetter;
use App\Tests\Helper\TestHelper;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

class ClubUserRoleStorageTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $conn;
    private Club $club;
    private User $admin;
    private User $other;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->conn = $this->em->getConnection();
        DatabaseResetter::reset($this->em);
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $this->club = (new Club())->setName('Club');
        $this->em->persist($this->club);
        $this->admin = TestHelper::createUser($this->em, $hasher, 'a@example.com');
        $this->other = TestHelper::createUser($this->em, $hasher, 'o@example.com');
        $this->join($this->admin, ClubRole::ADMIN);
        $this->join($this->other, ClubRole::EDITOR);
    }

    private function join(User $user, ClubRole $role): ClubUser
    {
        $cu = (new ClubUser())->setClub($this->club)->setUser($user)->setRole($role);
        $this->em->persist($cu);
        $this->em->flush();

        return $cu;
    }

    private function roleIds(User $user): array
    {
        $ids = $this->conn->fetchFirstColumn('SELECT role_id FROM club_user_role WHERE club_id = ? AND user_id = ?', [$this->club->getId(), $user->getId()]);
        sort($ids);

        return $ids;
    }

    public function testSetRoleWritesOnlyTheSystemRoleRow(): void
    {
        $this->assertSame([SystemRole::Editor->id()], $this->roleIds($this->other));
        $this->assertSame(ClubRole::EDITOR, new ClubRoleReader($this->conn)->role($this->club, $this->other));

        $cu = $this->em->getRepository(ClubUser::class)->findOneBy(['club' => $this->club, 'user' => $this->other]);
        $cu->setRole(ClubRole::MEMBER);
        $this->em->flush();
        $this->assertSame([], $this->roleIds($this->other));
        $this->assertSame(ClubRole::MEMBER, $cu->getRole());
        $this->assertSame(ClubRole::MEMBER, new ClubRoleReader($this->conn)->role($this->club, $this->other));
    }

    public function testChangeRoleKeepsCustomRoles(): void
    {
        $custom = new Role($this->club, 'Custom');
        $this->em->persist($custom);
        $this->em->persist(new ClubUserRole($this->em->getRepository(ClubUser::class)->findOneBy(['club' => $this->club, 'user' => $this->other]), $custom));
        $this->em->flush();
        $this->em->clear();

        $service = static::getContainer()->get(ClubService::class);
        $club = $this->em->find(Club::class, $this->club->getId());
        $result = $service->changeRole($club, $this->other->getId(), ClubRole::VIEWER, $this->em->find(User::class, $this->admin->getId()));

        $this->assertSame('viewer', $result['role']);
        $expected = [SystemRole::Viewer->id(), $custom->getId()];
        sort($expected);
        $this->assertSame($expected, $this->roleIds($this->other));

        $service->changeRole($club, $this->other->getId(), ClubRole::MEMBER, $this->em->find(User::class, $this->admin->getId()));
        $this->assertSame([$custom->getId()], $this->roleIds($this->other));
        $this->assertSame(ClubRole::MEMBER, new ClubRoleReader($this->conn)->role($this->club, $this->other));
    }

    public function testRemoveMemberDeletesAllRoleRows(): void
    {
        $service = static::getContainer()->get(ClubService::class);
        $service->removeMember($this->em->find(Club::class, $this->club->getId()), $this->other->getId(), $this->em->find(User::class, $this->admin->getId()));
        $this->assertSame([], $this->roleIds($this->other));
        $this->assertSame(0, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM club_user WHERE user_id = ?', [$this->other->getId()]));
    }

    public function testMigrationBackfillAddsMissingRowForLegacyMember(): void
    {
        $this->conn->executeStatement("ALTER TABLE club_user ADD role VARCHAR(10) NOT NULL DEFAULT 'member'");
        try {
            $this->conn->executeStatement("UPDATE club_user SET role = 'editor' WHERE user_id = ?", [$this->other->getId()]);
            $this->conn->executeStatement('DELETE FROM club_user_role WHERE user_id = ?', [$this->other->getId()]);
            new SystemRoleSeeder($this->conn)->seed();
            new RoleBackfill($this->conn)->backfillClubRoles();
            $this->assertSame([SystemRole::Editor->id()], $this->roleIds($this->other));
        } finally {
            $this->conn->executeStatement('ALTER TABLE club_user DROP role');
        }
    }
}
