# NVL Activity

Native audit recording, model capture, historical reads, semantic mappings and bounded merged timelines for PHP 8.4 and Laravel 13. Install `nvl/activity`; Core is the only required NVL package; Activity has no Spatie Activitylog dependency. Spatie Data, TypeScript Transformer, Tenancy and Ownership are not required. Install and explicitly configure `nvl/ownership` when audit facts need owner isolation.

Consumers own Actions, controllers, routes, request validation, resources, DTOs, frontend types and headline segments. Activity registers no HTTP routes. Its useful models and services are the application API.

## Model replacement

Configure `nvl-activity.models.activity_log` before provider boot to select a concrete subclass of `Nvl\Activity\Models\ActivityLog`. Native recording, reads, capture, retention jobs, factories and Ownership adoption use that class. Existing morph aliases remain readable. The selection is immutable for the application lifetime. Subclasses may add attributes, casts, accessors and relations while retaining native UUID identity, required casts, query/persistence hooks and the package ownership declaration. Native invariant listeners are final; add listeners through an observer or a bootable trait. Storage remains package-configured: the selected model must use the native effective table and connection. Added columns require host migrations. This does not replace timeline source models or historical subject/causer classes.

## Event policies

Declare the closed event catalog in `config/nvl-activity.php` before recording or reading. Unknown writes fail. A provider may instead register `ActivityEventPolicy` values with `ActivityPolicyRegistry` during boot; duplicate and late registrations fail after first use.

```php
'events' => [
    'order.approved' => [
        'subject_types' => ['order'], // Use your actual morph alias.
        'actor' => 'required',
        'actor_types' => ['user'],
        'change_fields' => ['status', 'private_note'],
        'metadata_fields' => ['reason'],
        'redacted_fields' => ['private_note'],
        'retention_days' => 365,
        'audience' => 'authorized',
    ],
],
```

`change_fields` and `metadata_fields` default to empty lists, admitting no values; explicit `null` admits any bounded JSON record. Subject and actor type lists default to unrestricted (`null`). Actor mode is `required` (human attribution), `optional`, or `system`; these rules never grant operation authority. Every captured CRUD event also needs a policy. Capture fields must fit those policies.

Audiences are `authorized` (the host read permission), `administrative`, `subject`, `actor`, or `subject_or_actor`. Restricted audiences constrain SQL before counts, limits and hydration. Identity audiences compare the reader's morph type and key to the stored references. An explicit host authorization for `read_all` overrides those audience restrictions within the current ownership scope. Unregistered historical facts still require host read authority and are never purged by policy retention. `retention_days: null` preserves an event forever; the default is 365 days. The caller's purge cutoff cannot shorten an event's minimum retention.

## Authorize direct operations

Bind `Nvl\Activity\Contracts\ActivityAuthorization` in the host container. Its `authorize(Authenticatable|SystemActor $actor, string $ability, Model|ActivitySubjectReference|null $subject = null): void` method must deny unauthorized `record`, `read`, `timeline`, `causers`, `purge` and `adopt` operations by throwing. Missing bindings deny access, including background calls. Pass a persisted authenticatable explicitly or `Nvl\Support\Enums\SystemActor::Background`; null, scalar actor IDs and ambient HTTP authentication never grant authority.

```php
use Nvl\Activity\Services\ActivityRecorder;
use Nvl\Activity\Services\ActivityReader;

$fact = app(ActivityRecorder::class)->record([
    'subject' => $order,
    'event' => 'order.approved',
    'log_name' => 'orders',
    'context' => ['reason' => 'Reviewed'],
    'attributes' => ['status' => 'approved'],
    'old' => ['status' => 'pending'],
], $actor);

$page = app(ActivityReader::class)->paginate([
    'events' => ['order.approved'],
    'per_page' => 20,
    'page' => 1,
], $actor);
$timeline = app(ActivityReader::class)->timeline($order, $actor, 50);
$causers = app(ActivityReader::class)->causers($actor, search: 'Ada', limit: 10);
```

