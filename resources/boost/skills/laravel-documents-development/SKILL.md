---
name: laravel-documents-development
description: >
  Configure and apply the Laravel Documents package in Laravel applications.
license: AGPL-3.0-only
metadata:
  author: Patrick Henninger
---

# Laravel Documents

Use this skill when a Laravel application needs to integrate the Laravel Documents package.

## Primary Goal

- Apply the public API of `skyraptor/laravel-documents` in the smallest correct way.

## Workflow

### 1. Inspect the application

- Identify the subject, Blade view, PDF backend, storage, and queue configuration.
- Install the selected backend's dependencies. `spatie/laravel-pdf` ^2.10 is required;
  Browsershot, versioned storage, and progress packages are optional.

### 2. Define and generate the document

- Extend `Documents\Document`, set `$view` and optionally `$disk`, and implement
  `path()` and `data()`. `render()` resolves data and returns immutable,
  serializable `RenderedDocument` input.
- Import `Facades\Documents`. `Documents::generate($document)` returns an
  immutable `GeneratedDocument`; read PDF bytes from `contents`. Pass that
  result to `Documents::publish($generated)` to store it without rendering or
  generating again. Alternatively, `Documents::publish($document)` completes
  all stages once.
- Create jobs with `Documents::makeJob($document)` and dispatch explicitly, or
  use `makeJobIfChanged()` and dispatch its non-null result. Both accept
  `connection:`, `queue:`, and `job:`; the explicit job overrides the document's
  job, which overrides the storage default. Built-in jobs retain their connection
  and queue defaults for omitted or null overrides.
- The facade resolves injectable `DocumentWorkflow`; it accepts rendered input
  to skip rendering and generated input for publication to skip generation too.
  The low-level `DocumentGenerator` accepts only `RenderedDocument` and returns
  `GeneratedDocument`; `DocumentPublisher` accepts only `GeneratedDocument`.
- Override `Document::metadata()` to return immutable `DocumentMetadata` with
  title, author, subject, keywords, creator, and creation date. It is captured
  with HTML, affects the fingerprint, and replaces builder metadata. A null
  result leaves builder metadata intact but does not freeze or fingerprint it.
- Use `Documents::publishWithResult()` (or the publisher's method for generated
  input) to distinguish `DocumentPublicationStatus::Published` from
  `Superseded`. The result's `version` may be null even when published; failures
  still throw. Existing `publish()` returns null for either an unversioned write
  or a superseded attempt. An outcome describes the attempt, not the target's
  future availability or freshness; map it to an HTTP response in the application.
  Application tests can mock the facade with `Documents::shouldReceive(...)`.
- Read the current PDF with `get()` and check it with `exists()`; these do not
  render the view. A queued job contains the snapshot, not the document or model.
- `DocumentSnapshotCache::changed($rendered)` compares the cached snapshot, not the PDF, external assets, or
  settings changed under an existing configuration identifier. Cache eviction
  causes regeneration; deleted PDFs require an explicit forced job via
  `Documents::makeJob()`.
- Configure a shared persistent cache with atomic locks under
  `laravel-documents.snapshot_cache`. The lock duration must exceed the storage
  write. Laravel's default cache must also have shared atomic locks for unique
  jobs and disk writes. Partial nested configuration retains omitted defaults.
  Unique locks follow the active default cache after switches or driver purges.
  Set the same cache context before dispatch and worker deserialization and keep
  it through cleanup; changing stores does not migrate existing locks.
  Lock-release failures are reported without failing completed writes or masking
  original storage exceptions. Comparison and dispatch are not atomic.
- Publish `laravel-documents-config` to customize cache settings. `php artisan migrate`
  creates the optional coalescing tables on `coalescing.connection`; set
  `load_migrations` to false only to skip them. The migrations
  are not publishable; never copy or edit them in the application.
- To prevent old queued snapshots from overwriting newer HTTP publications,
  set `public static ?bool $latestSnapshotWins = true` on the document or
  `laravel-documents.latest_snapshot_wins` globally. Null inherits; false opts
  out. Snapshot construction registers an immutable ID after HTML rendering,
  using the shared snapshot-cache publication lock. Consecutive identical
  fingerprints share an ID; a different fingerprint supersedes the earlier one.
  A later return to an earlier fingerprint does not revive its original ID.
  Existing snapshots keep their ordering when reused or serialized; IDs do not change fingerprints.
  Superseded publication skips storage and emits `DocumentSuperseded`, returning
  null from `publish()`. A different newer render supersedes old work even if never dispatched or failed.
  Missing cache markers fail explicitly; render a fresh snapshot to recover.
  Opt in consistently across HTTP and workers; untracked legacy/opted-out
  snapshots retain publication-order behavior.
