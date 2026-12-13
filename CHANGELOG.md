# Changelog


All notable changes to `nvl/content` are documented here.

## [Unreleased]

## [8.2.0] - 2026-12-13

<!-- NVL GENERATED CHANGES START -->
### Changed

- align nvl/activity and all remaining packages with PostgreSQL morph safety, --json doctors, and extendable factories
<!-- NVL GENERATED CHANGES END -->

## [8.1.0] - 2026-12-13

<!-- NVL GENERATED CHANGES START -->
### Changed

- add suite-wide PostgreSQL morph safety, batch APIs, caching, and orphan/retention lifecycle
<!-- NVL GENERATED CHANGES END -->

## [8.0.1] - 2026-12-10

<!-- NVL GENERATED CHANGES START -->
### Changed

- harden all 26 packages, sync v8 docs and Boost skills for production
<!-- NVL GENERATED CHANGES END -->

## [8.0.0] - 2026-12-09

### Breaking Changes

- Advance to NVL Light family 8.0.0 and remove multi-tenant `nvl/ownership` isolation, adoption adapters, and `HasOwnership` model coupling.

## [7.3.1] - 2026-12-07

### Fixed

- `ContentBlocks::publish()` now persists validated translation payloads, prunes obsolete locale rows and reloads the block's `translations` relation before synchronizing placements and recording the `Published` revision snapshot, so publish-time localized normalization and defaults are retained instead of discarded.
- `ContentServiceProvider` now ships and registers the fallback `nvl-content::blocks.default` Blade view (publishable under the `nvl-content-views` tag), so `rendering.strict_views`, `ContentDoctor` and default-view rendering work out of the box without manual host view namespace registration.
- `ContentReader::resolveScopes()` now authorizes `ContentAbility::View` for every matched block in addition to `ContentAbility::Render`, preventing private or otherwise unauthorized blocks from being exposed (or counted for overflow) under a coarse `Render` policy.

<!-- NVL GENERATED CHANGES START -->
### Changed

- Wave 4 correctness, security, and skill fixes across 8 packages
<!-- NVL GENERATED CHANGES END -->

## [7.3.0] - 2026-11-17

### Fixed

- `date_time` string fields accept RFC 3339 fractional seconds of any precision (`2026-01-01T10:00:00.123Z`, as produced by JavaScript `toISOString()`, and seven- or nine-digit values such as `2026-01-01T10:00:00.123456789Z`) and reject offsets without a colon such as `+0000`, matching the published JSON Schema `date-time` format. The stored string keeps every digit.
- `importSnapshot()` replaces copied Media IDs only in `media` and `media_collection` fields, including those nested in objects, repeaters, tables and lists. It used to replace every equal string, so text, JSON values and repeater `_key`s that matched a Media UUID were rewritten too.
- Publishing a list whose item is `required` rejects `null`, empty and whitespace-only items, as the generated JSON Schema does. Drafts and optional items are unchanged.
- Definition sync keeps the original `orphaned_at` of rows that were already orphaned instead of restamping them on every sync.
- `ContentReader::exportForCopy()` and `importSnapshot()` accept catalog owners with integer keys.

### Changed

- `rich_text.maximum_input_length` counts characters instead of bytes, so the runtime agrees with the generated JSON Schema `maxLength`. Multibyte text up to the limit is now accepted; the sanitizer input bound is four bytes per allowed character. The limit also applies to the sanitized value that is stored, so input that sanitizing lengthens past the limit (`&` becomes `&amp;`) is rejected instead of storing a value the schema rejects.

<!-- NVL GENERATED CHANGES START -->
### Changed

- consumer-audit fixes across the suite, UTC timestamps, core/forms release ordering
<!-- NVL GENERATED CHANGES END -->

## [7.2.0] - 2026-11-17

### Changed

- Require `nvl/core` 7.3.0, whose `TestServiceHosts` the package test fixtures use for disposable database and Redis hosts.