`record(array $entry, Authenticatable|SystemActor $actor): ActivityLog` accepts only `subject`, `event`, `description`, `log_name`, `context`, `attributes`, `old`, `visibility`, `importance`, `resolve_changes` and `batch_uuid`. Subject may be a persisted model, immutable subject reference, or null. Event is a registered lowercase stable alias (or backed enum value), at most 255 characters. Visibility accepts `timeline`, `audit_only`, `hidden`; importance accepts the package enum values. Batch UUIDs must be valid. Actor/source/ownership/primary-key overrides and unknown keys fail before persistence.

Context and diffs are JSON-safe records, with a 64 KiB limit per record and bounded nesting. Null context means an empty record. Omitted diff arrays infer saved model changes for update/status events; explicit null suppresses that side and disables inference. `resolve_changes: false` disables inference. Canonical diffs live only in `attribute_changes` (`attributes` and `old`); `properties` holds context and classifications. Credentials with password, secret, token, API-key, authorization or cookie keys are recursively replaced with `[REDACTED]`. Business metadata keys keep their original spelling.

[PositionalActivityRecorder](src/Services/PositionalActivityRecorder.php) adapts
legacy service or facade calls to the same native recorder. Bind
[ActivityActorResolver](src/Contracts/ActivityActorResolver.php) for legacy
actor IDs or an omitted actor. A resolver supplies an authenticatable principal,
and native authorization still applies. Background authority requires the
explicit enum. A supplied source must agree with the resolved principal.

## Immutable delivery and transaction guarantees

`ActivityRecorder::recordEnvelope(ActivityRecordEnvelope $envelope): ActivityLog` delivers an already-authorized immutable fact. Use it for a domain outbox, not for untrusted HTTP payloads. Its UUID, subject reference, optional causer reference/scalar historical actor ID, event, log name, exact occurrence time and JSON facts define delivery identity. Identical retries return the same row. Reusing an ID with different facts fails, including changes to redacted source values. Historical subjects and actors can be deleted: delivery never rehydrates them as execution authority. Current ownership admission is still mandatory.

Both recording operations transact on the Activity model's actual connection and participate in a host transaction on that connection. Outer rollback removes their writes. A domain outbox on another connection cannot share that atomicity; the consumer owns the cross-connection delivery boundary. The envelope does not create an outbox itself.

## Automatic model capture

Use `HasModelActivity` on host models and register a concrete `ActivityMapping` with `MappingRegistry`. Implement `captureOptions(): ActivityCaptureOptions` with explicit fields, for example `new ActivityCaptureOptions(['name', 'status'])`. Options admit `created`, `updated`, `deleted`, `restored`. Dirty-only capture and empty-change suppression are the defaults. The mapping supplies semantic labels and the default `logName()`, which an explicit capture option can override.

[SpatieActivityCaptureAdapter](src/Services/SpatieActivityCaptureAdapter.php)
reviews Spatie v5 `LogOptions` along with each model's effective lifecycle
events. It maps explicit fields and exclusions, dirty and empty-change flags,
and log names. Review the `unsupported` list before adopting an options result.
Dynamic field discovery, relationship paths, raw field values, custom
description callbacks and unsupported events require an explicit host mapping.
Record the reviewed options in the native mapping and replace the Spatie trait
on that model before enabling NVL capture. A model that uses both traits fails at boot.

Wrap mapped model mutations in an explicit capture scope:

```php
use Nvl\Activity\Services\ActivityCaptureContext;

app(ActivityCaptureContext::class)->run($actor, function () use ($order): void {
    $order->getConnection()->transaction(function () use ($order): void {
        $order->update(['status' => 'approved']);
    });
});
```

Capture validates/authorizes mapped events before model mutation where Laravel provides a before-event, and uses the same explicit actor for the resulting fact. Scope restoration uses `finally`, including nested scopes and reused workers. Mapped capture without a scope fails closed. A host transaction on the shared model/Activity connection makes model and audit writes atomic. Separate Activity storage cannot roll back with a business connection; use a domain outbox for that requirement. With Ownership enabled, automatic capture of an owned model requires Activity storage on that model's connection: Ownership refuses owned writes that span independently committing connections, so the model write itself fails. `nvl:activity:doctor` reports such mapped models under `capture.connection`. Soft restoration emits one `restored` fact with `attributes` only and an empty `old`, as Spatie v5 does. Quiet saves and bulk business-model writes do not emit Eloquent lifecycle events; use explicit semantic recording inside your business transaction for those operations.

