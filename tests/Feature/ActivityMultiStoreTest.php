<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Nvl\Activity\Contracts\ActivityAuthorization;
use Nvl\Activity\Jobs\PurgeActivityLogsJob;
use Nvl\Activity\Models\ActivityLog;
use Nvl\Activity\Services\ActivityCaptureContext;
use Nvl\Activity\Services\ActivityDoctor;
use Nvl\Activity\Services\ActivityPolicyRegistry;
use Nvl\Activity\Services\ActivityPurgeDispatcher;
use Nvl\Activity\Services\ActivityReader;
use Nvl\Activity\Services\ActivityRecorder;
use Nvl\Activity\Services\ActivityStoreRegistry;
use Nvl\Activity\Services\MappingRegistry;
use Nvl\Activity\Services\PositionalActivityRecorder;
use Nvl\Activity\Support\ActivityCaptureOptions;
use Nvl\Activity\Support\ActivityEventPolicy;
use Nvl\Activity\Support\ActivityPurgeCriteria;
use Nvl\Activity\Support\ActivityRecordEnvelope;
use Nvl\Activity\Support\ActivitySchema;
use Nvl\Activity\Support\ActivityStoreDefinition;
use Nvl\Activity\Support\ActivitySubjectReference;
use Nvl\Activity\Tests\Stubs\TestActivityCauser;
use Nvl\Activity\Tests\Stubs\TestActivityMapping;
use Nvl\Activity\Tests\Stubs\TestDedicatedStoreActor;
use Nvl\Activity\Tests\Stubs\TestDedicatedStoreSubject;
use Nvl\Support\Enums\SystemActor;

beforeEach(function (): void {
    TestDedicatedStoreSubject::$configuredStore = 'bookings';
    Schema::create('activity_dedicated_store_subjects', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('status')->default('draft');
    });
});

afterEach(function (): void {
    TestDedicatedStoreSubject::$configuredStore = 'bookings';
    Relation::morphMap([], false);
});

it('generates and executes a canonical dedicated activity log migration via artisan command', function (): void {
    $tempDir = sys_get_temp_dir().'/nvl-activity-make-log-'.Str::uuid();
    File::ensureDirectoryExists($tempDir);

    try {
        $this->artisan('nvl:activity:make-log', [
            'name' => 'bookings',
            '--path' => $tempDir,
        ])
            ->expectsOutputToContain('nvl_activity_bookings')
            ->expectsOutputToContain("return 'bookings';")
            ->assertExitCode(0);

        $files = glob($tempDir.'/*_create_nvl_activity_bookings_table.php') ?: [];
        expect($files)->toHaveCount(1);

        $migration = require $files[0];
        $migration->up();

        expect(Schema::hasTable('nvl_activity_bookings'))->toBeTrue()
            ->and(Schema::hasColumns('nvl_activity_bookings', [
                'id', 'log_name', 'description', 'subject_type', 'subject_id',
                'event', 'causer_type', 'causer_id', 'attribute_changes',
                'properties', 'batch_uuid', 'created_at', 'updated_at',
            ]))->toBeTrue();

        // Duplicate creation fails cleanly.
        $this->artisan('nvl:activity:make-log', [
            'name' => 'bookings',
            '--path' => $tempDir,
        ])->assertExitCode(1);

        // Reserved default store is rejected.
        $this->artisan('nvl:activity:make-log', [
            'name' => 'default',
            '--path' => $tempDir,
        ])->assertExitCode(1);
    } finally {
        File::deleteDirectory($tempDir);
    }
});

