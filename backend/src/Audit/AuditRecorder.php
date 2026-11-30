<?php

declare(strict_types=1);

namespace App\Audit;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Uid\Uuid;

/**
 * Writes audit entries with a plain insert on the shared connection: inside the caller's transaction (it rolls back
 * with the business operation, no own commit) and without swallowing errors. Does nothing, not even a query, when off.
 */
class AuditRecorder
{
    public const int SCHEMA_VERSION = 1;

    public function __construct(
        private readonly Connection $connection,
        private readonly AuditConfig $config,
        private readonly AuditContext $context,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly RequestStack $requests,
        private readonly ClockInterface $clock,
    ) {
    }

    /** @param array<string, mixed> $context action-specific details (snapshots, no secrets) */
    public function record(
        AuditAction $action,
        string $entityType,
        string $entityId,
        ?string $clubId = null,
        ?string $calendarId = null,
        array $context = [],
    ): void {
        if (!$this->config->isEnabled()) {
            return;
        }

        $token = $this->tokenStorage->getToken();
        $user = $token?->getUser();
        $isMcp = $token instanceof PostAuthenticationToken && 'mcp' === $token->getFirewallName();
        $hasUser = $user instanceof User;
        $inRequest = null !== $this->requests->getMainRequest();

        $actorType = $this->context->actorType()
            ?? ($hasUser ? ($isMcp ? AuditActorType::Mcp : AuditActorType::User) : (\PHP_SAPI === 'cli' && !$inRequest ? AuditActorType::Cli : AuditActorType::System));
        $source = $this->context->source()
            ?? ($isMcp ? AuditSource::Mcp : ($inRequest ? AuditSource::Rest : AuditSource::Cli));

        $details = $context + $this->context->extra();

        $this->connection->insert('audit_entry', [
            'id' => Uuid::v7()->toRfc4122(),
            'occurred_at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'club_id' => $clubId,
            'calendar_id' => $calendarId,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'action' => $action->value,
            'actor_id' => $hasUser ? $user->getId() : null,
            'actor_type' => $actorType->value,
            'batch_id' => $this->context->batchId(),
            'source' => $source->value,
            'context' => [] === $details ? null : json_encode($details, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
            'schema_version' => self::SCHEMA_VERSION,
        ]);
    }
}