## Bounded subject references and event filters

`paginate()` accepts native snake-case filters: `search`, `event`, `events` (up to 100), `causer_id`, `subject_type`, `subject_id`, `subjects` (up to 100 exact `ActivitySubjectReference` pairs), `subject_or_causer`, `created_at_from`, `created_at_to`, `per_page` (1–100), and `page`. Empty `subjects` matches nothing. Dates accept `DateTimeInterface|string|null`; reversed ranges fail. Date-only strings retain midnight precision. Facts store `created_at` and `updated_at` as UTC instants and read them back as UTC `Carbon` values; date strings without an offset are read in the application timezone, and filters and purge cutoffs compare UTC instants. Transport aliases, comma-separated event strings and response envelopes belong to consumers.

`cursor($filters, $actor, $cursor = null)` returns `['items' => EloquentCollection, 'next_cursor' => ?string]` without a total-count query. It accepts the same filters except `page` and orders by timestamp then UUID, preserving microseconds and ties. Pass the returned opaque cursor unchanged; keep the same filters across pages. `find($id, $actor)` returns an authorized fact or null for missing/hidden identities.

Activity and causer search terms contain at most 200 UTF-8 characters, without NUL bytes. `%`, `_`, backslashes and the SQL escape marker are literal text. Matching is case-insensitive through Core's `TextMatcher`, so non-ASCII text such as Bulgarian folds on SQLite and on PostgreSQL under any database collation, including C. Substring search can still scan many stored rows; prefer `cursor` for search interfaces to avoid a total-count query, combine exact event/subject/date filters, and apply host request budgets. A page-size cap is not a database scan bound.

`timeline()` returns a Laravel collection of native models ordered by creation instant, descending morph type and descending native key within that type (numeric for integer keys, lexical for string keys). Source storage and its declared key type must agree, including sortable timestamps and string-key collation. It accepts limits 1–1000, scans at most 5000 base facts in batches of 100, and may return fewer results when the scan bound is reached. Historical visibility and noisy-only updates are filtered before the final limit. Equal timestamps retain distinct events. Missing historical relations safely yield null in service reads. Service reads load soft-deleted subjects only when `nvl-activity.reads.include_soft_deleted_subjects` is true; causers always include them. A soft-deleted (trashed) model remains a valid subject for recording and `timeline()`, including under Ownership, where its trashed row must still belong to the admitted owner.

Custom sources implement `ActivityTimelineSource::query(Model|ActivitySubjectReference): Builder` and `supersedes(): array`. Pass at most ten sources to `timeline(..., sources: [$comments])`. Each source supplies its own subject constraint and canonical database `created_at` ordering; merged rows are ordered by instant, read through each source model's `created_at` cast (uncast text is read in the application timezone); Activity adds native owner admission, a stable key tie-break and an independent row limit. Source models and columns remain consumer-owned. Supersession only applies when that source returns visible rows. Consumers own custom source authorization, sensitive-field selection and presentation. Do not return an unbounded materialized collection or a presentation DTO.

`causers()` searches historical identities the actor may see under the event audience policies, validates integer/UUID/ULID keys, and retains soft-deleted causers where supported. Results are native models with only the primary key and available `name`, `email`, `first_name`, `last_name` columns. Suggestions come from the newest `causer_suggestions.scan_limit` attributed facts, read through the timestamp index. Safe relation hydration batches queries per model type and preserves ownership predicates; schema/admission probes remain fresh and are distinct from protected row-loading budgets.

## Semantic rendering

`MappingRegistry`, `LabelResolver`, `HeadlineRenderer` and `ActivityDiffBuilder` retain model-specific labels, shared event templates, consumer placeholders, scalar/structured diffs and technical-noise suppression. `HeadlineRenderer::resolveHeadline()` returns plain text. `resolveHeadlineParts()` returns the localized template and typed placeholder text for host segments, including the anchor identity on the actor placeholder. Headlines name at most five changed fields and quote up to 255 characters of a value. Escape the text for its output context. `ActivityDiffBuilder::build()` returns a collection of arrays containing `key`, `label`, `old`, `new`, `description`.

### Adopt a Spatie v5 table