it('routes automatic capture, manual recording, relations, and envelopes to a model dedicated store', function (): void {
    ActivitySchema::create('nvl_activity_bookings');
    config()->set('nvl-activity.stores', [
        'bookings' => ['table' => 'nvl_activity_bookings'],
    ]);
    Relation::morphMap(['booking' => TestDedicatedStoreSubject::class], false);
    app(MappingRegistry::class)->register(new TestActivityMapping(
        TestDedicatedStoreSubject::class,
        capture: new ActivityCaptureOptions(['name', 'status'], logName: 'bookings'),
    ));

    $booking = app(ActivityCaptureContext::class)->run(
        SystemActor::Background,
        static fn (): TestDedicatedStoreSubject => TestDedicatedStoreSubject::create(['name' => 'Suite', 'status' => 'pending']),
    );

    app(ActivityCaptureContext::class)->run(
        SystemActor::Background,
        static function () use ($booking): void {
            $booking->update(['status' => 'confirmed']);
        },
    );

    $manual = app(ActivityRecorder::class)->record([
        'subject' => $booking,
        'event' => 'approved',
        'log_name' => 'bookings',
    ], SystemActor::Background);

    $envelope = new ActivityRecordEnvelope(
        id: (string) Str::uuid(),
        subject: new ActivitySubjectReference('booking', $booking->getKey()),
        causer: null,
        event: 'reviewed',
        logName: 'bookings',
        occurredAt: CarbonImmutable::now(),
    );
    $delivered = app(ActivityRecorder::class)->recordEnvelope($envelope);
    $replayed = app(ActivityRecorder::class)->recordEnvelope($envelope);

    $explicitStoreEnvelope = ActivityRecordEnvelope::fromArray((new ActivityRecordEnvelope(
        id: (string) Str::uuid(),
        subject: new ActivitySubjectReference('detached-booking', '99'),
        causer: null,
        event: 'reviewed',
        logName: 'bookings',
        occurredAt: CarbonImmutable::now(),
        store: 'bookings',
    ))->toArray());
    $explicitDelivered = app(ActivityRecorder::class)->recordEnvelope($explicitStoreEnvelope);

    expect(ActivityLog::forStore('default')->count())->toBe(0)
        ->and(ActivityLog::forStore('bookings')->count())->toBe(5)
        ->and($manual->getTable())->toBe('nvl_activity_bookings')
        ->and($manual->activityStore())->toBe('bookings')
        ->and($delivered->getTable())->toBe('nvl_activity_bookings')
        ->and($replayed->getKey())->toBe($delivered->getKey())
        ->and($explicitDelivered->activityStore())->toBe('bookings')
        ->and($booking->activitiesAsSubject()->count())->toBe(4)
        ->and($booking->activitiesAsSubject()->first()?->activityStore())->toBe('bookings');
});

it('rejects automatic capture before mutating when a model references an unregistered store', function (): void {
    TestDedicatedStoreSubject::$configuredStore = 'missing_store';
    app(MappingRegistry::class)->register(new TestActivityMapping(
        TestDedicatedStoreSubject::class,
        capture: new ActivityCaptureOptions(['name', 'status'], logName: 'bookings'),
    ));

    expect(fn () => app(ActivityCaptureContext::class)->run(
        SystemActor::Background,
        static fn (): TestDedicatedStoreSubject => TestDedicatedStoreSubject::create(['name' => 'Blocked']),
    ))->toThrow(InvalidArgumentException::class, 'not registered');

    expect(TestDedicatedStoreSubject::query()->count())->toBe(0);
});

