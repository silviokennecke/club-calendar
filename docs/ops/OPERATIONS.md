# Operations (maintainer notes)

Operator documentation (installation, configuration, hosting, security, password protection, legal texts,
operations) lives in the **admin guide**: <https://silviokennecke.github.io/club-calendar/>, sources in
[`../admin/docs/`](../admin/docs/). This file keeps only notes for developers and maintainers.

API reference: [`../api/openapi.yaml`](../api/openapi.yaml). Open items: [`BACKLOG.md`](BACKLOG.md). E2E environment:
[`E2E.md`](E2E.md).

## Migration history

Run with `npm run migrate`; the container entrypoint does it automatically. Notable versions: `Version20261004120000`
(`auth_nonce`), `Version20261004130000` (`user.token_version`), `Version20261009120000` (template times nullable),
`Version20261010120000` (`event.external_uid`), `Version20261013120000` (`password_reset`, `email_change`,
`passkey.last_used_at`, `club_user.last_calendar_id`), `Version20261014120000` (`event_series`, `event.series_id`),
`Version20261015120000` (feed status: `PUBLIC` to `CLUB`, `PRIVATE` stays, `calendar_feed.searchable`; formerly
public feeds are link-only and not indexed afterwards, to be indexed a feed must be set to "Public" with "Findable
by search engines"), `Version20261019120000` (club roles: `club_user.role` viewer|editor|admin, all existing members
become admin, invitations carry a `role`, default editor), `Version20261020120000` (club scoping: `calendar_feed` +
`calendar_feed_calendar` join table, `location` + `target_group` at club level; existing feeds limited to their one
calendar; back up and try on a test environment first), `Version20261025120000` and `Version20261026120000`
(OAuth/MCP tables),
then the roles and permissions work: `Version20261130100000` (2026-11-30: `role`, `role_scope`, `club_user_role`;
backfill of the four system roles, assignments from `club_user.role`, roles "Bearbeiter: <calendar>" with
`club.mcp.access` from `calendar_member`, Member entries `resource.calendar.read` for resources with visibility
`members`; idempotent through `RoleBackfill`), `Version20261130110000` (2026-11-30: `audit_entry`),
`Version20261130120000` (2026-11-30: system roles only in `club_user_role`, drops `club_user.role`),
`Version20261201100000` (2026-12-01: drops `resource.visibility`) and `Version20261201110000` (2026-12-01: drops
`calendar_member`; `down()` recreates it empty, the backfilled roles stay). The destructive steps run the backfill in
`preUp()` first, so a database that skipped the first migration still converts correctly.

## Drift tests and build notes

- Permissions: `tests/Controller/MemberRoleTest.php` (every club/calendar route is 403 for a member without roles outside
  the allow-list), `CalendarRoleAccessTest` (member with a calendar role), `tests/Security/VoterEquivalenceTest.php`
  (voter attribute to scope mapping), `tests/Permission/*` (registry, checker, `RoleBackfillTest`),
  `McpCalendarMemberTest` (a new MCP tool needs a scope entry) and the export drift test (every user-linked entity
  exported or excluded with a reason, `auditLog`, role names per membership).
- Security headers live identically in `backend/public/.htaccess` and `docker/Caddyfile`
  (`backend/tests/Unit/SecurityHeadersConfigTest.php`). The only allowed inline stylesheet is emoji-mart's fixed one
  in its shadow DOM, by hash `sha256-+A14ONesVdzkn6nr37Osn+rUqNz4oFGZFDbLXrlae04=`; drift test
  `frontend/src/lib/__tests__/cspStyleHash.test.ts`. A changed hash must also be changed in the nginx example in
  `docs/admin/docs/hosting-without-docker.md`.
- Infrastructure tables `messenger_messages` (Messenger Doctrine transport), `lock_keys` (scheduler lock) and
  `cache_items` (scheduler state) are created by migrations but are not ORM entities: `doctrine.yaml` `schema_filter`
  excludes them, so schema validation and diffs ignore them (and a migration generated from a diff never drops them).
  Queued messages are encrypted with a key derived from `APP_SECRET`; `app:secrets:rotate` does not re-encrypt them,
  see CLAUDE.md "Messenger and Scheduler".
- Mail templates: after changing `backend/templates/email/*.mjml` run `npm run build:mail -w backend`. The compiled
  `*.html.twig` are gitignored (`npm run build` builds them as well).
- After a deploy the chunks of the previous release are gone; the frontend reloads once on a failed chunk import
  (`vite:preloadError` in `frontend/src/main.tsx`).
