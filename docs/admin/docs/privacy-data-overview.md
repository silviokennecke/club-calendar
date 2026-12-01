# Privacy and data overview

This page lists which personal data Club Calendar stores, why, where, and how long. Use it as a starting point when you write or review your privacy policy.

!!! warning "A technical overview, not legal advice"
    The page describes what the software does. It does not say what your privacy policy must contain or whether your use is lawful. You are the operator and decide with your data protection advisor. The retention periods below are the app's built-in rules; data in backups, logs, your mail server and your proxy follows your own rules.

How to read the tables: **Fixed** means the app does it this way and you cannot change it with a setting. **Configurable** names the setting. Details that already have a page are linked, not repeated.

## Account and profile

| What | Purpose | Where | Retention |
|---|---|---|---|
| Name, e-mail address (lower-case), language, date format, first day of week, last used club and calendar | Account, display, mails | Database | Until the account is deleted. Fixed. |
| Password (one-way hash, never readable) | Sign-in | Database | Until changed or the account is deleted. |
| Confirmation state and time the account was created | E-mail confirmation | Database | Kept with the account. Accounts that never confirm their address (and are in no club) are deleted after **30 days** by a daily job. Fixed. |
| Confirmation codes (hash), pending e-mail change (new address, hash of link) | E-mail confirmation, changing the address | Database | Codes are valid 15 minutes and work once. Expired e-mail changes are deleted daily. Used or expired confirmation code rows have no cleanup job and stay until the account is deleted (they contain only a hash and counters). |
| Step-up confirmation code (hash, one row per user) | Confirming sensitive actions for accounts without a password | Database | Valid 10 minutes, replaced by the next one, removed with the account. |
| Password reset links (hash) | Reset | Database | Valid 60 minutes; expired ones are deleted daily. |