Use [ActivitySchemaAdopter](src/Services/ActivitySchemaAdopter.php) with
`nvl-activity.tables.log` set to the existing table on the Activity connection.
Back up the data, stop capture writers, and authorize `adopt` for the operator.
Review `plan($actor)` and its fingerprint, row count, and conflicts. Apply the
approved fingerprint with `apply($actor, $fingerprint)`, then call
`verify($actor, $fingerprint)` before running the native migrations and
switching application capture. The adopter preserves IDs, dates and JSON facts.
It adds missing native indexes and `batch_uuid`, widens PostgreSQL timestamp
precision, and converts PostgreSQL `uuid` morph ids (`subject_id`, `causer_id`) to the
native `varchar(255)` where needed, so subject existence queries compare text with text. Reuse the same reviewed plan after an interrupted
attempt if the source facts have stayed unchanged. Enable native Ownership
through its own reviewed adoption workflow after schema adoption.

Alternatively, for checkpointed batches with an explicit activate step, start with `php artisan nvl:adopt activity plan`; [UPGRADING](UPGRADING.md) lists the full sequence.

## Retention and recovery

`ActivityPurgeDispatcher::dispatch(ActivityPurgeCriteria $criteria, Authenticatable|SystemActor $actor): int` authorizes and queues one bounded job in the currently admitted owner scope. `count($criteria, $actor): int` previews that same scope. `ActivityPurgeCriteria` validates on construction, including direct `new ActivityPurgeCriteria(...)`: exactly one of `days` (positive) or `before`, parseable dates, and `after` earlier than the cutoff. It also validates allowlisted filters. Important evidence is protected unless explicitly included.

Job dispatch and `ActivityLogPurgeQueued` publication follow the Activity connection's outer commit; rollback discards both. These local callbacks are not a durable outbox: a process crash after commit can lose a retention request. Once queued, `PurgeActivityLogsJob` retains captured native ownership, partition-specific locking, bounded chunks, exception backoff, lock-contention retry and failure reporting. One run deletes at most 10,000 rows, releases its lock and dispatches a continuation carrying its cursor, so a run stays far below the job timeout. Hosts run reviewed per-owner scopes; there is no implicit global worklist or Tenancy fallback. The built-in `retention.schedule` runs `nvl:activity:purge-system` without an owner scope, so it cannot work while Ownership captures Activity facts: the command fails on every run and `nvl:activity:doctor` reports `retention.schedule` as an error. Keep `retention.schedule.enabled` false there and dispatch retention from each reviewed owner scope instead.

Operational commands: `nvl:activity:purge`, `nvl:activity:purge-system`, and `nvl:activity:doctor`. Purge commands use the explicitly authorized background principal. Schedule retention only after configuring the host policy, durable queue, shared lock store and queue visibility timeout (`retry_after` on the queue connection) longer than the job timeout. `ActivityDoctor::inspect()` returns bounded diagnostic arrays. Run the package tests with `php tools/run-package-tests.php activity --concurrency=1` in the suite workbench.

Retired `name`, `causer_suggestions.type_attribute`, `causer_suggestions.label_attribute`, `causer_suggestions.sublabel_attribute`, `retention.external_visibility_timeout_seconds` and `retention.allowed_purge_options` defaults are no longer advertised: they had no runtime effect. Native criteria, retention floors and host policy authorize purging. `batch_uuid` is opaque audit correlation metadata, not a searchable batch filter or a separate retention partition.

## Ownership and direct model reads

`ActivityLog` is an immutable-owner captured fact. Optional Ownership supplies admission, quarantine/adoption, safe queries and worker restoration. Removing/disabling the valid runtime cannot expose previously adopted storage. Subject/causer relations use canonical declared storage and fixed causer projections. Caller-supplied relations and changed identities are re-admitted. Native Eloquent update, upsert, quiet update, truncate and deletion APIs reject changes to persisted facts; only native retention may delete. This protects package APIs, not privileged raw SQL or database administration. Direct queries retain ownership safeguards but do not substitute for service authorization, policy validation or safe projections. Use services for application operations.

See [upgrade notes](UPGRADING.md) and [events](docs/events.md). The supported consumer catalog is `resources/consumer-api.json`.

Shared [service contracts, model extensions and composition](https://github.com/nvl-laravel-suite/laravel-suite/blob/main/docs/consumer-api.md) apply alongside the package-specific rules above.
