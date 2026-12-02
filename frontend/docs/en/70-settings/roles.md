---
title: Roles and permissions
order: 105
description: Create your own roles, set permissions in the matrix and give roles to members.
---

# Roles and permissions

:::note
You need the permission **Manage roles and permissions** for this. By default only admins have it.
:::

What someone may do in the club is decided by **permissions**, for example **Publish events** or **Manage feeds**. A **role** bundles several permissions. Which standard roles exist and what they may do is explained under [Roles in a club](help:getting-started/roles). On this page you create your own roles and give roles to members.

## Create your own role

1. Open **Manage club** and choose **Roles**.
2. Click **Create role**.
3. Enter a **Name**. With **Copy permissions from** you start with the permissions of an existing role, otherwise you start empty.
4. Click **Create role**.

![Create role dialog with name and template](shot:roles-create-dialog)

The new role appears as a column in the matrix.

![Rights matrix with the roles as columns and the permissions as rows](shot:roles-matrix)

## Use the matrix

In the matrix the roles are columns and the permissions are rows. They are sorted into three groups: **Club**, **Calendar** and **Resource**.

1. In the column of your role, tick what the role should be allowed to do.
2. Click **Save changes**. **Discard** takes them back.

- The four standard roles are fixed and cannot be changed. You can only edit, rename and delete your own roles.
- Some permissions need others. **Publish events**, for example, requires **Edit events**. The required permissions are ticked automatically and locked. A note tells you what they are needed for.
- Permissions only add up: no permission takes anything away.

## Give roles to a member

A member can have several roles. Their permissions are everything the roles allow together. Nothing is subtracted.

1. Open **Manage club** and the **Members** tab.
2. Click **Roles** in the person's row.
3. Choose all roles of the person and click **Save roles**.

![A member's roles dialog with the list of all roles](shot:member-roles-dialog)

:::note
Only admins can give the **Admin** role. Every person in the club has the **Member** role, it cannot be removed.
:::

More about the member list under [Members](help:team/members).

## Add permissions for one calendar or resource only

Permissions for calendars and resources apply to **all** calendars and **all** resources by default. For a single calendar or resource you can only **add** to them, not restrict them. This suits, for example, someone who should look after the youth group's calendar only.

There are three ways:

- Open the **Settings** of the calendar and the **Permissions** tab, see [Permissions per calendar](help:organize/calendar-permissions).
- When editing a resource, open the **Permissions** section, see [Resources](help:organize/resources).
- On the **Roles** page, choose a single calendar or resource under **Applies to**.

What a role may do for all calendars or resources anyway is ticked and locked there.

## Rename or delete a role

In the matrix, click the rename or delete icon next to the name of your own role. When deleting, you see how many members have the role. They keep their other roles.

## When it does not work

:::warning
At least one person in the club must keep the **Admin** role. Only an admin may also delete a club, see [Delete a club](help:settings/delete-club).
:::

## See also

- [Roles in a club](help:getting-started/roles)
- [Members](help:team/members)
- [Invitations](help:team/invitations)