See [Protection mechanisms](security.md#e-mail-confirmation) for the confirmation rules.

## Sign-in methods and sessions

| What | Purpose | Where | Retention |
|---|---|---|---|
| Passkeys: public key, credential id, device name given by the user, counter, last used | Passkey sign-in | Database | Until the user deletes the passkey or the account. |
| Authenticator app (MFA) secret (encrypted) and backup code hashes | MFA | Database | Until MFA is turned off (or you run `app:user:disable-mfa`) or the account is deleted. |
| Linked sign-in providers (Google, Microsoft, Apple): provider id, the provider's e-mail address, for Microsoft also tenant and object id | Single sign-on | Database | Until the user unlinks it or the account is deleted. |
| Sessions: a record per sign-in with issue and expiry times, no IP address or browser | Keeping users signed in | Database | A session lasts 7 days after the last use and at most **30 days** in total (`REFRESH_TOKEN_ABSOLUTE_LIFETIME`, configurable). A daily job deletes ended sessions. |
| Short-lived one-time values and counters, stored only as hashes (spent sign-in codes and links, and the exact budgets for wrong MFA codes, wrong passwords in sensitive confirmations and personal data downloads, which are keyed by user id or IP address but stored hashed) | Replay protection, guess limits | Database | Each lives at most the length of its window (up to 24 hours for the download limit, 15 minutes for the guess budgets) and is deleted by a daily job shortly after it ends. |

## Security log, consents and notices

| What | Purpose | Where | Retention |
|---|---|---|---|
| Security log: time, event type, method, provider, IP address, approximate city and country, browser name and version, full user agent text (max. 512 characters, not shown anywhere) | Security notices and investigations | Database, not shown in the app | Deleted after **1 year** by a daily job (fixed); also deleted with the account. See [Security log](security.md#security-log). |
| Audit log: time, kind of change (role changes, member removal, invitation, confirmed double booking), affected object and club, the acting account and, for role assignments and member removals, the affected account (both cleared when that account is deleted), how the change was made, and a snapshot of details such as role names. No e-mail addresses, IP addresses or user agents | Trace who changed permissions or forced a double booking | Database, not shown in the app | Deleted after **180 days** by a daily job (`AUDIT_RETENTION_DAYS`; `0` = off and all entries deleted). The acting account is cleared when it is deleted. See [Audit log](security.md#audit-log). |
| Consent records: accepted document version, time, **IP address**, **user agent** | Proof of consent to privacy policy and terms | Database, shown to the user in the profile | **No time limit**: kept until the account is deleted. The documents themselves stay as long as consent records point to them. See [Legal documents](legal.md#what-is-stored-when-a-user-accepts). |
| Notice mails (new sign-in method, password change, failed sign-ins and others) | Tell the user about security events | Sent by mail | The app keeps no copy. They contain time, IP address, approximate location and browser name. Your mail server's own retention applies. |

Approximate location comes from an offline database on your server (needs `MAXMIND_LICENSE_KEY`, see [Location in security notices](security.md#location-in-security-notices)) or, country only, from a header of your proxy (`CLIENT_COUNTRY_HEADER`). No IP address is sent to an external service for this.

## Clubs, membership and content

| What | Purpose | Where | Retention |
|---|---|---|---|
| Club memberships and roles (including roles a club defines itself); calendar permissions of single members; access of members to private feeds | Authorisation | Database | Until the member leaves or is removed, or the account is deleted. |
| Invitations: invited e-mail address, role, who invited, status, times, hash of the link | Inviting people | Database | Answered or expired invitations are deleted **30 days** after they were answered or expired (daily job, fixed). Also deleted with the club. |
| Personal subscription (secret address, selected feeds and audiences) | "My subscription" calendar link | Database, secret encrypted | Removed when the member leaves the club or the account is deleted. |
| Events, series, templates, locations (venue addresses, map positions), badges, extras, audiences, resources, calendar settings, notes | The club's calendar | Database | Until a club member deletes them or the club or calendar is deleted. Fixed: there is no automatic expiry of event content. |
| Resources (bookable venues) and favourites: a user's favourite resources are stored per user | Quick access | Database | Favourites are removed when the user leaves or is removed from the club, when the resource is deleted, and with the account. Plain members see resources only as busy times without event names, and only when the admin allows it. |
| Calendar setting "simplified" | Hides audiences, extras and badges in the screens for that calendar | Database | It only changes what the screens show; data already entered stays stored. |
| Last editor of an entry (internal audit field, not shown in the API) | Internal bookkeeping | Database | When the editor's account is deleted, the field is cleared; the content stays. |
| Feeds and their secret address (encrypted) | Publishing | Database | Until deleted by an admin. |

Content that members entered (event texts, notes, venue addresses) can contain personal data. The club decides what goes in; you as operator, or the club, may be responsible for it, depending on your setup.

## Account deletion and the personal data download

- **Deleting an account** (profile, after confirming the identity): the account and everything linked to it is deleted from the database: sign-in methods, sessions, security log, consent records, memberships, personal subscription, favourites, connected AI apps. Entries the user created in a club stay with the club; only the "last editor" mark is cleared. The last member and the last admin of a club cannot delete their account until the club is deleted or another admin exists.
- **Backups are not touched.** A deleted account stays in older database backups until those expire. Decide on a backup retention and mention it in your privacy policy. See [Operations](operations.md#backups).
- **Personal data download:** every user can download their data in the profile; you can do it for a user with `app:user:export`. It includes the account, memberships and calendar permissions, access to private feeds, favourite resources, personal subscription settings, sign-in methods (no secrets), consents, security log, audit log entries the user caused, connected apps, sessions, invitations for the user's address and the club content the user last edited. It never includes passwords, secrets, tokens or data of other people. See [Personal data download](security.md#personal-data-download).

## Queue, logs and AI apps

| What | Purpose | Where | Retention |
|---|---|---|---|
| Mail queue: every outgoing mail, including the recipient address and links | Sending mail through the background worker | Database, **encrypted** with a key derived from `APP_SECRET` | Removed once sent. Mails that fail all retries stay in the failed list and are deleted after **30 days** (daily job, fixed). See [The queue](operations.md#the-queue). |
| Application logs | Operation and errors | Container error output (JSON lines) / your log system | In production the app writes only when an error occurs, then together with the log lines that came just before it, so a line can mention the person involved (for example a recipient address of a failed mail). The app does not rotate or delete logs; your log system decides. Known tokens, passwords and codes are masked, but only on a best-effort basis. **Treat logs as sensitive.** |
| Access log of the bundled web server (Docker image) | Operation and abuse detection | Container output / your log system | One line per request with the client IP address, method, address (path and query) and status, but no headers (so no browser or referrer) and with secrets and tokens removed from the query. Typed address-search text is part of the query and appears there. Your proxy in front may log more. Retention is yours. |
| Web server and proxy logs when you do not use the image | Operation | Your web server or proxy | Not controlled by the app. They normally contain IP addresses. Check your hosting settings. |
| AI app connections (MCP): which app, scopes, times, token hashes | Letting AI assistants read the calendar and create drafts | Database | Until the user disconnects the app or it expires (up to 30 days, `MCP_*` settings). Expired entries and apps without a connection are cleaned up daily (a day after expiry; unused app registrations after 30 days). See [AI apps](security.md#ai-apps-mcp). |

## Public feeds and rate limits

- Public and club-internal feed pages and calendar files are served without sign-in. The app does **not** store who fetched a feed. Rate limits keep counters in the cache (files on the server, or Redis when `CACHE_DSN` is set, see [Cache and storage](cache-and-storage.md)). A counter is keyed by the client IP address, for sign-in also by the e-mail address, and for signed-in actions by user id, but the key is stored only as a hash. A counter lasts as long as its window: 1 minute for feeds and token refresh, 15 minutes for sign-in, MFA and confirmations, 1 to 24 hours for registration, invitations, password resets, map and similar limits; the map and address-search caps are counted for the whole instance, not per person. On Redis a counter expires on its own. Your web server or proxy may still log the requests.
- Calendar apps that subscribe to a private feed or a personal subscription send the secret address with every request; keep access logs of your proxy in mind.

## What leaves your server

| To whom | What is sent | When | Configurable |
|---|---|---|---|
| Mapbox (`api.mapbox.com`) | Map area (tile, style and font requests), the coordinates of a venue for static images and for turning coordinates into an address, and the text typed into address search. Your server adds its own access token; it forwards no user id, e-mail address, IP address or browser data. Visitors never contact Mapbox themselves, so Mapbox sees your server's IP address, not the user's. | Only with `MAPBOX_TOKEN`. Results are cached on your server (map images and tiles 30 days, address search 1 hour; defaults, configurable). | Yes: no token, no maps and no address search. See [Mail and maps](configuration/mail-and-maps.md#maps). |
| OpenHolidays (`openholidaysapi.org`) | The chosen country or region of a holiday calendar | When a predefined holiday calendar is created or refreshed (lists cached 7 days). No personal data. | Fixed (use ICS holiday calendars instead, if you prefer). |
| Any address a club admin enters as an ICS holiday calendar | A plain HTTPS request from your server | On creating, refreshing | Admin decision. |
| Google, Microsoft, Apple | Normal single sign-on traffic: the user's browser talks to the provider; your server fetches the providers' public keys and exchanges the sign-in code. The provider learns that the user signs in to your instance. | Only if SSO is configured | Yes: leave the client ids empty. See [Single sign-on](configuration/sso.md). |
| MaxMind | Your account id and licence key when the location database is downloaded. No user data. | Weekly, only with `MAXMIND_LICENSE_KEY` | Yes. |
| Your mail server | All mails with recipient address and content | Always, when mail is used | Your `MAILER_*` settings. |
| Your monitoring system (OpenTelemetry) | Metrics: counts only, no names, addresses or ids. Logs (unless `OTEL_LOGS_EXPORTER=none`): error texts, file paths and stack traces, which may contain personal data in rare cases. | Only with `OTEL_EXPORTER_OTLP_ENDPOINT` | Yes. See [Metrics and logs](telemetry.md#privacy). |

Fonts, emoji data and map libraries are served by your own server; the pages load nothing from third-party hosts.

## Cookies and browser storage

The app sets no tracking, analytics or advertising cookies and uses no third-party scripts.

| What | Purpose | Lifetime |
|---|---|---|
| Browser storage (permanent): `refresh_token` (a sign-in credential) | Keeps the user signed in across tabs and browser restarts | Until sign-out or the end of the session (at most 30 days) |
| Browser storage (permanent): `theme`, `language`, `sidebar_collapsed` | Display preferences | Until the user clears the browser data |
| Browser storage (permanent): recent selections of audiences, extras and badges (`cc:recent:v1:<user id>`) | Sort suggestions in the event form | Until the user clears the browser data; removed for other users at sign-in |
| Browser storage (permanent): unsaved event form drafts (`cc:draft:v1:<user id>:...`: the text the user typed, such as name and note) | Do not lose input on reload | At most 14 days, then discarded when opened; cleared for other users at sign-in |
| Browser storage (this tab only): `sso_code_verifier`, `cc_step_up` (confirmation token for sensitive actions, valid 10 minutes), `cc.invitationToken`, `cc.feedProof` (feed address with its secret), `cc.returnTo`, and two redirect flags | Finishing sign-in, invitation, feed and AI-app flows | Until the tab is closed or the flow ends |
| Browser storage (this tab only): `calendarView:<calendar id>` (shown month or week), `consent-banner-dismissed`, `chunkReloads` | Convenience | Until the tab is closed |
| Cookie `oauth_state_nonce` (HttpOnly, Secure, only sent to the single sign-on addresses) | Binds a single sign-on attempt to the browser | 10 minutes |
| Cookie `oauth_consent_<id>` (HttpOnly, one per connection request) | Binds the connection of an AI app to the browser | Up to 10 minutes; removed after the decision |

These are strictly necessary for the function the user asked for. Whether your jurisdiction needs a notice anyway is for you to decide.

## What to check in your privacy policy

- [ ] Who is responsible (you, the clubs, or both) and how people reach you.
- [ ] The data in the tables above that applies to you: account data, sign-in methods, sessions, security log, consent records with IP address and user agent, memberships, invitations (an address of a person who has no account yet), club content.
- [ ] The purposes: running the calendar, security of accounts, proof of consent, sending mail.
- [ ] Retention: account data until deletion; unconfirmed accounts 30 days; security log 1 year; audit log 180 days; consent records until the account is deleted; answered invitations 30 days; failed mails 30 days; sessions up to 30 days; backups and logs as you configured them.
- [ ] Recipients and third countries: your hosting provider, mail provider, Mapbox (if used), SSO providers (if used), monitoring (if used), and where they are located.
- [ ] Cookies and browser storage (the table above).
- [ ] The rights of users: access and download (profile), correction (profile), deletion (profile), and how to contact you for the rest, including users who cannot sign in.
- [ ] That the audit log of permission changes exists and how long it is kept ([Audit log](security.md#audit-log)).
- [ ] That the security log exists, what it contains and how long it is kept ([Legal documents](legal.md#what-the-security-log-stores)).
- [ ] That AI apps can be connected and what they can read, if you allow them (`MCP_ALLOWED_CLIENTS`).
- [ ] Your backup retention and how deleted accounts are handled in backups.
- [ ] Anything you configured that is not in this list, such as an analytics tool or a proxy that logs requests.
- [ ] Re-check after each upgrade: look at the [change notes](operations.md#updating) and this page, and when you change the documents, see [Changing a document](legal.md#changing-a-document).

!!! note "Not verified"
    The page was written from the app's code at the time of writing. If a future version stores or sends more data, the release notes should say so; compare again after upgrades.
