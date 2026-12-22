# Changelog

## Unreleased

### Added
- Project CRUD screens, role policies (owner/admin/member matrix), members index
  with role changes and removal, and a tenant check in route-model binding (404 for another
  workspace's id, even with the scope bypassed).
- Last-owner guard that locks the owner rows, verified with concurrent mutual demotions
  against PostgreSQL.
- CI on PHP 8.3 and 8.4 with a 90% coverage gate.

### Changed
- Inside `withoutTenancy()`, an INSERT, UPDATE, DELETE, TRUNCATE or row lock
  (`lockForUpdate()`, `sharedLock()`) on a tenant-owned table now throws
  `TenantBase\Tenancy\Exceptions\BypassWriteRefused` before it is sent. Since the bypass became
  read-only in the database, such statements matched no other tenant's rows and reported
  success, so a caller never learned its write had been dropped. This includes writes to the
  active tenant's own rows from inside a bypass: do those through `Tenancy::runAs($tenant, ...)`,
  which lifts the bypass for its callback. Landlord tables (`tenants`, `users`, framework
  tables) are unaffected.

### Fixed
- The `database` cache store ran inside the tenant request transaction, so a request that
  ended in a client error (403, 422, 429, a validation redirect) rolled back what it had
  cached, and a contended `Cache::lock()` aborted the request transaction on PostgreSQL. The
  store now uses its own connection, `pgsql_cache` (same database, second connection per
  process), so it behaves as Redis or files would. Set `DB_CACHE_CONNECTION=pgsql` to keep the
  old behaviour.
- Deleting a project while another request created one with the same name could deadlock, and
  PostgreSQL then failed one of the two requests. Deletes now lock the usage counter before
  the row, the same order creates use (`UsageMeter::lock()`); member removal follows it too.
- `withoutTenancy()` is now read-only in the database, not only by convention: the bypass moved
  out of the shared `USING` clause into a `FOR SELECT` policy (new migration). Before, an
  unscoped DELETE inside the bypass removed every tenant's rows, because DELETE has no
  `WITH CHECK`.
- `Tenancy::runAs()` called inside `withoutTenancy()` (a landlord loop doing per-tenant work) no
  longer keeps the bypass on: the callback sees its one tenant, where it used to read every
  tenant's rows. The bypass is restored when the callback returns.
- Deleting the same project, or removing the same member, twice at once (a double-clicked
  button) gave the plan slot back twice, letting the workspace go over its limit. Both now lock
  the row first and do nothing when it is already gone; member removal also checks the
  last-owner rule against the current role rather than the copy loaded earlier.
- Jobs on the `deferred` and `background` queue connections now keep their tenant and wait for
  the request transaction: a tenant-aware job no longer fails with `MissingTenantContext` after
  the response, and a request that rolled back (including a validation redirect) no longer runs
  the jobs it dispatched.
- Route-model binding ran before the tenant context was set, so every `/{model}` URL failed
  with `MissingTenantContext`; the tenancy middleware now runs before `SubstituteBindings`.
- Changing a member's role checked the last-owner rule against the copy loaded at the start of
  the request, so a member promoted to sole owner meanwhile could be demoted to leave the
  workspace with no owner. Role changes now lock the member and owner rows and decide on the
  current role, like member removal.
- Registering with an address that differed from an existing account only in case
  (`Ada@Example.com` after `ada@example.com`) passed validation and then failed with a 500 on
  the unique index. The address is lowercased before validation, and a signup that loses the
  race to the index gets the usual "already taken" error.
- The workspace picker linked to suspended workspaces, which answer every request with 403. They
  are now listed as suspended, without a link.

## Initial foundation

- PostgreSQL row-level security, tenants, memberships, tenant resolution and context,
  provisioning, `tenant:create`, and the raw-SQL isolation proof.