<!-- NVL GENERATED CHANGES START -->
### Changed

- native-only fixtures, storage-aware PostgreSQL filters, core 7.3 floors
<!-- NVL GENERATED CHANGES END -->

## [7.1.0] - 2026-11-16

### Changed

- The Boost API reference lists the `withJoinedTranslation` scope inherited from `nvl/translatable` 7.1.0.

<!-- NVL GENERATED CHANGES START -->
### Changed

- adoption flow, PostgreSQL proof, release health and 7.2 floors
<!-- NVL GENERATED CHANGES END -->

## [7.0.5] - 2026-11-13

### Fixed

- Harden owner deletion bridge cleanup and `ContentDoctor` definition migration diagnostics under configured database connections.

<!-- NVL GENERATED CHANGES START -->
### Changed

- harden package runtime safety, PostgreSQL portability and test performance
<!-- NVL GENERATED CHANGES END -->

## [7.0.4] - 2026-11-11

### Fixed

- Definition sources (or the compiled cache) are loaded on first use of the definition registry instead of on every boot, so requests that never touch Content read no definition file. Invalid sources and a missing required cache are now reported on first use and by `nvl:content:doctor`.
- The configured block model's capabilities are validated on first use of the model registry instead of on every boot.
- A public-only render never returns a signed URL for private Media, including when a privileged actor requests it.
- A reused block or placement key is reported as invalid input instead of a database constraint error.
- Numeric strings for `expected_revision` and `sortOrder`, and malformed reorder items, are rejected by validation instead of raising a type error or a false stale-revision conflict.
- Block, placement, region and scope identities and hex colors ending in a line break are rejected.
- A malformed block or placement identifier is treated as not found on every database driver.

<!-- NVL GENERATED CHANGES START -->
### Changed

- harden block casting, boot and definition handling
<!-- NVL GENERATED CHANGES END -->

## [7.0.3] - 2026-11-10

### Changed

- Remove the obsolete Spatie Laravel Data development dependency. Content regression fixtures now use native validation, arrays and explicit projections without TypeScript transformer attributes.

<!-- NVL GENERATED CHANGES START -->
### Changed

- retire Spatie Data test dependency
<!-- NVL GENERATED CHANGES END -->

## [7.0.2] - 2026-11-09

### Changed

- Refresh the inherited Ownership deletion API reference for ordinary models and native pivots.

<!-- NVL GENERATED CHANGES START -->
### Changed

- refresh inherited ownership deletion contracts
<!-- NVL GENERATED CHANGES END -->

## [7.0.1] - 2026-11-05

### Fixed

- Require HTML Sanitizer `^7.4.23 || ^8.1.11` so new and lowest-dependency installations exclude the affected URL and media sanitization releases disclosed on November 4, 2026.

<!-- NVL GENERATED CHANGES START -->
### Changed

- require patched HTML Sanitizer releases
<!-- NVL GENERATED CHANGES END -->

## [7.0.0] - 2026-11-03

- Adopt the reviewed NVL 7 family for PHP 8.4+ and Laravel 13, with compatible required and optional NVL peers. Review the package upgrade guide before deployment.

### Changed

- Align NVL peers and consumer contracts on the coordinated 7.x line. Review [UPGRADING.md](UPGRADING.md) for adoption and application-owned integration requirements.
- Require patched HTML Sanitizer versions in lowest-dependency installations.

## [6.0.1] - 2026-10-21

### Changed

- Share configured ContentBlock registration, queue capture and native backfill. Delegate retained legacy model stamping through the compatibility boundary.
- Require optional Ownership >=6.0.1 when installed so new shared backfill callers cannot resolve an older runtime. Require Core >=6.0.1 for the shared model, queue or compatibility implementation.

## [6.0.0] - 2026-10-20

### Changed