it('supports Top-K cross-store cursor, offset pagination, auto-pruning, find, timeline, and causers', function (): void {
    ActivitySchema::create('nvl_activity_bookings');
    ActivitySchema::create('nvl_activity_orders');
    config()->set('nvl-activity.stores', [
        'bookings' => ['table' => 'nvl_activity_bookings'],
        'orders' => ['table' => 'nvl_activity_orders'],
    ]);
    Schema::create('activity_test_causers', function (Blueprint $table): void {
        $table->id('causer_key');
        $table->string('name');
        $table->string('email');
    });
    config()->set('nvl-activity.causer_suggestions.model', TestActivityCauser::class);
    Relation::morphMap(['booking' => TestDedicatedStoreSubject::class], false);

    $alice = TestActivityCauser::query()->create(['name' => 'Alice', 'email' => 'alice@example.test']);
    $bob = TestActivityCauser::query()->create(['name' => 'Bob', 'email' => 'bob@example.test']);
    $booking = TestDedicatedStoreSubject::query()->create(['name' => 'B-1', 'status' => 'open']);

    $recorder = app(ActivityRecorder::class);
    $reader = app(ActivityReader::class);

    $t0 = CarbonImmutable::parse('2026-12-01 10:00:00.100000', 'UTC');
    $ids = [];

    // Interleave timestamps across 3 tables: default, bookings, orders.
    $rows = [
        ['store' => 'default', 'actor' => $alice, 'subject' => null, 'at' => $t0],
        ['store' => 'bookings', 'actor' => $bob, 'subject' => $booking, 'at' => $t0->addSeconds(1)],
        ['store' => 'orders', 'actor' => $alice, 'subject' => null, 'at' => $t0->addSeconds(2)],
        ['store' => 'bookings', 'actor' => $bob, 'subject' => $booking, 'at' => $t0->addSeconds(3)],
        ['store' => 'default', 'actor' => $alice, 'subject' => null, 'at' => $t0->addSeconds(4)],
    ];

    foreach ($rows as $row) {
        CarbonImmutable::setTestNow($row['at']);
        Carbon::setTestNow($row['at']);
        $fact = $recorder->record([
            'subject' => $row['subject'],
            'store' => $row['store'],
            'event' => 'reviewed',
        ], $row['actor']);
        $ids[] = $fact->id;
    }
    CarbonImmutable::setTestNow();
    Carbon::setTestNow();

    $expectedNewestFirst = array_reverse($ids);

    // 1. Cross-store keyset cursor pagination returns exact newest-first order across pages.
    $page1 = $reader->cursor(['per_page' => 2], SystemActor::Background);
    $page2 = $reader->cursor(['per_page' => 2], SystemActor::Background, $page1['next_cursor']);
    $page3 = $reader->cursor(['per_page' => 2], SystemActor::Background, $page2['next_cursor']);

    $cursorIds = [
        ...$page1['items']->pluck('id')->all(),
        ...$page2['items']->pluck('id')->all(),
        ...$page3['items']->pluck('id')->all(),
    ];
    expect($cursorIds)->toBe($expectedNewestFirst)
        ->and($page3['next_cursor'])->toBeNull()
        ->and($page1['items'][0]->activityStore())->toBe('default')
        ->and($page1['items'][1]->activityStore())->toBe('bookings');

    // 2. Cross-store offset pagination returns exact total and sliced pages.
    $offsetPage1 = $reader->paginate(['per_page' => 2, 'page' => 1], SystemActor::Background);
    $offsetPage2 = $reader->paginate(['per_page' => 2, 'page' => 2], SystemActor::Background);
    expect($offsetPage1->total())->toBe(5)
        ->and($offsetPage1->getCollection()->pluck('id')->all())->toBe(array_slice($expectedNewestFirst, 0, 2))
        ->and($offsetPage2->getCollection()->pluck('id')->all())->toBe(array_slice($expectedNewestFirst, 2, 2));

    // 3. Auto-pruning on subject_type queries ONLY nvl_activity_bookings.
    DB::flushQueryLog();
    DB::enableQueryLog();
    $bookingOnly = $reader->cursor(['subject_type' => 'booking'], SystemActor::Background);
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    expect($bookingOnly['items'])->toHaveCount(2)
        ->and(collect($queries)->every(static fn (string $sql): bool => ! str_contains($sql, 'nvl_activity_log') && ! str_contains($sql, 'nvl_activity_orders')))->toBeTrue();

    // 4. Subject timeline queries ONLY nvl_activity_bookings.
    $timeline = $reader->timeline($booking, SystemActor::Background);
    expect($timeline)->toHaveCount(2)
        ->and($timeline->pluck('id')->all())->toBe([$ids[3], $ids[1]]);

    // 5. find() locates facts across stores and respects optional store scoping.
    expect($reader->find($ids[1], SystemActor::Background)?->activityStore())->toBe('bookings')
        ->and($reader->find($ids[1], SystemActor::Background, 'default'))->toBeNull()
        ->and($reader->find($ids[1], SystemActor::Background, 'bookings')?->id)->toBe($ids[1]);

    // 6. causers() merges recency across stores and supports store scoping.
    $allCausers = $reader->causers(SystemActor::Background);
    $bookingCausers = $reader->causers(SystemActor::Background, store: 'bookings');
    expect($allCausers->pluck('causer_key')->all())->toBe([$alice->causer_key, $bob->causer_key])
        ->and($bookingCausers->pluck('causer_key')->all())->toBe([$bob->causer_key]);
});