- For recoverable coalesced queued generation, install Versioned Storage
  0.2.0-beta.1 or a compatible release and run both packages'
  migrations on the same connection. Enable
  `laravel-documents.coalescing.enabled` and `latest_snapshot_wins`, and use
  versioned storage for all snapshots. Call `Documents::dispatchCoalesced($document->render(),
  connection: 'redis', queue: 'pdf')`; unlike `makeJob()`, this dispatches.
  Schedule `documents:recover` and `laravel-versioned-storage:cleanup`, and run
  queue workers. The latter reclaims interrupted uploads that were not yet in
  the document stage journal. Avoid coalescing operations inside transactions.
- Dispatch only a `RenderedDocument`. Rendering atomically registers its
  marker and recoverable pending snapshot, even for synchronous generation.
  Set a custom generator on `Document::generator()` or the snapshot constructor
  before rendering. Only its class-name string is captured and fingerprinted;
  workers and direct generator calls resolve the instance from the container.
  Jobs always use the captured generator. Call `DocumentGenerator::generate($snapshot)` statically to
  avoid resolving an unused instance before generation.
  Recovery can queue it without explicit dispatch, using the default queue if
  none was selected. Use `$document->html()` for HTML-only previews and secure
  the application route. Concurrent synchronous and queued generation can
  produce duplicates. The first matching PDF publication wins; subsequent
  attempts reuse its version without a stored event, even if bytes differ. A
  missing PDF is regenerated. Successful publication or synchronous reuse clears
  matching pending work, not newer snapshots. Recovery attempts other targets
  and stages after individual failures, then rethrows the first error.
- To observe coalesced targets, migrate the target-events table and enable
  `coalescing.record_target_events` on workers and schedulers. Read
  `Documents::targetEventCursor($target)` and `Documents::targetEvents($target,
  $cursor)` only after application authorization. Attempt failures are
  observed exceptions; an expired lease means uncertain recovery, not confirmed
  failure. Database outages and abrupt process termination can prevent event
  recording. Events are retained until the application prunes them; do not
  assume exactly-once events or notifications.
- `Documents::tombstoneTarget($target)` fences existing snapshots and rejects
  registrations until `Documents::restoreTarget($target)`. Both can participate
  in a Laravel-managed transaction on the shared metadata connection. Neither
  deletes PDFs. `Documents::invalidate($target)` fences existing snapshots
  without blocking new registrations and does not clear a tombstone.
- `Documents::retireTarget($target)` atomically tombstones and retires published
  versions when Versioned Storage supports resource retirement. Scheduled
  cleanup deletes files later; direct URLs can remain usable until then.
- `Documents::publishIfChanged($document)` reuses a matching existing version
  or publishes synchronously; it requires coalescing, ordered snapshots, and no
  active transaction. `Documents::targetStatus($target)` reports shared
  `NotScheduled`, `Pending`, `Published`, or `Tombstoned` state. Pending
  includes failed attempts awaiting recovery; Published does not check the file.
- Pending snapshots use Laravel application-key encryption; legacy plaintext
  remains readable. Share the key across processes, retain previous keys while
  pending work needs them, and protect older backups and other plaintext copies.
  Older versions cannot read encrypted rows: pause rendering, workers and
  recovery during upgrade and restart all processes before resuming.
  Encryption does not cover metadata or PDFs. Target ordering records must remain while
  old snapshots or jobs may exist. Set the recovery lease and stage-retention
  duration above expected work durations; recovery and queue retries are at
  least once, and slow stages can be reclaimed and need retrying. Monitor errors.
  Progress tracking and batches are not provided for coalesced jobs.
- Both synchronous and coalesced publication use staged versioned writes and a
  shared database ordering check. Do not mix older workers, cache-only writers,
  direct storage writes, or different connections: these bypass its guarantee.
  Run the scheduler and follow Versioned Storage's upload/cleanup limitations.

### 3. Configure integrations