- Integrate configured models and canonical ownership for blocks, placements, translations and cache compositions. Preserve package parent constraints, source transaction boundaries and release-token behavior.
- Align required/development NVL peers on `^6.0`, optional peer conflicts on major 6, and `dev-main` on `6.x-dev`. Review [UPGRADING.md](UPGRADING.md) before rollout.

## [5.0.1] - 2026-10-08

### Changed

- Correct published-family verification and adoption guidance for local Dagger CI; runtime contracts are unchanged.
- Preserve released migrations in upgrade guidance instead of advising edits to original creators.


## [5.0.0] - 2026-10-08

### Added

- Added focused injectable contracts for all 27 selected public workflows, with native signatures and conditional defaults preserving host bindings. Added the scoped 24-method `ContentContract` and routed the Content facade through it.


### Changed

- Classify the supported consumer PHP surface with explicit source annotations and restrict package model handles to declared identity and in-memory read fields; preserve existing workflow behavior and concrete signatures.
- Isolate owned cache and lock keys under `nvl:content:`; preserve generic host entries and explicit store choices.

- Adopt lockstep major 5 with required and development NVL peer floors of `^5.0`.
- Use Laravel morph identity for placement owners without adding host morph aliases.
- Preserve portable owner validation and native polymorphic relationship queries.
- Review [UPGRADING.md](UPGRADING.md) before adopting the new names and infrastructure boundaries.

## [2.2.1] - 2026-09-26

### Documentation

- Clarify public support, contribution, and private security reporting paths.

## [2.2.0] - 2026-09-25

### Changed

- Prepare `nvl/content` for independent Composer and Git publication; require `nvl/core` for shared Support and Data services.

## [2.1.1] - 2026-09-23

### Fixed

- Align generated Content JSON Schemas with published-value requirements for
  non-empty required fields and preserve field-local JSON Schema references.

## [2.0.1] - 2026-09-22

### Changed

- Refreshed generated TypeScript declarations to include the existing content
  composition `formatVersion` field.
- Added opt-in tenant ownership for blocks, translations, revisions, and
  placements while keeping synchronized definitions platform-owned.
- Added canonical owner/Media/reference composition checks and tenant-bound
  format-2 snapshot capture, rendering, and explicit legacy conversion.
- Added bounded adoption, schema diagnostics, final constraints, and local
  two-tenant fixtures without changing disabled behavior.

- Revalidate final block and placement override values during block updates,
  publication, and definition migration, including retained placements on
  soft-deleted owners.
- Permit partial optional locale translations once every configured required
  publication locale is complete; continue validating every supplied value.
- Maintain placement override Media associations through placement and block
  mutations, unplacement, and owner hard deletion, with a stable
  `nvl-content-placement` morph alias and transactional cleanup rollback.
  Soft deletion retains placements and their usages.
- Capture publishing snapshots under composition and row locks, freezing the
  validated, normalized final values with empty overrides. Overrides may
  satisfy required fields; existing snapshots remain readable and Media and
  reference delivery still resolve at render time.
- Document canonical resynchronization for pre-existing placement override
  Media references in the README upgrade guidance.

## [2.0.0] - 2026-08-29

### Changed

- Changed Content block and placement reads across Actions, the Content engine,
  and its facade from Eloquent models to `ContentBlockData` and
  `ContentPlacementData` while retaining mutation identity contracts.
- Established Content Actions and editor projections as the 2.0 consumer
  boundary; direct consumer Content-model queries now fail Suite audit.

## [1.0.7] - 2026-08-22

### Changed

- Aligned the documented runtime requirement with the PHP 8.4+ package
  baseline.
- Extracted recursive normalized-value rendering into a focused renderer while
  retaining the validator's existing rendering entry point for compatibility.

## [1.0.5] - 2026-08-12

### Changed

- Released unchanged under the suite's shared version.

## [1.0.2] - 2026-08-12

- Adds a bounded non-paginated scope-resolution contract with ordered fallback,
  locale resolution, publication/visibility enforcement, explicit overflow,
  authorization query scoping, and `scope in [...]` catalog filtering.