it('purges individual stores or all registered stores with independent locks and store retention floors', function (): void {
    ActivitySchema::create('nvl_activity_bookings');
    config()->set('nvl-activity.stores', [
        'bookings' => [
            'table' => 'nvl_activity_bookings',
            'retention_days' => 60,
        ],
    ]);

    expect(PurgeActivityLogsJob::lockKey('default'))
        ->not->toBe(PurgeActivityLogsJob::lockKey('bookings'));

    $recorder = app(ActivityRecorder::class);
    $old = CarbonImmutable::now()->subDays(90);
    $mid = CarbonImmutable::now()->subDays(45);

    Carbon::setTestNow($old);
    $recorder->record(['event' => 'reviewed', 'store' => 'default'], SystemActor::Background);
    $recorder->record(['event' => 'reviewed', 'store' => 'bookings'], SystemActor::Background);

    Carbon::setTestNow($mid);
    $recorder->record(['event' => 'reviewed', 'store' => 'default'], SystemActor::Background);
    $recorder->record(['event' => 'reviewed', 'store' => 'bookings'], SystemActor::Background);
    Carbon::setTestNow();

    $dispatcher = app(ActivityPurgeDispatcher::class);

    // 30-day cutoff: default has 2 eligible (90d & 45d); bookings has only 1 eligible (90d) because store retention_days = 60 protects 45d!
    $allCriteria = ActivityPurgeCriteria::fromDays(30);
    $bookingsCriteria = new ActivityPurgeCriteria(days: 30, store: 'bookings');

    expect($dispatcher->count($allCriteria, SystemActor::Background))->toBe(3)
        ->and($dispatcher->count($bookingsCriteria, SystemActor::Background))->toBe(1);

    // Dry-run artisan command with --store=bookings.
    $this->artisan('nvl:activity:purge', ['--days' => 30, '--store' => 'bookings', '--dry-run' => true])
        ->expectsOutputToContain('store: bookings')
        ->assertExitCode(0);

    // Dispatching for bookings only purges bookings without touching default.
    Bus::fake();
    expect($dispatcher->dispatch($bookingsCriteria, SystemActor::Background))->toBe(1);
    Bus::assertDispatched(PurgeActivityLogsJob::class, static fn (PurgeActivityLogsJob $job): bool => $job->store === 'bookings');

    // Run job for bookings: 90d row removed, 45d protected by store retention floor, default untouched.
    (new PurgeActivityLogsJob(30, false, $bookingsCriteria, store: 'bookings'))->handle();
    expect(ActivityLog::forStore('bookings')->count())->toBe(1)
        ->and(ActivityLog::forStore('default')->count())->toBe(2);

    // Dispatching for all stores queues one job per store.
    Bus::fake();
    expect($dispatcher->dispatch($allCriteria, SystemActor::Background))->toBe(2);
    Bus::assertDispatchedTimes(PurgeActivityLogsJob::class, 2);
});

it('validates dedicated store schemas, duplicate targets, and model bindings in ActivityDoctor', function (): void {
    ActivitySchema::create('nvl_activity_bookings');
    config()->set('nvl-activity.stores', [
        'bookings' => ['table' => 'nvl_activity_bookings'],
    ]);

    $checks = collect(app(ActivityDoctor::class)->inspect())->keyBy('key');
    expect($checks->get('stores.bookings.table')['passed'] ?? false)->toBeTrue()
        ->and($checks->get('stores.bookings.columns')['passed'] ?? false)->toBeTrue()
        ->and($checks->get('stores.bookings.identifiers')['passed'] ?? false)->toBeTrue()
        ->and($checks->get('stores.bookings.json')['passed'] ?? false)->toBeTrue()
        ->and($checks->get('stores.bookings.indexes')['passed'] ?? false)->toBeTrue();

    // Missing table fails stores.<name>.table.
    config()->set('nvl-activity.stores', [
        'missing' => ['table' => 'nvl_activity_missing'],
    ]);
    $missingChecks = collect(app(ActivityDoctor::class)->inspect())->keyBy('key');
    expect($missingChecks->get('stores.missing.table')['passed'] ?? true)->toBeFalse();

    // Duplicate table target fails stores.configuration.
    config()->set('nvl-activity.stores', [
        'dup' => ['table' => 'nvl_activity_log'],
    ]);
    $dupChecks = collect(app(ActivityDoctor::class)->inspect())->keyBy('key');
    expect($dupChecks->get('stores.configuration')['passed'] ?? true)->toBeFalse();

    // Mapped model pointing to unregistered store fails stores.models.
    config()->set('nvl-activity.stores', []);
    app(MappingRegistry::class)->register(new TestActivityMapping(
        TestDedicatedStoreSubject::class,
        capture: new ActivityCaptureOptions(['name', 'status'], logName: 'bookings'),
    ));
    $modelChecks = collect(app(ActivityDoctor::class)->inspect())->keyBy('key');
    expect($modelChecks->get('stores.models')['passed'] ?? true)->toBeFalse();

    // Programmatic registration works cleanly too.
    app(ActivityStoreRegistry::class)->register(new ActivityStoreDefinition('bookings', 'nvl_activity_bookings'));
    $registeredChecks = collect(app(ActivityDoctor::class)->inspect())->keyBy('key');
    expect($registeredChecks->has('stores.models'))->toBeFalse()
        ->and($registeredChecks->get('stores.bookings.table')['passed'] ?? false)->toBeTrue();
});

