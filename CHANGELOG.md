# Changelog

All notable changes to the Audit extension will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.5.0] - 2026-12-03

### Added
- **Route switch `audit.routes_enabled`** (env `AUDIT_ROUTES_ENABLED`, default on). Switching it
  off removes the extension's HTTP routes (`GET /audit-logs`, `GET /audit-logs/{uuid}`) while
  recording, the services and `audit:prune` keep working, for hosts that mount their own API. It
  is a framework route switch declared by `AuditServiceProvider::register()`
  (`AuditServiceProvider::ROUTE_SWITCHES`), so its value is part of the cached route table's
  signature and flipping it rebuilds the table.

### Fixed
- **`AUDIT_ROUTES_ENABLED=false` now takes effect under the route cache.** The provider loaded
  the routes behind a plain `config('audit.routes_enabled')` check, which the route cache's
  signature does not cover, so turning the env var off left the read API live until the route
  cache was cleared. The route switch above replaces that check.

### Upgrade notes
- Requires `glueful/framework` ^1.96.0 (route switches).
- No behaviour change by default: the switch is on, so the routes register as before.
- No configuration changes: the same `audit.routes_enabled` key and `AUDIT_ROUTES_ENABLED` env var.

## [1.4.1] - 2026-09-08

### Fixed
- **The audit log lists newest first, including rows that share a second.** `occurred_at` is
  second-precision and one action (a login, a first-run setup) writes several rows within one
  second; ordered by `occurred_at` alone those ties came back in storage order — arbitrary on
  PostgreSQL, so a burst read backwards in the admin. The insertion `id` now breaks ties.

## [1.4.0] - 2026-08-17

### Added
- Declares the Glueful schema manifest (migration descriptors, requires.extensions, structural
  verifier); requires framework >=1.79.0 for schema-on-enable participation. Migrations are now
  registered by the manifest, not by provider boot.


## [1.3.0] - 2026-06-30

### Fixed
- **Logout rows now resolve the actor's display label.** `SessionDestroyedEvent` fires after the
  request principal is gone (the actor resolves to `system`), so 1.2.0's "label from the request
  actor" never engaged — `actor_label` was left null and the UI showed only the uuid.
  `onSessionDestroyed` now resolves the label from the event's user uuid via `UserProviderInterface`,
  the way login records its username.
- **`AuditableEvent` rows (e.g. collection schema/row changes) resolve the actor label** from the
  event's own actor uuid when there is no request principal, instead of degrading to the uuid.

### Changed
- **`ActorResolver` is now store-aware.** When the request principal carries only a uuid — the common
  JWT case, with no email/username — `resolve()` backfills a human-readable label from the user store
  (`UserProviderInterface`) before falling back to the uuid. A new public
  `ActorResolver::labelForUuid()` centralises this lookup (previously duplicated in `AuditSubscriber`).

### Upgrade Notes
- `ActorResolver::__construct()` now requires `Glueful\Bootstrap\ApplicationContext`. The resolver is
  autowired via `AuditServiceProvider`, so DI-resolved usage is unaffected; only direct instantiation
  (e.g. in tests) needs the new argument.

## [1.2.1] - 2026-06-28

### Fixed
- **Entity audit rows fall back to the row's `created_by`/`updated_by` actor when no HTTP request is
  resolvable.** Database CRUD events (`EntityCreated/Updated/Deleted`) carry no actor and previously
  relied solely on request resolution, so writes that fire outside a resolvable request scope — e.g.
  blob/media uploads and deletes — were attributed to `system`. The subscriber now falls back to the
  affected row's `created_by`/`updated_by` and resolves a display label via `UserProviderInterface`.
  Request resolution still wins when present.
- **Actor display label is resolved from the uuid when the request carries only an identifier.** Auth
  middleware often exposes just the actor uuid (no email/username) on the request, so the resolved
  label degraded to the bare uuid. The subscriber now backfills a human-readable label
  (email/username via `UserProviderInterface`) whenever the actor is known but the label is missing
  or equals the uuid — so audit rows show a real user across all request-resolved events.

## [1.2.0] - 2026-06-26

