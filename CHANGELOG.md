# Changelog

## Unreleased

### Added
- Project CRUD screens, role policies (owner/admin/member matrix), members index
  with role changes and removal, and a tenant check in route-model binding (404 for another
  workspace's id, even with the scope bypassed).
- Last-owner guard that locks the owner rows, verified with concurrent mutual demotions
  against PostgreSQL.
- CI on PHP 8.3 and 8.4 with a 90% coverage gate.

### Fixed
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

## Initial foundation

- PostgreSQL row-level security, tenants, memberships, tenant resolution and context,
  provisioning, `tenant:create`, and the raw-SQL isolation proof.