it('supports separate database connections, package connection inheritance, and independent transactions', function (): void {
    config()->set('database.connections.audit_separate', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
    ]);

    // 1. make-log with --connection omits unused PackageStorage import and creates table on the target connection.
    $tempDir = sys_get_temp_dir().'/nvl-activity-separate-conn-'.Str::uuid();
    File::ensureDirectoryExists($tempDir);
    try {
        $this->artisan('nvl:activity:make-log', [
            'name' => 'bookings',
            '--connection' => 'audit_separate',
            '--path' => $tempDir,
        ])->assertExitCode(0);

        $files = glob($tempDir.'/*_create_nvl_activity_bookings_table.php') ?: [];
        expect($files)->toHaveCount(1);
        $source = File::get($files[0]);
        expect($source)->not->toContain('PackageStorage')
            ->and($source)->toContain("return 'audit_separate';");

        $migration = require $files[0];
        $migration->up();
    } finally {
        File::deleteDirectory($tempDir);
    }

    expect(Schema::connection('audit_separate')->hasTable('nvl_activity_bookings'))->toBeTrue()
        ->and(Schema::hasTable('nvl_activity_bookings'))->toBeFalse();

    config()->set('nvl-activity.stores', [
        'bookings' => [
            'table' => 'nvl_activity_bookings',
            'connection' => 'audit_separate',
        ],
    ]);

    $recorder = app(ActivityRecorder::class);
    $reader = app(ActivityReader::class);

    $t0 = CarbonImmutable::parse('2026-12-05 12:00:00.000000', 'UTC');
    Carbon::setTestNow($t0);
    $defaultFact = $recorder->record(['event' => 'reviewed', 'store' => 'default'], SystemActor::Background);

    Carbon::setTestNow($t0->addSecond());
    $auditFact = $recorder->record(['event' => 'reviewed', 'store' => 'bookings'], SystemActor::Background);

    // Outer rollback on audit_separate rolls back only the bookings write.
    DB::connection('audit_separate')->beginTransaction();
    $recorder->record(['event' => 'reviewed', 'store' => 'bookings'], SystemActor::Background);
    DB::connection('audit_separate')->rollBack();
    Carbon::setTestNow();

    expect(ActivityLog::forStore('bookings')->count())->toBe(1)
        ->and(ActivityLog::forStore('default')->count())->toBe(1);

    // Cross-connection cursor, paginate, find, and doctor all work seamlessly.
    $cursor = $reader->cursor(['per_page' => 10], SystemActor::Background);
    $page = $reader->paginate(['per_page' => 10, 'page' => 1], SystemActor::Background);
    expect($cursor['items']->pluck('id')->all())->toBe([$auditFact->id, $defaultFact->id])
        ->and($cursor['items'][0]->activityStore())->toBe('bookings')
        ->and($cursor['items'][0]->getConnectionName())->toBe('audit_separate')
        ->and($page->total())->toBe(2)
        ->and($reader->find($auditFact->id, SystemActor::Background)?->activityStore())->toBe('bookings');

    $doctorChecks = collect(app(ActivityDoctor::class)->inspect())->keyBy('key');
    expect($doctorChecks->get('stores.bookings.connection')['passed'] ?? false)->toBeTrue()
        ->and($doctorChecks->get('stores.bookings.table')['passed'] ?? false)->toBeTrue()
        ->and($doctorChecks->get('stores.bookings.indexes')['passed'] ?? false)->toBeTrue();

    // Purge on separate connection deletes only old bookings row on audit_separate.
    ActivityLog::forStore('bookings')->getConnection()->table('nvl_activity_bookings')
        ->where('id', $auditFact->id)
        ->update(['created_at' => CarbonImmutable::now()->subDays(400)->format('Y-m-d H:i:s.u')]);
    $bookingsCriteria = new ActivityPurgeCriteria(days: 30, store: 'bookings');
    expect(app(ActivityPurgeDispatcher::class)->count($bookingsCriteria, SystemActor::Background))->toBe(1);
    (new PurgeActivityLogsJob(30, false, $bookingsCriteria, store: 'bookings'))->handle();
    expect(ActivityLog::forStore('bookings')->count())->toBe(0)
        ->and(ActivityLog::forStore('default')->count())->toBe(1);

    // Same table name on two DIFFERENT connections is allowed.
    ActivitySchema::create('nvl_activity_log', 'audit_separate');
    config()->set('nvl-activity.stores', [
        'archive' => ['table' => 'nvl_activity_log', 'connection' => 'audit_separate'],
    ]);
    expect(app(ActivityStoreRegistry::class)->has('archive'))->toBeTrue();

    // When package-level nvl-activity.connection is set and store connection is null, store inherits package connection.
    config()->set('nvl-activity.connection', 'audit_separate');
    config()->set('nvl-activity.stores', [
        'bookings' => ['table' => 'nvl_activity_bookings', 'connection' => null],
    ]);
    $inheritedFact = $recorder->record(['event' => 'reviewed', 'store' => 'bookings'], SystemActor::Background);
    $reloaded = ActivityLog::forStore('bookings')->whereKey($inheritedFact->id)->first();
    expect($reloaded?->activityStore())->toBe('bookings');

    // Duplicate table inheriting package connection is caught.
    config()->set('nvl-activity.stores', [
        'duplicate' => ['table' => 'nvl_activity_log', 'connection' => null],
    ]);
    expect(fn () => app(ActivityStoreRegistry::class)->all())->toThrow(InvalidArgumentException::class, 'same table');
});

