<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Entity\Calendar;
use App\Entity\CalendarFeed;
use App\Entity\CalendarFeedCalendar;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\User;
use App\Enum\FeedVisibility;
use App\Permission\SystemRoleSeeder;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;

class AppFixtures extends Fixture
{
    public function __construct(private readonly SystemRoleSeeder $systemRoles)
    {
    }

    public function load(ObjectManager $manager): void
    {
        // The purger empties the role table before loading
        $this->systemRoles->seed();

        $user = new User();
        $user->setName('Admin');
        $user->setEmail('admin@example.com');
        // Pre-computed bcrypt hash of "password123" (cost 10) — avoids hasher DI complexity
        $user->setPassword('$2y$10$g.3Hzn/vGFX3dtFoBzovpeukTOps.EFBhaLmnJcMROaBm7NHJViq6');
        $user->setIsEmailVerified(true);
        $manager->persist($user);

        $club = new Club();
        $club->setName('Schützenverein');
        $manager->persist($club);

        $membership = new ClubUser();
        $membership->setClub($club);
        $membership->setUser($user);
        $manager->persist($membership);

        $calendar = new Calendar();
        $calendar->setClub($club);
        $calendar->setName('Vereinskalender');
        $manager->persist($calendar);

        $publicFeed = new CalendarFeed();
        $publicFeed->setClub($club);
        $publicFeed->getCalendars()->add((new CalendarFeedCalendar())->setFeed($publicFeed)->setCalendar($calendar));
        $publicFeed->setName('Öffentlicher Kalender');
        $publicFeed->setVisibility(FeedVisibility::PUBLIC);
        $publicFeed->setSharedSecret('00000000-0000-0000-0000-000000000001');
        $manager->persist($publicFeed);

        $clubFeed = new CalendarFeed();
        $clubFeed->setClub($club);
        $clubFeed->getCalendars()->add((new CalendarFeedCalendar())->setFeed($clubFeed)->setCalendar($calendar));
        $clubFeed->setName('Vereinskalender');
        $clubFeed->setVisibility(FeedVisibility::CLUB);
        $clubFeed->setSharedSecret('00000000-0000-0000-0000-000000000003');
        $manager->persist($clubFeed);

        $privateFeed = new CalendarFeed();
        $privateFeed->setClub($club);
        $privateFeed->getCalendars()->add((new CalendarFeedCalendar())->setFeed($privateFeed)->setCalendar($calendar));
        $privateFeed->setName('Privater Kalender');
        $privateFeed->setVisibility(FeedVisibility::PRIVATE);
        $privateFeed->setSharedSecret('00000000-0000-0000-0000-000000000002');
        $manager->persist($privateFeed);

        $manager->flush();
    }
}
