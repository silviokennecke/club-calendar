<?php

declare(strict_types=1);

namespace App\Audit;

/** Namespace `entity.verb`. Stored as a string, so cases can be added without a migration. */
enum AuditAction: string
{
    case EventDoubleBookingConfirmed = 'event.double_booking_confirmed';
    case RoleCreated = 'role.created';
    case RoleUpdated = 'role.updated';
    case RoleDeleted = 'role.deleted';
    case RoleScopesChanged = 'role.scopes_changed';
    case MemberRoleAssigned = 'member.role_assigned';
    case MemberRoleUnassigned = 'member.role_unassigned';
    case MemberRemoved = 'member.removed';
    case InvitationCreated = 'invitation.created';
}