it('handles identical microsecond timestamps and null timestamps deterministically across stores during cursor pagination', function (): void {
    ActivitySchema::create('nvl_activity_bookings');
    config()->set('nvl-activity.stores', [
        'bookings' => ['table' => 'nvl_activity_bookings'],
    ]);

    $sameInstant = '2026-12-01 12:34:56.654321';
    $sharedUuid = '55555555-5555-4555-8555-555555555555';
    $rows = [
        ['store' => 'default', 'id' => '99999999-9999-4999-8999-999999999999', 'created_at' => $sameInstant],
        ['store' => 'bookings', 'id' => '77777777-7777-4777-8777-777777777777', 'created_at' => $sameInstant],
        ['store' => 'default', 'id' => $sharedUuid, 'created_at' => $sameInstant],
        ['store' => 'bookings', 'id' => $sharedUuid, 'created_at' => $sameInstant],
        ['store' => 'default', 'id' => '33333333-3333-4333-8333-333333333333', 'created_at' => null],
        ['store' => 'bookings', 'id' => '11111111-1111-4111-8111-111111111111', 'created_at' => null],
    ];

    foreach ($rows as $row) {
        $table = $row['store'] === 'default' ? 'nvl_activity_log' : 'nvl_activity_bookings';
        DB::table($table)->insert([
            'id' => $row['id'],
            'log_name' => $row['store'],
            'description' => 'reviewed',
            'event' => 'reviewed',
            'properties' => json_encode(['source' => 'system', 'visibility' => 'timeline', 'importance' => 'normal', 'context' => []]),
            'attribute_changes' => json_encode(['attributes' => [], 'old' => []]),
            'created_at' => $row['created_at'],
            'updated_at' => $row['created_at'],
        ]);
    }

    $reader = app(ActivityReader::class);
    $visited = [];
    $cursor = null;

    for ($step = 0; $step < 10; $step++) {
        $result = $reader->cursor(['per_page' => 1], SystemActor::Background, $cursor);
        foreach ($result['items'] as $item) {
            $visited[] = $item->activityStore().':'.$item->id;
        }
        $cursor = $result['next_cursor'];
        if ($cursor === null) {
            break;
        }
    }

    expect($visited)->toBe([
        'default:99999999-9999-4999-8999-999999999999',
        'bookings:77777777-7777-4777-8777-777777777777',
        'default:'.$sharedUuid,
        'bookings:'.$sharedUuid,
        'default:33333333-3333-4333-8333-333333333333',
        'bookings:11111111-1111-4111-8111-111111111111',
    ]);
});