- Adds source-controlled block definitions and deterministic synchronization.
- Adds localized blocks, scoped reuse, placements, trees, revisions, and optimistic concurrency.
- Adds built-in and custom field adapters, JSON Schema validation, safe rich text, media and reference fields.
- Adds canonical semantic `link`, `button`, `image`, `heading`, and `banner`
  presets, compiled preset/definition JSON Schemas, typed render DTOs and
  enums, safe relative URIs, and an authorized preset catalog/API.
- Separates internal source definitions from typed compiled definition DTOs,
  makes preset fields and snapshot block/schema graphs strongly typed, and
  publishes those exact recursive contracts through `nvl/data` TypeScript
  generation.
- Adds final locale-resolved preset validation and JSON Schema customization;
  published non-decorative images require accessible alt text, and relative
  semantic links reject backslashes.
- Supports localized leaves inside structured values with schema-aware
  field-level fallback while preserving base Media, links, layout, and stable
  repeater structure across live and snapshot rendering.
- Adds headless DTO rendering, Blade components, optional APIs, doctor and publishing commands.

## [1.0.0] - 2026-08-08
- Adds bounded immutable composition snapshots with canonical integrity hashes
  and current Media/reference resolution for publishing consumers.
- Shares Translatable's exact locale fallback chain for live and snapshot
  rendering, rejects remote JSON Schema reference variants, and guards view
  publication from traversal and symlink escape.
- Binds snapshot integrity to owner identity and validates missing parents,
  regions, depth, size, and cycles during render.
- Prevents hidden/private/unpublished parents from promoting otherwise visible
  descendants into a composition.
- Adds definition discovery, owner placement inspection, authorized draft
  preview, and revision-safe placement removal Actions and API routes.
- Uses string-compatible actor columns, localized Media associations, typed
  private Media projections, bounded definition discovery, safe URL schemes,
  and same-connection checks for atomic Content/Media writes.
- Makes patch semantics the non-destructive update default and expands strict
  diagnostics for schema columns, indexes, routes, views, definitions, and
  database connections.
- Adds revision-safe block restoration as a draft with transactional Media
  reattachment and an after-commit restored event.
- Excludes tests, static-analysis configuration, coverage output, and test-run
  caches from release archives; the family archive gate rejects build-only
  files.
- Strictly compiles definition keys, property types, recursive field
  structure, reference aliases, and JSON Schemas at boot, and requires version
  progression for contract changes.
- Preserves nested placement override intent, rejects normalized locale
  collisions, shares the request-scoped Content locale, and recursively bounds
  arbitrary JSON, metadata, reference, and snapshot payloads.
- Adds stable API error codes, PATCH support, JSON object/list fidelity,
  recursive generated schema/snapshot types, and optional TypeScript mutation
  properties that match PHP defaults.
- Delegates real Pages/Templates actors into Content, supplies complete
  owner-aware reference contexts, and serializes placement tree mutations with
  atomic owner-group locks.
- Replaces owner resolver classes with registered Content-capable Eloquent
  models, adds the `HasContent` relationship trait and model-first facade, and
  makes named composition groups first-class across persistence, APIs,
  rendering, locks, and immutable snapshots.
- Completes the facade with revision-safe create, update, publish, archive,
  delete, and restore block lifecycle methods.
- Adds deterministic sequential definition migrations with authorized dry-run
  plans, exact-revision atomic batches, final schema/translation/Media
  validation, migrated revisions/events, strict doctor coverage, and
  `definition_migration_required` conflicts instead of silent version adoption.
- Adds one generated `ContentEditorData` bootstrap contract and management API
  endpoint for consumer-owned Filament and other headless editors.
- Hardens lifecycle/query authorization, definition-sync locking, definition
  and placement migrations, migration-table ownership, semantic schema
  diagnostics, private Media delivery, structured localization, default and
  normalized-payload validation, URI-scheme safety, and generated JSON Schema
  parity with focused regression coverage.