### Added
- **`AuditableEvent::auditActor()`** — an event can now supply its own actor (`{uuid, label}`) as a
  fallback for when there's no HTTP request to resolve one from (after-commit dispatch, CLI, queue
  workers). Request resolution still wins when present (it carries the display label); the event actor
  only fills in rows that would otherwise be attributed to `system`. `AuditableEventDefaults` returns an
  empty actor, so existing events keep their behaviour without changes.

### Fixed
- **Logout rows now record an actor label, not just the uuid.** `SessionDestroyedEvent` carries no
  username, so `onSessionDestroyed` left `actor_label` null and the UI fell back to showing the uuid —
  inconsistent with login, which records the username. It now takes the label from the resolved request
  actor (logout is an authenticated request).

## [1.1.0] - 2026-06-26

### Added
- **`AuditableEvent` — a first-class extension point so apps record their own events.** Any event
  implementing `Glueful\Extensions\Audit\Contracts\AuditableEvent` that is dispatched on the framework
  event bus is recorded automatically: the subscriber listens on the interface (the framework's
  `InheritanceResolver` delivers every implementer) and fills in the actor + request context, while the
  event supplies action / category / target / changes / metadata. No per-app subscriber and no reference
  to the recorder are needed — the right way to audit content / exports / billing and other writes that
  don't go through `BaseRepository`. The `AuditableEventDefaults` trait supplies no-op defaults so a
  simple event only defines `auditAction()` + `auditCategory()`. New `capture.custom` toggle (default
  `true`).
- **`AuditRecorderInterface`** — the write seam, bound to the concrete `AuditRecorder`. Apps that prefer
  not to couple an event to this package can type-hint it and record from their own subscriber.

## [1.0.0] - 2026-06-25

Initial release — an event-sourced, append-only audit trail.

### Added
- **`audit_logs` table + migration.** One normalized row shape (`occurred_at`,
  `actor_uuid`/`actor_label`, `action`, `category`, `target_type`/`target_uuid`/`target_label`,
  `changes`, `context`), indexed for the global feed, per-actor, and per-target queries. No FKs
  (soft references to actors/targets in other packages).
- **`AuditSubscriber`** — records framework entity writes (`EntityCreatedEvent` / `EntityUpdatedEvent` /
  `EntityDeletedEvent` → `created` / `updated` / `deleted`) and auth/security events (`login`,
  `login_failed`, `logout`, `rate_limit_exceeded`, `security_violation`). The actor is resolved from the
  current request's authenticated principal (the always-present `'user'` attribute); CLI/system writes
  record `actor = system`. Deletes record `changes = null` (no full snapshot); updates carry a redacted
  before/after diff.
- **`AegisAuditSubscriber` (optional)** — when `glueful/aegis` is installed, records the six RBAC domain
  events *semantically* (`role_assigned`, `role_revoked`, `permission_assigned`, `permission_revoked`,
  `role_permission_assigned`, `role_permission_revoked`) with the role/permission slug + any resource
  filter/expiry in `context`, instead of raw `user_roles` pivot writes. Aegis is a **soft dependency**:
  absent it (or with `capture.rbac = false`), the subscriber isn't registered and audit still records
  core/auth/entity events. The RBAC assignment pivots are suppressed from generic capture only while the
  semantic subscriber is active (no double-recording; no silent drop).
- **Read-only HTTP API** — `GET /v1/audit-logs` (filter by `actor`/`action`/`category`/`target_type`/
  `target_uuid`/`from`/`to`, paginated) and `GET /v1/audit-logs/{uuid}`, both gated by the new
  `audit.view` permission. Append-only — no write/update/delete routes.
- **`audit:prune` retention command** + `config/audit.php` (kill-switch, capture toggles, ignore/pivot
  table lists, redaction patterns, retention horizon).
- **Safeguards:** a raw-insert recursion guard (the recorder never uses `BaseRepository`, so an audit
  write can't audit itself), recursive sensitive-field redaction in `changes`/`context`, an auth-event
  token allow-list (no access/refresh token value can reach a row), and best-effort, non-throwing
  recording (an audit failure never breaks the audited operation).

### Requirements
- `glueful/framework >=1.63.0` (for `EntityDeletedEvent` + the protected `BaseRepository::dispatchEvent()`).
- Suggests `glueful/aegis >=1.13.0` for semantic RBAC audit rows (optional).