it('enforces audience policies across multiple stores on cursor, paginate, find, timeline, and causers', function (): void {
    ActivitySchema::create('nvl_activity_bookings');
    config()->set('nvl-activity.stores', [
        'bookings' => ['table' => 'nvl_activity_bookings'],
    ]);
    Schema::create('activity_test_causers', function (Blueprint $table): void {
        $table->id('causer_key');
        $table->string('name');
        $table->string('email');
    });
    config()->set('nvl-activity.causer_suggestions.model', TestActivityCauser::class);

    app(ActivityPolicyRegistry::class)->register(new ActivityEventPolicy(
        event: 'booking.admin_secret',
        actor: 'optional',
        audience: 'administrative',
    ));

    $admin = TestActivityCauser::query()->create(['name' => 'Admin', 'email' => 'admin@example.test']);
    $member = TestActivityCauser::query()->create(['name' => 'Member', 'email' => 'member@example.test']);
    $booking = TestDedicatedStoreSubject::query()->create(['name' => 'Secret Booking', 'status' => 'open']);

    $this->app->bind(ActivityAuthorization::class, static fn (): ActivityAuthorization => new class($admin->causer_key) implements ActivityAuthorization
    {
        public function __construct(private readonly int $adminKey) {}

        public function authorize(Authenticatable|SystemActor $actor, string $ability, Model|ActivitySubjectReference|null $subject = null): void
        {
            if ($ability === 'read_all' && (! $actor instanceof TestActivityCauser || $actor->causer_key !== $this->adminKey)) {
                throw new AuthorizationException('Administrative audience required.');
            }
        }
    });

    $recorder = app(ActivityRecorder::class);
    $reader = app(ActivityReader::class);

    $secretBookingFact = $recorder->record([
        'subject' => $booking,
        'event' => 'booking.admin_secret',
    ], $admin);
    $publicBookingFact = $recorder->record([
        'subject' => $booking,
        'event' => 'reviewed',
    ], $member);

    // Non-admin reader cannot see the administrative fact in bookings via any read entrypoint.
    expect($reader->find($secretBookingFact->id, $member))->toBeNull()
        ->and($reader->find($publicBookingFact->id, $member)?->id)->toBe($publicBookingFact->id)
        ->and($reader->cursor([], $member)['items']->pluck('id')->all())->toBe([$publicBookingFact->id])
        ->and($reader->paginate([], $member)->total())->toBe(1)
        ->and($reader->timeline($booking, $member)->pluck('id')->all())->toBe([$publicBookingFact->id])
        ->and($reader->causers($member)->pluck('causer_key')->all())->toBe([$member->causer_key]);

    // Admin reader with read_all sees both facts and both causers.
    expect($reader->find($secretBookingFact->id, $admin)?->id)->toBe($secretBookingFact->id)
        ->and($reader->paginate([], $admin)->total())->toBe(2)
        ->and($reader->timeline($booking, $admin))->toHaveCount(2)
        ->and($reader->causers($admin)->pluck('causer_key')->all())->toContain($admin->causer_key, $member->causer_key);
});

