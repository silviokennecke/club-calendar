<?php

declare(strict_types=1);

namespace App\Tests\Audit;

use App\Audit\AuditAction;
use App\Audit\AuditActorType;
use App\Audit\AuditConfig;
use App\Audit\AuditContext;
use App\Audit\AuditPruner;
use App\Audit\AuditRecorder;
use App\Audit\AuditSource;
use App\Export\UserDataExportService;
use App\Scheduler\RunScheduledTask;
use App\Scheduler\RunScheduledTaskHandler;
use App\Scheduler\ScheduledTask;
use App\Tests\Helper\DatabaseResetter;
use App\Tests\Helper\TestHelper;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Uid\Uuid;

class AuditLogTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $db;
    private UserPasswordHasherInterface $hasher;

    protected function setUp(): void
    {
        self::bootKernel();
        $c = self::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->hasher = $c->get(UserPasswordHasherInterface::class);
        DatabaseResetter::reset($this->em);
        $this->db = $this->em->getConnection();
    }

    private function recorder(int $days = 180, ?TokenStorage $tokens = null, ?RequestStack $requests = null, ?AuditContext $context = null, ?Connection $db = null): AuditRecorder
    {
        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-11-30 12:00:00', new \DateTimeZone('Europe/Berlin'));
            }
        };

        return new AuditRecorder($db ?? $this->db, new AuditConfig((string) $days), $context ?? new AuditContext(), $tokens ?? new TokenStorage(), $requests ?? new RequestStack(), $clock);
    }

    private function entries(): array
    {
        return $this->db->fetchAllAssociative('SELECT * FROM audit_entry ORDER BY id');
    }

    private function insertAt(string $when, ?string $actor = null): void
    {
        $this->db->insert('audit_entry', [
            'id' => Uuid::v7()->toRfc4122(), 'occurred_at' => $when, 'entity_type' => 'role', 'entity_id' => Uuid::v7()->toRfc4122(),
            'action' => 'role.created', 'actor_id' => $actor, 'actor_type' => 'system', 'source' => 'cli', 'schema_version' => 1,
        ]);
    }

    public function testRecordsUserActorFromRequestAndUtcTime(): void
    {
        $user = TestHelper::createUser($this->em, $this->hasher);
        $tokens = new TokenStorage();
        $tokens->setToken(new PostAuthenticationToken($user, 'api', []));
        $requests = new RequestStack();
        $requests->push(new Request());
        $context = new AuditContext();
        $batch = $context->beginBatch();
        $context->addExtra(['via' => 'bulk']);

        $this->recorder(180, $tokens, $requests, $context)->record(AuditAction::RoleCreated, 'role', 'r-1', 'club-1', null, ['name' => 'Käse']);

        $rows = $this->entries();
        self::assertCount(1, $rows);
        $r = $rows[0];
        self::assertSame($user->getId(), $r['actor_id']);
        self::assertSame('user', $r['actor_type']);
        self::assertSame('rest', $r['source']);
        self::assertSame('role.created', $r['action']);
        self::assertSame('club-1', $r['club_id']);
        self::assertNull($r['calendar_id']);
        self::assertSame($batch, $r['batch_id']);
        self::assertSame('2026-11-30 11:00:00', $r['occurred_at']);
        self::assertSame(1, (int) $r['schema_version']);
        self::assertEquals(['name' => 'Käse', 'via' => 'bulk'], json_decode($r['context'], true));
    }

    public function testMcpAndCliActors(): void
    {
        $user = TestHelper::createUser($this->em, $this->hasher);
        $tokens = new TokenStorage();
        $tokens->setToken(new PostAuthenticationToken($user, 'mcp', []));
        $requests = new RequestStack();
        $requests->push(new Request());
        $this->recorder(180, $tokens, $requests)->record(AuditAction::MemberRemoved, 'club_user', 'x');
        $this->recorder()->record(AuditAction::MemberRemoved, 'club_user', 'y');

        $rows = $this->db->fetchAllAssociative('SELECT actor_type, source, actor_id, context FROM audit_entry ORDER BY entity_id DESC');
        self::assertSame(['mcp', 'mcp', $user->getId(), null], [$rows[1]['actor_type'], $rows[1]['source'], $rows[1]['actor_id'], $rows[1]['context']]);
        self::assertSame(['cli', 'cli', null, null], [$rows[0]['actor_type'], $rows[0]['source'], $rows[0]['actor_id'], $rows[0]['context']]);
    }

    public function testContextOverridesActorTypeAndSource(): void
    {
        $context = new AuditContext();
        $context->setActorType(AuditActorType::Import);
        $context->setSource(AuditSource::Scheduler);
        $this->recorder(180, null, null, $context)->record(AuditAction::InvitationCreated, 'invitation', 'i-1');

        $r = $this->entries()[0];
        self::assertSame('import', $r['actor_type']);
        self::assertSame('scheduler', $r['source']);

        $context->reset();
        self::assertNull($context->batchId());
        self::assertNull($context->source());
    }

    public function testNoopWithoutQueryWhenOff(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method(self::anything());
        $this->recorder(0, null, null, null, $db)->record(AuditAction::RoleDeleted, 'role', 'r');
        self::assertSame([], $this->entries());
    }

    public function testRollbackTakesTheEntryWithIt(): void
    {
        $recorder = $this->recorder();
        try {
            $this->db->transactional(function () use ($recorder): void {
                $recorder->record(AuditAction::EventDoubleBookingConfirmed, 'event', 'e-1', 'c', 'cal');
                throw new \RuntimeException('business failure');
            });
            self::fail('expected exception');
        } catch (\RuntimeException) {
        }
        self::assertSame([], $this->entries());

        $this->db->transactional(fn () => $recorder->record(AuditAction::EventDoubleBookingConfirmed, 'event', 'e-1'));
        self::assertCount(1, $this->entries());
    }

    public function testWriteErrorPropagates(): void
    {
        $this->expectException(\Throwable::class);
        $this->recorder()->record(AuditAction::RoleCreated, str_repeat('x', 100), 'r');
    }

    public function testConfigValidation(): void
    {
        self::assertTrue((new AuditConfig('180'))->isEnabled());
        self::assertSame(180, (new AuditConfig('180'))->retentionDays());
        self::assertFalse((new AuditConfig('0'))->isEnabled());
        foreach (['-1', 'abc', '', '1.5', '10d'] as $bad) {
            try {
                new AuditConfig($bad);
                self::fail("accepted '$bad'");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('AUDIT_RETENTION_DAYS', $e->getMessage());
            }
        }
    }

    public function testWarmerLogsNoticeOnlyWhenOff(): void
    {
        $logger = new class extends \Psr\Log\AbstractLogger {
            /** @var list<array{mixed, string}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message];
            }
        };
        (new \App\Audit\AuditConfigCacheWarmer(new AuditConfig('180'), $logger))->warmUp('/tmp');
        self::assertCount(0, $logger->records);
        (new \App\Audit\AuditConfigCacheWarmer(new AuditConfig('0'), $logger))->warmUp('/tmp');
        self::assertSame('notice', $logger->records[0][0]);
        self::assertFalse((new \App\Audit\AuditConfigCacheWarmer(new AuditConfig('0'), $logger))->isOptional());
    }

    public function testDefaultRetentionIs180Days(): void
    {
        self::assertSame(180, self::getContainer()->get(AuditConfig::class)->retentionDays());
    }

    public function testPruneByAgeAndAllWhenOff(): void
    {
        $this->insertAt('2026-05-01 00:00:00');
        $this->insertAt('2026-05-30 00:00:00');
        $this->insertAt('2026-11-29 00:00:00');
        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-11-30 12:00:00 UTC');
            }
        };

        // 180 days before 2026-11-30 is 2026-06-03
        self::assertSame(2, (new AuditPruner($this->db, new AuditConfig('180'), $clock))->prune());
        self::assertCount(1, $this->entries());

        self::assertSame(1, (new AuditPruner($this->db, new AuditConfig('0'), $clock))->prune());
        self::assertSame([], $this->entries());
    }

    public function testPruneDeletesInBatches(): void
    {
        $this->db->executeStatement("INSERT INTO audit_entry (id, occurred_at, entity_type, entity_id, action, actor_type, source, schema_version)
            SELECT UUID(), '2020-01-01 00:00:00', 'role', 'x', 'role.created', 'system', 'cli', 1 FROM information_schema.columns a, information_schema.columns b LIMIT 5100");
        self::assertSame(5100, (int) $this->db->fetchOne('SELECT COUNT(*) FROM audit_entry'));
        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-11-30 12:00:00 UTC');
            }
        };
        self::assertSame(5100, (new AuditPruner($this->db, new AuditConfig('180'), $clock))->prune());
    }

    public function testScheduledJobPrunes(): void
    {
        $this->insertAt('2020-01-01 00:00:00');
        $this->insertAt((new \DateTimeImmutable())->format('Y-m-d H:i:s'));
        self::getContainer()->get(RunScheduledTaskHandler::class)(new RunScheduledTask(ScheduledTask::PruneAudit));
        self::assertCount(1, $this->entries());
    }

    public function testAccountDeletionClearsActor(): void
    {
        $user = TestHelper::createUser($this->em, $this->hasher);
        $this->insertAt('2026-11-01 00:00:00', $user->getId());
        $this->em->remove($user);
        $this->em->flush();

        $rows = $this->entries();
        self::assertCount(1, $rows);
        self::assertNull($rows[0]['actor_id']);
    }

    public function testExportContainsOnlyOwnActorEntriesWithoutContext(): void
    {
        $a = TestHelper::createUser($this->em, $this->hasher, 'a-audit@example.com');
        $b = TestHelper::createUser($this->em, $this->hasher, 'b-audit@example.com');
        $this->db->insert('audit_entry', [
            'id' => Uuid::v7()->toRfc4122(), 'occurred_at' => '2026-11-01 10:00:00', 'club_id' => 'c1', 'entity_type' => 'club_user', 'entity_id' => 'tgt',
            'action' => 'member.role_assigned', 'actor_id' => $a->getId(), 'actor_type' => 'user', 'source' => 'rest',
            'context' => json_encode(['targetUserId' => $b->getId(), 'secretname' => 'OTHER-PERSON']), 'schema_version' => 1,
        ]);
        $this->insertAt('2026-11-02 10:00:00', $b->getId());

        $export = self::getContainer()->get(UserDataExportService::class);
        $raw = implode('', iterator_to_array($export->chunks($a), false));
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(
            [['occurredAt' => '2026-11-01T10:00:00Z', 'action' => 'member.role_assigned', 'entityType' => 'club_user', 'entityId' => 'tgt', 'source' => 'rest']],
            $data['auditLog'],
        );
        self::assertStringNotContainsString('OTHER-PERSON', $raw);
    }

    public function testCoverageRegistersAuditEntry(): void
    {
        self::assertSame('exported:auditLog', UserDataExportService::COVERAGE[\App\Entity\AuditEntry::class]);
    }
}