- The `default` PDF configuration resolves Spatie's `PdfDriver` in the worker.
  Register additional named factories and optional `PdfBuilder` callbacks in
  `DocumentPdfDriverManager`; select one with the document's `$pdfDriver`.
  Configure page settings, metadata, and encryption on the builder. Generation
  returns post-processed bytes in `GeneratedDocument::contents` before storage; encryption requires Spatie's
  optional dependencies. Do not render views or load document data in callbacks.
  Browsershot builder settings are isolated per generation while retaining
  factory defaults. PDF caching is opt-in via `cache()`; automatic fingerprints
  include the configuration identifier. Explicit cache keys must distinguish
  configurations unless sharing cached output is intentional.
- Select a registered storage with the document's `$storage` identifier.
  `disk` is the default; `versioned` requires
  `skyraptor/laravel-versioned-storage` and its migrations. Version `0.2.0-beta.1`
  was tested and requires PCNTL, POSIX, and sockets; native Windows is unsupported.
- Register custom storages and their default job in `DocumentStorageManager`.
  For non-filesystem targets, override `storageContext()` with a readonly,
  serializable `DocumentStorageContext` subclass whose `identity()` uniquely
  identifies the underlying target across configurations.
- Register the same configuration identifiers in every application and worker.
  Concrete drivers and storage services must not be put into snapshots or jobs.
  Different deployments may resolve the same identifier differently.
- Listen to `DocumentRendering`, `DocumentStored`, `DocumentSuperseded`, and `DocumentRenderFailed`
  for lifecycle attempts. Generation emits `DocumentRendering` even without
  publication; publication emits stored/superseded/failure events. Correlate results
  and events using `generationId`, or jobs using `generationId()`. Listener
  exceptions are reported and do not change the stored result.
- Custom generators extend `DocumentGenerator` and override
  `protected generateContents(RenderedDocument $rendered): string`; `generate()`
  is final. Choose one on the document or snapshot before rendering. Generation IDs belong
  to generated results, not mutable service state.
- For optional Mateffy progress, install `mateffy/laravel-job-progress` and
  select `GenerateUniqueDocumentWithProgress` or
  `GenerateVersionedDocumentWithProgress` from `Integrations\JobProgress`.
  Progress is separate from Laravel batch progress. Mateffy's error handling
  applies unchanged: progress failures after storage can fail the job, and queue
  retries may overwrite the PDF or publish another version.
- Unique jobs cannot be batched. Batch versioned jobs only with an asynchronous
  queue and storage that supports multiple writes. The last published version,
  not necessarily the last dispatched or completed job, becomes current unless
  latest-snapshot-wins rejects superseded publication.
- Latest-snapshot-wins does not change unique dispatch locks. A discarded newer
  job can still supersede older work. Select non-unique `GenerateVersionedDocument`
  (also supported with disk storage), its progress equivalent, or a custom job
  when every newer snapshot must be queued. `generated()` includes completed
  superseded attempts; use `DocumentStored` as the storage notification.
- Custom unique jobs using `SerializesModels` release their shared target lock
  when a missing related model causes Laravel to delete or fail the job. Keep
  models out of the frozen document input.

## Rules, References, and Templates

- See the package README for registration, cache, migration, event, and progress examples.

## Examples

```php
use App\Models\Invoice;
use SkyRaptor\LaravelDocuments\Documents\Document;
use SkyRaptor\LaravelDocuments\Facades\Documents;

class InvoiceDocument extends Document
{
    public static ?string $view = 'pdf.invoice';
    public static ?string $disk = 'documents';

    public function __construct(public Invoice $invoice) {}

    public function path(): string
    {
        return "invoices/{$this->invoice->getKey()}.pdf";
    }

    public function data(): array
    {
        return ['invoice' => $this->invoice];
    }
}

$document = new InvoiceDocument($invoice);
$job = Documents::makeJobIfChanged($document);

if ($job !== null) {
    dispatch($job);
}
```

## Anti-patterns

- Do not serialize a `Document`, Eloquent model, concrete PDF driver, or storage
  service in a document job.
- Do not pass the original document to publication after generating it; pass the
  `GeneratedDocument` to avoid repeating work. Explicit publication repeats and
  queue retries can still write again; there is no exactly-once queue guarantee.
- Do not assume snapshot comparison detects external PDF deletion, unversioned
  asset changes, or configuration changes under the same identifier.
- Do not treat a unique job's discarded duplicate ID as a queued generation.
- Do not batch unique jobs or use synchronous database-backed batches for the
  optional versioned-storage integration.