it('preserves Eloquent whereHas, eager loading, fresh/refresh, immutability, positional recording, self-deletion, and safe unknown-type pruning on dedicated stores', function (): void {
    ActivitySchema::create('nvl_activity_bookings');
    ActivitySchema::create('nvl_activity_orders');
    config()->set('nvl-activity.stores', [
        'bookings' => ['table' => 'nvl_activity_bookings'],
        'orders' => ['table' => 'nvl_activity_orders'],
    ]);
    Relation::morphMap(['booking' => TestDedicatedStoreSubject::class], false);

    $bookingA = TestDedicatedStoreSubject::query()->create(['name' => 'Alpha', 'status' => 'open']);
    $bookingB = TestDedicatedStoreSubject::query()->create(['name' => 'Beta', 'status' => 'open']);

    $fact = app(PositionalActivityRecorder::class)->record(
        subject: $bookingA,
        event: 'approved',
        description: 'Approved booking',
        actor: SystemActor::Background,
        logName: 'bookings',
    );

    // 1. PositionalActivityRecorder routed to bookings, fresh/refresh reload from bookings, and immutability holds.
    expect($fact->activityStore())->toBe('bookings')
        ->and($fact->fresh()?->id)->toBe($fact->id)
        ->and($fact->fresh()?->activityStore())->toBe('bookings')
        ->and($fact->refresh()->activityStore())->toBe('bookings')
        ->and(fn () => ActivityLog::forStore('bookings')->update(['description' => 'tampered']))->toThrow(LogicException::class)
        ->and(fn () => ActivityLog::forStore('bookings')->delete())->toThrow(LogicException::class)
        ->and(fn () => ActivityLog::forStore('bookings')->truncate())->toThrow(LogicException::class)
        ->and(fn () => $fact->update(['description' => 'tampered']))->toThrow(LogicException::class);

    // 2. whereHas and eager loading query nvl_activity_bookings.
    $matchedIds = TestDedicatedStoreSubject::query()
        ->whereHas('activitiesAsSubject', static fn ($query) => $query->where('event', 'approved'))
        ->pluck('id')
        ->all();
    expect($matchedIds)->toBe([$bookingA->id]);

    $bookingA->load('activitiesAsSubject');
    expect($bookingA->activitiesAsSubject)->toHaveCount(1)
        ->and($bookingA->activitiesAsSubject->first()?->activityStore())->toBe('bookings')
        ->and($bookingB->activitiesAsSubject()->count())->toBe(0);

    // 3. Unknown historical subject_type does not falsely prune away bookings rows.
    $legacy = app(ActivityRecorder::class)->record([
        'subject' => new ActivitySubjectReference('deleted_legacy_booking', '42'),
        'store' => 'bookings',
        'event' => 'reviewed',
    ], SystemActor::Background);
    $legacyResults = app(ActivityReader::class)->cursor(['subject_type' => 'deleted_legacy_booking'], SystemActor::Background);
    expect($legacyResults['items']->pluck('id')->all())->toBe([$legacy->id]);

    // 4. Multi-subject filter prunes unreferenced stores (orders).
    $defaultSubject = new ActivitySubjectReference(TestActivityCauser::class, '1');
    $bookingSubject = new ActivitySubjectReference('booking', $bookingA->id);
    DB::flushQueryLog();
    DB::enableQueryLog();
    $scoped = app(ActivityReader::class)->cursor(['subjects' => [$bookingSubject, $defaultSubject]], SystemActor::Background);
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    expect($scoped['items']->pluck('id')->all())->toBe([$fact->id])
        ->and(collect($queries)->every(static fn (string $sql): bool => ! str_contains($sql, 'nvl_activity_orders')))->toBeTrue();

    // 5. Self-deleting authenticatable model using a dedicated store writes its deleted envelope into that store.
    Schema::create('activity_self_delete_actors', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });
    app(MappingRegistry::class)->register(new TestActivityMapping(
        TestDedicatedStoreActor::class,
        capture: new ActivityCaptureOptions(['name'], events: ['deleted'], logName: 'bookings'),
    ));
    $createdActor = TestDedicatedStoreActor::query()->create(['name' => 'Self Deleting']);
    app(ActivityCaptureContext::class)->run($createdActor, static function () use ($createdActor): void {
        $createdActor->delete();
    });

    $selfDeleteLog = ActivityLog::forStore('bookings')
        ->where('event', 'deleted')
        ->where('subject_id', (string) $createdActor->getKey())
        ->first();
    expect($selfDeleteLog)->not->toBeNull()
        ->and($selfDeleteLog?->activityStore())->toBe('bookings')
        ->and(ActivityLog::forStore('default')->where('event', 'deleted')->count())->toBe(0);
});

it('rejects deep multi-store offset pagination beyond the bounded memory window', function (): void {
    ActivitySchema::create('nvl_activity_bookings');
    config()->set('nvl-activity.stores', [
        'bookings' => ['table' => 'nvl_activity_bookings'],
    ]);

    expect(fn () => app(ActivityReader::class)->paginate([
        'per_page' => 100,
        'page' => 101,
    ], SystemActor::Background))->toThrow(InvalidArgumentException::class, '10000');
});

it('returns clean failure exit codes from purge commands when given an unknown store', function (string $command): void {
    $this->artisan($command, ['--store' => 'missing-store', '--dry-run' => true])
        ->expectsOutputToContain('missing-store')
        ->assertExitCode(1);
})->with(['nvl:activity:purge', 'nvl:activity:purge-system']);
