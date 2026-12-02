# Roles and permissions

This page explains how rights work inside a club and what the four standard roles may do. Nothing needs to be configured on the server; club admins manage roles in the app (club settings, "Roles"). Limits are listed under [Protection mechanisms](security.md#quotas), the record of changes under [Audit log](security.md#audit-log).

## How it works

- A **permission** (technically a "scope") allows one kind of action, for example "create and edit events as drafts" or "manage feeds". Permissions exist on three levels: the **club** (settings, members, feeds, locations), a **calendar** (events, templates, badges, holiday calendars) and a **resource** (who sees a bookable place and may double-book it).
- A **role** is a named set of permissions. Every member of a club holds the implicit role **Member**; on top of that they can hold any number of other roles.
- There are four **standard roles**: Member, Viewer, Editor and Admin. They exist in every club and cannot be renamed or deleted. Their permissions are fixed (see the table below), but an admin can add more permissions to them for single calendars or resources.
- A club can define its own **custom roles**, for example "Calendar editor: Training". A custom role either applies to the whole club or only to chosen calendars or resources.
- A member's rights are the **sum** of all their roles. Permissions can only be added, never taken away: there is no "deny". Revoking a right means removing the role (or the entry) that grants it.
- Some permissions include others (for example "publish events" includes "edit drafts", which includes "read events"). The app shows these as selected and locked.
- The permission **Manage permissions** may grant every permission, so the people holding it are trusted like admins. Only people with the standard role **Admin** may assign the role Admin, and only they may delete the club. The last admin of a club can never lose the role.
- Every change of roles, assignments, removals and invitations is written to the [audit log](security.md#audit-log).

## What the standard roles may do

"x" means the permission is part of the role. Admin has every permission.

| Permission | Admin | Editor | Viewer | Member |
|---|---|---|---|---|
| Club settings (`club.settings.edit`) | x | | | |
| Manage calendars: create, duplicate, archive, delete (`club.calendars.manage`) | x | | | |
| Manage permissions: roles, assigning roles, removing members (`club.permissions.manage`) | x | | | |
| See the member list (`club.members.read`) | x | x | x | |
| Invite members (`club.members.invite`) | x | | | |
| Manage locations (`club.locations.manage`) | x | x | | |
| Manage audiences (`club.groups.manage`) | x | x | | |
| Manage resources (`club.resources.manage`) | x | | | |
| See feeds (`club.feeds.read`) | x | x | | |
| See the secret address of private feeds (`club.feeds.secret`) | x | x | | |
| Manage feeds and who has access to private feeds (`club.feeds.manage`) | x | | | |
| Open all private feeds without an individual assignment (`club.feeds.private_access`) | x | x | x | |
| Connect AI assistants for this club (`club.mcp.access`) | x | x | x | |
| Read calendars, published events, templates, badges, extras, holidays (`calendar.read`) | x | x | x | |
| See draft events (`calendar.drafts.read`) | x | x | | |
| Create and edit events as drafts (`calendar.events.write`) | x | x | | |
| Publish, withdraw, edit and delete published events (`calendar.events.publish`) | x | x | | |
| Manage event templates (`calendar.templates.manage`) | x | x | | |
| Manage badges (`calendar.properties.manage`) | x | x | | |
| Manage extras (`calendar.features.manage`) | x | x | | |
| Manage holiday calendars (`calendar.holidays.manage`) | x | x | | |
| Change calendar settings (`calendar.settings.edit`) | x | | | |
| See resources and their calendar as busy times (`resource.calendar.read`) | x | x | x | |
| See event names and details in the resource calendar (`resource.calendar.details`) | x | x | x | |
| Confirm a double booking on purpose (`resource.booking.override`) | x | | | |
| Delete the club | x | | | |

Every member, whatever their roles, may always: see the club and their own calendars, leave the club, use their personal subscription ("My club"), open the feeds they have access to, and mark favourite resources they may see. A plain Member sees nothing else of the club's content unless a role grants it. By default they see no resources; an admin can allow this per resource.

!!! note "Resource visibility"
    Whether members see a resource used to be a setting on the resource ("staff" or "all members"). It is now a permission of the role Member on that resource.

## Limits

| Item | Limit |
|---|---|
| Custom roles per club | 50 |
| Roles assigned to one member | 20 (the implicit Member role does not count) |

## Inviting and assigning roles

- Someone with **Invite members** but without **Manage permissions** can only invite people as plain members. An invitation without a role becomes an Editor invitation only if the inviter may manage permissions, otherwise a Member invitation.
- The Admin role can be given, by invitation or by assigning it, only by a person who is an Admin. Removing the role needs only **Manage permissions**.
- A club always keeps at least one member and at least one person with the role Admin.

## Calendar-limited rights

To let someone work on one calendar only, give them a custom role limited to that calendar (and keep them as plain member otherwise). The earlier "calendar permissions" were converted to such roles during the upgrade, see [Upgrading to roles and permissions](operations.md#upgrading-to-roles-and-permissions).
