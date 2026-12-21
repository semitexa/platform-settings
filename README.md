# semitexa/platform-settings

System settings store for modules with per-tenant isolation.

## Install

Included in every project created by the installer (https://semitexa.com/install.sh).

## Purpose

Provides a key-value settings store scoped by module and optional tenant. Any module can persist its own configuration through `SettingsStoreInterface`. When tenancy is active, settings are automatically isolated per tenant.

## Role in Semitexa

Depends on Core, ORM and Update (a data patch backfills `tenant_id`). Used by platform modules to store runtime configuration.

## Key Features

- `SettingsStoreInterface` contract: `get`, `set`, `getAll`, `remove`, `has`, `claim` per module key, plus `*ForUser` variants for personal settings
- `PersonalSettingClaimsInterface` contract: `claimForUser` writes a personal setting only if it still is what the caller read, so two tabs cannot drop each other's change
- `AuditedSettingsStoreInterface`: `setBy` records who made a change, `setManyBy` writes several keys of a module all or none, and `describe` returns a key's value with `updatedAt` and `updatedBy` (what an admin page shows as "changed at X by Y"). A plain `set` names nobody, so it clears the author
- Automatic tenant isolation via `tenant_id` scoping
- JSON-serializable values (scalar, array, object)
- ORM-backed persistence (`platform_settings` table, auto-synced via `orm:sync`)
- Without a tenant context, settings are stored under the `default` tenant

## Notes

Settings are scoped by `(tenant_id, user_id, module_key, key)`; `user_id` is NULL for module-wide settings. Module keys identify the owning package (e.g., `platform-user`). Modules interact programmatically via the injected `SettingsStoreInterface`.
