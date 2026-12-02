---
title: Resources
order: 25
description: Mark locations as resources that can only be used once at a time.
---

# Resources

:::note
You need the permission **Manage resources** to create, change and delete resources (by default admins only). Who may see them is set by permissions.
:::

A resource is a location your club can only use once at a time, for example a hall or a room. Each resource belongs to a [location](help:organize/locations) and applies to the whole club.

## Where do I find them?

In the sidebar under **Resources**, choose **Manage**. You can also open **Places and audiences** under **Club** and then the **Resources** tab.

![List of resources](shot:resources-list)

## Create a resource

1. Choose **Create resource**.
2. Choose the **Location**. Only locations that are not a resource yet are offered.
3. Check the **Name**. It starts as the name of the location.
4. Set whether **Allow double booking** applies and how many hours of **buffer time** should lie between two events (0 to 24).
5. Choose **Save**.

![Dialog for creating a resource](shot:resources-form)

Even when double booking is allowed, overlaps are still shown as a warning.

## Favourites

Choose the star next to a resource to make it a favourite. Favourites are personal: only you see them. They appear in the sidebar under **Resources**, below the link **Manage**, and open the calendar of the resource directly. Choose the star again to remove a favourite.

## Calendar of a resource

Each resource has a **Calendar** button that opens a month and week view. It shows all events at this location from all calendars of the club, archived ones included.

![Calendar of a resource](shot:resources-calendar)

Use **Switch resource** above the calendar to search for another resource and open its calendar directly; the month or week and the date stay as they are.

- With the right to see details, you see published events with their name and calendar; drafts only for calendars where you may see drafts.
- People who may see a resource's calendar but not its details only see when the resource is **Busy**, with the calendar and time. Which resources someone sees is set in the permissions.
- The calendar is for looking things up. If you may create events, choose **Create event** here, or a day in the month view: you pick the calendar (skipped when only one fits), then the event form opens with the location of the resource already filled in.

![Question asking which calendar the event is created in](shot:resources-create-event-dialog)

## When a resource is already booked

When you create or change an event, the form shows below the location whether the resource is already booked:

- **Yellow (warning)**: overlap with a draft, the buffer time is not kept, or overlap with a published event where double booking is allowed. You can still save and publish.
- **Red (error)**: overlap with a published event although double booking is not allowed. The event cannot be published then, also not through the bulk action, an event series, a template or the import. In these cases the app shows the same list and nothing is saved.

Whoever has the permission **Confirm double booking** (by default admins only) and may publish events gets a confirmation prompt with the affected events when a double booking is not allowed. If you confirm, the event is saved and published anyway. This is recorded in the club's log. Without this permission the event is still refused.

![Confirmation prompt Book anyway with the affected events](shot:double-booking-confirm)

You can always save an event as a **draft**. Your input is kept when saving is refused.

## Who may see a resource

Whether someone may see a resource's calendar is decided by the permission **View resource calendars**, and the booking details by the permission **See booking details**. For ordinary members both are off by default. You can add them for a single resource: choose "edit" on the resource and open the **Permissions** section. More under [Roles and permissions](help:settings/roles).

![Permissions section in the Edit resource dialog](shot:resource-permissions)

## Edit and delete

Choose "edit" on a resource to change its name and settings. The location itself cannot be changed. When you delete a resource, the location stays; it just is no longer a resource.

## See also

- [Locations](help:organize/locations)
