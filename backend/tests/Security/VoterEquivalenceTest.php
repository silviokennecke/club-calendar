<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\Calendar;
use App\Entity\CalendarMember;
use App\Entity\Club;
use App\Entity\User;
use App\Enum\ClubRole;
use App\Permission\ScopeChecker;
use App\Security\ArchivedCalendarVoter;
use App\Security\CalendarMemberVoter;
use App\Security\ClubMemberVoter;
use App\Service\CalendarMemberService;
use App\Tests\Helper\DatabaseResetter;
use App\Tests\Helper\TestHelper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/** The scope-based voters must decide exactly like the former role/row based ones. */
class VoterEquivalenceTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private AuthorizationCheckerInterface $auth;
    private Club $club;
    private Calendar $calA;
    private Calendar $calB;
    private Calendar $calArchived;
    private int $n = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->auth = $c->get(AuthorizationCheckerInterface::class);
        DatabaseResetter::reset($this->em);

        $this->club = $this->newClub('Club');
        $this->calA = TestHelper::createCalendar($this->em, $this->club, 'A');
        $this->calB = TestHelper::createCalendar($this->em, $this->club, 'B');
        $this->calArchived = TestHelper::createCalendar($this->em, $this->club, 'Archived');
        $this->calArchived->setArchivedAt(new \DateTimeImmutable());
        $this->em->flush();
    }

    /** Reference: the previous voter logic. */
    private function expected(string $attribute, ?ClubRole $role, bool $rowOnA, Calendar $calendar): bool
    {
        if (null === $role) {
            return false;
        }
        $row = $rowOnA && $calendar === $this->calA;
        $atLeast = static fn (ClubRole $r): bool => $role->atLeast($r);

        return match ($attribute) {
            ClubMemberVoter::CLUB_ANY_MEMBER => true,
            ClubMemberVoter::CLUB_MEMBER => $atLeast(ClubRole::VIEWER),
            ClubMemberVoter::CLUB_EDITOR => $atLeast(ClubRole::EDITOR),
            ClubMemberVoter::CLUB_ADMIN => $atLeast(ClubRole::ADMIN),
            ClubMemberVoter::CLUB_CALENDAR_ACCESS => $atLeast(ClubRole::VIEWER) || $rowOnA,
            CalendarMemberVoter::CALENDAR_MEMBER => $atLeast(ClubRole::VIEWER) || $row,
            CalendarMemberVoter::CALENDAR_EDITOR => $atLeast(ClubRole::EDITOR) || $row,
            CalendarMemberVoter::CALENDAR_ADMIN => $atLeast(ClubRole::ADMIN),
            CalendarMemberVoter::CALENDAR_STAFF_EDITOR => $atLeast(ClubRole::EDITOR),
            ArchivedCalendarVoter::NOT_ARCHIVED => null === $calendar->getArchivedAt(),
        };
    }

    public function testMatrix(): void
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $clubAttributes = [ClubMemberVoter::CLUB_ANY_MEMBER, ClubMemberVoter::CLUB_MEMBER, ClubMemberVoter::CLUB_EDITOR, ClubMemberVoter::CLUB_ADMIN, ClubMemberVoter::CLUB_CALENDAR_ACCESS];
        $calendarAttributes = [CalendarMemberVoter::CALENDAR_MEMBER, CalendarMemberVoter::CALENDAR_EDITOR, CalendarMemberVoter::CALENDAR_ADMIN, CalendarMemberVoter::CALENDAR_STAFF_EDITOR, ArchivedCalendarVoter::NOT_ARCHIVED];

        $checked = 0;
        foreach ([null, ...ClubRole::cases()] as $role) {
            foreach ([false, true] as $rowOnA) {
                $user = TestHelper::createUser($this->em, $hasher, 'u'.++$this->n.'@example.com');
                if (null !== $role) {
                    TestHelper::addMember($this->em, $this->club, $user, $role);
                }
                if ($rowOnA && null !== $role) {
                    $this->em->persist(new CalendarMember($this->calA, $user, $user));
                    $this->em->flush();
                }
                $effectiveRow = $rowOnA && null !== $role;
                $this->login($user);
                $label = (null === $role ? 'outsider' : $role->value).($effectiveRow ? '+row' : '');

                foreach ($clubAttributes as $attribute) {
                    $this->assertSame(
                        $this->expected($attribute, $role, $effectiveRow, $this->calA),
                        $this->auth->isGranted($attribute, $this->club),
                        $label.' '.$attribute,
                    );
                    ++$checked;
                }
                foreach ([$this->calA, $this->calB, $this->calArchived] as $calendar) {
                    foreach ($calendarAttributes as $attribute) {
                        $this->assertSame(
                            ArchivedCalendarVoter::NOT_ARCHIVED === $attribute
                                ? null === $calendar->getArchivedAt()
                                : $this->expected($attribute, $role, $effectiveRow, $calendar),
                            $this->auth->isGranted($attribute, $calendar),
                            $label.' '.$attribute.' '.$calendar->getName(),
                        );
                        ++$checked;
                    }
                }
            }
        }
        $this->assertGreaterThan(100, $checked);
    }

    public function testOtherClubMemberIsDeniedEverywhere(): void
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $other = $this->newClub('Other');
        $admin = TestHelper::createUser($this->em, $hasher, 'other-admin@example.com');
        TestHelper::addMember($this->em, $other, $admin, ClubRole::ADMIN);
        $this->login($admin);

        $this->assertFalse($this->auth->isGranted(ClubMemberVoter::CLUB_ANY_MEMBER, $this->club));
        $this->assertFalse($this->auth->isGranted(CalendarMemberVoter::CALENDAR_ADMIN, $this->calA));
    }

    public function testRoleChangeInSameRequestInvalidatesCache(): void
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $user = TestHelper::createUser($this->em, $hasher, 'changer@example.com');
        TestHelper::addMember($this->em, $this->club, $user, ClubRole::VIEWER);
        $this->login($user);

        $this->assertFalse($this->auth->isGranted(ClubMemberVoter::CLUB_ADMIN, $this->club));
        $this->assertFalse($this->auth->isGranted(CalendarMemberVoter::CALENDAR_EDITOR, $this->calA));

        $cu = $this->em->getRepository(\App\Entity\ClubUser::class)->findOneBy(['club' => $this->club, 'user' => $user]);
        $cu->setRole(ClubRole::ADMIN);
        $this->em->flush();
        $this->assertTrue($this->auth->isGranted(ClubMemberVoter::CLUB_ADMIN, $this->club));
        $this->assertTrue($this->auth->isGranted(CalendarMemberVoter::CALENDAR_EDITOR, $this->calA));

        $this->em->remove($cu);
        $this->em->flush();
        $this->assertFalse($this->auth->isGranted(ClubMemberVoter::CLUB_ANY_MEMBER, $this->club));
    }

    public function testCalendarMemberRowChangesInvalidateCache(): void
    {
        $c = static::getContainer();
        $user = TestHelper::createUser($this->em, $c->get(UserPasswordHasherInterface::class), 'row@example.com');
        TestHelper::addMember($this->em, $this->club, $user, ClubRole::MEMBER);
        $this->login($user);
        $this->assertFalse($this->auth->isGranted(CalendarMemberVoter::CALENDAR_EDITOR, $this->calA));

        $this->em->persist(new CalendarMember($this->calA, $user, $user));
        $this->em->flush();
        $this->assertTrue($this->auth->isGranted(CalendarMemberVoter::CALENDAR_EDITOR, $this->calA));
        $this->assertTrue($this->auth->isGranted(ClubMemberVoter::CLUB_CALENDAR_ACCESS, $this->club));

        // Bulk DQL path of the service
        $c->get(CalendarMemberService::class)->remove($this->calA, $user->getId());
        $this->assertFalse($this->auth->isGranted(CalendarMemberVoter::CALENDAR_EDITOR, $this->calA));
        $this->assertFalse($this->auth->isGranted(ClubMemberVoter::CLUB_CALENDAR_ACCESS, $this->club));
    }

    public function testNewCalendarIsVisibleToAdminInSameRequest(): void
    {
        $user = TestHelper::createUser($this->em, static::getContainer()->get(UserPasswordHasherInterface::class), 'cal@example.com');
        TestHelper::addMember($this->em, $this->club, $user, ClubRole::ADMIN);
        $this->login($user);
        $this->assertTrue($this->auth->isGranted(CalendarMemberVoter::CALENDAR_ADMIN, $this->calA));

        $new = TestHelper::createCalendar($this->em, $this->club, 'New');
        $this->assertTrue($this->auth->isGranted(CalendarMemberVoter::CALENDAR_EDITOR, $new));
        $this->assertInstanceOf(ScopeChecker::class, static::getContainer()->get(ScopeChecker::class));
    }

    private function newClub(string $name): Club
    {
        $club = (new Club())->setName($name);
        $this->em->persist($club);
        $this->em->flush();

        return $club;
    }

    private function login(User $user): void
    {
        static::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', []));
    }
}
