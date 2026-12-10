<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Nvl\Activity\Contracts\ActivityAuthorization;
use Nvl\Activity\Models\ActivityLog;
use Nvl\Activity\Services\ActivityPolicyRegistry;
use Nvl\Activity\Services\ActivityReader;
use Nvl\Activity\Support\ActivityEventPolicy;
use Nvl\Activity\Support\ActivitySubjectReference;
use Nvl\Activity\Tests\Stubs\AbstractTestActivitySubject;
use Nvl\Activity\Tests\Stubs\TestActivityCauser;
use Nvl\Activity\Tests\Stubs\TestSoftDeletedActivityCauser;
use Nvl\Activity\Tests\Stubs\TestUuidActivitySubject;
use Nvl\Support\Enums\SystemActor;

test('causer suggestions do not assume a host user model', function (): void {
    config()->set('nvl-activity.causer_suggestions.model');
    config()->set('auth.providers.users.model');

    $suggestions = app(ActivityReader::class)->causers(SystemActor::Background);

    expect($suggestions)->toHaveCount(0);
});

test('causer suggestions preserve literal wildcard searches', function (string $term): void {
    Schema::create('activity_test_causers', function (Blueprint $table): void {
        $table->increments('causer_key');
        $table->string('name');
    });
    config(['nvl-activity.causer_suggestions.model' => TestActivityCauser::class]);
    $match = TestActivityCauser::query()->create(['name' => 'literal '.$term.' user']);
    $other = TestActivityCauser::query()->create(['name' => 'unrelated user']);
    foreach ([$match, $other] as $causer) {
        ActivityLog::query()->create(['description' => 'reviewed', 'causer_type' => $causer->getMorphClass(), 'causer_id' => $causer->getKey(), 'event' => 'created']);
    }

    expect(app(ActivityReader::class)->causers(SystemActor::Background, $term)->modelKeys())->toBe([$match->getKey()]);
})->with(['%', '_', '!', '\\']);

test('causer suggestions safely reject unavailable configured models', function (): void {
    config()->set('nvl-activity.causer_suggestions.model', AbstractTestActivitySubject::class);

    expect(app(ActivityReader::class)->causers(SystemActor::Background))->toHaveCount(0);

    config()->set('nvl-activity.causer_suggestions.model', TestActivityCauser::class);

    expect(app(ActivityReader::class)->causers(SystemActor::Background))->toHaveCount(0);
});

test('native causer suggestions expose fixed safe identity attributes and preserve non uuid keys', function (): void {
    Schema::create('activity_test_causers', function (Blueprint $table): void {
        $table->increments('causer_key');
        $table->string('name');
        $table->string('password');
    });
    config(['nvl-activity.causer_suggestions.model' => TestActivityCauser::class]);
    $causer = TestActivityCauser::query()->create(['name' => 'Ada', 'password' => 'private']);
    ActivityLog::query()->create(['description' => 'reviewed', 'causer_type' => $causer->getMorphClass(), 'causer_id' => $causer->getKey(), 'event' => 'created']);
    $suggestion = app(ActivityReader::class)->causers(SystemActor::Background)->first();
    expect($suggestion->getKey())->toBe($causer->getKey())->and($suggestion->getAttributes())->toBe(['causer_key' => $causer->getKey(), 'name' => 'Ada']);
});

test('causer suggestions query integer keyed models without cross type joins', function (): void {
    Schema::create('activity_test_causers', function (Blueprint $table): void {
        $table->smallIncrements('causer_key');
        $table->string('name');
        $table->string('email')->nullable();
        $table->string('kind')->nullable();
    });

    try {
        config()->set('nvl-activity.causer_suggestions.model', TestActivityCauser::class);
        config()->set('nvl-activity.causer_suggestions.type_attribute', 'kind');
        config()->set('nvl-activity.causer_suggestions.search_attributes', ['name', 'email']);

        $causer = TestActivityCauser::query()->create([
            'name' => 'Grace Hopper',
            'email' => 'grace@example.test',
            'kind' => 'operator',
        ]);

        ActivityLog::query()->create([
            'log_name' => 'test',
            'description' => 'Integer causer activity',
            'causer_type' => $causer->getMorphClass(),
            'causer_id' => (string) $causer->getKey(),
            'event' => 'created',
        ]);
        ActivityLog::query()->create([
            'log_name' => 'test',
            'description' => 'Malformed historical integer causer activity',
            'causer_type' => $causer->getMorphClass(),
            'causer_id' => 'not-an-integer',
            'event' => 'created',
        ]);
        ActivityLog::query()->create([
            'log_name' => 'test',
            'description' => 'Out-of-range historical integer causer activity',
            'causer_type' => $causer->getMorphClass(),
            'causer_id' => '-32769',
            'event' => 'created',
        ]);
        ActivityLog::query()->create([
            'log_name' => 'test',
            'description' => 'Noncanonical historical integer causer activity',
            'causer_type' => $causer->getMorphClass(),
            'causer_id' => '+'.(string) $causer->getKey(),
            'event' => 'created',
        ]);

        $suggestions = app(ActivityReader::class)->causers(SystemActor::Background, 'Grace');
        $suggestion = $suggestions->first();
        $suggestionsByKey = app(ActivityReader::class)->causers(SystemActor::Background, (string) $causer->getKey());

        expect($suggestions)->toHaveCount(1)
            ->and($suggestion)->toBeInstanceOf(TestActivityCauser::class)
            ->and($suggestion->getKey())->toBe($causer->getKey())
            ->and($suggestion->name)->toBe('Grace Hopper')
            ->and($suggestionsByKey)->toHaveCount(1)
            ->and($suggestionsByKey->first()->getKey())->toBe($causer->getKey());
    } finally {
        Schema::dropIfExists('activity_test_causers');
    }
});

test('causer suggestions isolate malformed historical uuid identifiers and normal text searches', function (): void {
    Schema::create('activity_uuid_subjects', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('name');
    });

    try {
        config()->set('nvl-activity.causer_suggestions.model', TestUuidActivitySubject::class);
        config()->set('nvl-activity.causer_suggestions.type_attribute');
        config()->set('nvl-activity.causer_suggestions.search_attributes', ['name']);

        $causer = TestUuidActivitySubject::query()->create(['name' => 'Grace Hopper']);

        ActivityLog::query()->create([
            'log_name' => 'test',
            'description' => 'UUID causer activity',
            'causer_type' => $causer->getMorphClass(),
            'causer_id' => strtoupper((string) $causer->getKey()),
            'event' => 'created',
        ]);
        ActivityLog::query()->create([
            'log_name' => 'test',
            'description' => 'Malformed historical UUID causer activity',
            'causer_type' => $causer->getMorphClass(),
            'causer_id' => 'not-a-uuid',
            'event' => 'created',
        ]);

        $suggestions = app(ActivityReader::class)->causers(SystemActor::Background, 'Grace');

        expect($suggestions)->toHaveCount(1)
            ->and($suggestions->first()->getKey())->toBe($causer->getKey())
            ->and($suggestions->first()->name)->toBe('Grace Hopper');
    } finally {
        Schema::dropIfExists('activity_uuid_subjects');
    }
});

test('historical causer suggestions include soft deleted actors', function (): void {
    Schema::create('activity_soft_deleted_causers', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email')->nullable();
        $table->softDeletes();
    });

    try {
        config()->set('nvl-activity.causer_suggestions.model', TestSoftDeletedActivityCauser::class);
        config()->set('nvl-activity.causer_suggestions.search_attributes', ['name', 'email']);

        $causer = TestSoftDeletedActivityCauser::query()->create([
            'name' => 'Archived Operator',
            'email' => 'archived@example.test',
        ]);

        ActivityLog::query()->create([
            'log_name' => 'test',
            'description' => 'Historical causer activity',
            'causer_type' => $causer->getMorphClass(),
            'causer_id' => (string) $causer->getKey(),
            'event' => 'created',
        ]);

        $causer->delete();

        $suggestions = app(ActivityReader::class)->causers(SystemActor::Background, 'Archived');

        expect($suggestions)->toHaveCount(1)
            ->and($suggestions->first()->getKey())->toBe($causer->getKey())
            ->and($suggestions->first()->name)->toBe('Archived Operator');
    } finally {
        Schema::dropIfExists('activity_soft_deleted_causers');
    }
});

test('unsearchable integer causer configuration returns no false positive suggestions', function (): void {
    Schema::create('activity_test_causers', function (Blueprint $table): void {
        $table->increments('causer_key');
        $table->string('name');
    });

    try {
        config()->set('nvl-activity.causer_suggestions.model', TestActivityCauser::class);
        config()->set('nvl-activity.causer_suggestions.search_attributes', ['missing_attribute']);

        $causer = TestActivityCauser::query()->create(['name' => 'Hidden']);
        ActivityLog::query()->create([
            'log_name' => 'test',
            'description' => 'Unsearchable causer activity',
            'causer_type' => $causer->getMorphClass(),
            'causer_id' => (string) $causer->getKey(),
            'event' => 'created',
        ]);

        expect(app(ActivityReader::class)->causers(SystemActor::Background, 'not-a-key'))
            ->toHaveCount(0);
    } finally {
        Schema::dropIfExists('activity_test_causers');
    }
});

test('causer suggestions never apply fuzzy matching to integer columns', function (): void {
    Schema::create('activity_test_causers', function (Blueprint $table): void {
        $table->increments('causer_key');
        $table->string('name');
    });

    try {
        config()->set('nvl-activity.causer_suggestions.model', TestActivityCauser::class);
        config()->set('nvl-activity.causer_suggestions.search_attributes', ['causer_key']);

        $causer = TestActivityCauser::query()->create(['name' => 'Integer key']);
        ActivityLog::query()->create([
            'log_name' => 'test',
            'description' => 'Integer causer activity',
            'causer_type' => $causer->getMorphClass(),
            'causer_id' => (string) $causer->getKey(),
            'event' => 'created',
        ]);

        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        $suggestions = app(ActivityReader::class)->causers(SystemActor::Background, 'not-a-key');

        expect($suggestions)->toHaveCount(0)
            ->and(collect($queries)->contains(
                static fn (string $query): bool => str_contains($query, 'causer_key')
                    && str_contains($query, 'like'),
            ))->toBeFalse();
    } finally {
        Schema::dropIfExists('activity_test_causers');
    }
});

test('causer suggestions scan a bounded number of the newest facts instead of aggregating the whole log', function (): void {
    Schema::create('activity_test_causers', function (Blueprint $table): void {
        $table->increments('causer_key');
        $table->string('name');
    });
    config(['nvl-activity.causer_suggestions.model' => TestActivityCauser::class, 'nvl-activity.causer_suggestions.scan_limit' => 3]);
    [$stale, $recent, $latest] = collect(['Stale', 'Recent', 'Latest'])->map(fn (string $name) => TestActivityCauser::query()->create(['name' => $name]))->all();
    foreach ([[$stale, '2026-11-01 10:00:00'], [$recent, '2026-11-02 10:00:00'], [$latest, '2026-11-03 10:00:00'], [$recent, '2026-11-04 10:00:00'], [$latest, '2026-11-05 10:00:00']] as [$causer, $createdAt]) {
        ActivityLog::query()->create(['description' => 'reviewed', 'causer_type' => $causer->getMorphClass(), 'causer_id' => $causer->getKey(), 'event' => 'created', 'created_at' => $createdAt]);
    }
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        if (str_contains($query->sql, (new ActivityLog)->getTable())) {
            $statements[] = strtolower($query->sql);
        }
    });

    $suggestions = app(ActivityReader::class)->causers(SystemActor::Background, limit: 2);

    expect($suggestions->modelKeys())->toBe([$latest->getKey(), $recent->getKey()])
        ->and($statements)->toHaveCount(1)
        ->and($statements[0])->toContain('limit 3')->not->toContain('group by')->not->toContain('max(');
});

test('restricted facts do not reveal causers', function (): void {
    Schema::create('activity_test_causers', function (Blueprint $table): void {
        $table->increments('causer_key');
        $table->string('name');
    });
    config(['nvl-activity.causer_suggestions.model' => TestActivityCauser::class]);
    $policies = new ActivityPolicyRegistry;
    $policies->register(new ActivityEventPolicy('reviewed'));
    $policies->register(new ActivityEventPolicy('audit.admin', audience: 'administrative'));
    app()->instance(ActivityPolicyRegistry::class, $policies);
    app()->instance(ActivityAuthorization::class, new class implements ActivityAuthorization
    {
        public function authorize(Authenticatable|SystemActor $actor, string $ability, Model|ActivitySubjectReference|null $subject = null): void
        {
            if ($ability === 'read_all') {
                throw new AuthorizationException;
            }
        }
    });
    $visible = TestActivityCauser::query()->create(['name' => 'Visible reviewer']);
    $hidden = TestActivityCauser::query()->create(['name' => 'Hidden administrator']);
    ActivityLog::query()->create(['description' => 'reviewed', 'causer_type' => $visible->getMorphClass(), 'causer_id' => $visible->getKey(), 'event' => 'reviewed', 'created_at' => '2026-11-01 10:00:00']);
    ActivityLog::query()->create(['description' => 'audited', 'causer_type' => $hidden->getMorphClass(), 'causer_id' => $hidden->getKey(), 'event' => 'audit.admin', 'created_at' => '2026-11-02 10:00:00']);

    expect(app(ActivityReader::class)->causers(SystemActor::Background)->modelKeys())->toBe([$visible->getKey()])
        ->and(app(ActivityReader::class)->causers(SystemActor::Background, 'administrator')->modelKeys())->toBe([]);
});

test('causer suggestions fold Bulgarian case on every supported database', function (string $term): void {
    Schema::create('activity_test_causers', function (Blueprint $table): void {
        $table->increments('causer_key');
        $table->string('name');
    });
    config(['nvl-activity.causer_suggestions.model' => TestActivityCauser::class]);
    $match = TestActivityCauser::query()->create(['name' => 'Иван Петров']);
    $other = TestActivityCauser::query()->create(['name' => 'Мария Георгиева']);
    foreach ([$match, $other] as $causer) {
        ActivityLog::query()->create(['description' => 'reviewed', 'causer_type' => $causer->getMorphClass(), 'causer_id' => $causer->getKey(), 'event' => 'created']);
    }

    expect(app(ActivityReader::class)->causers(SystemActor::Background, $term)->modelKeys())->toBe([$match->getKey()]);
})->with(['иван', 'ПЕТРОВ', 'иВаН пЕтРоВ']);

test('causer suggestions support custom configured search attributes while still excluding sensitive columns', function (): void {
    Schema::create('activity_test_causers', function (Blueprint $table): void {
        $table->increments('causer_key');
        $table->string('name');
        $table->string('username');
        $table->string('password');
    });
    config([
        'nvl-activity.causer_suggestions.model' => TestActivityCauser::class,
        'nvl-activity.causer_suggestions.search_attributes' => ['username', 'password'],
    ]);
    $causer = TestActivityCauser::query()->create(['name' => 'Ada Lovelace', 'username' => 'adalovelace', 'password' => 'top-secret']);
    ActivityLog::query()->create(['description' => 'reviewed', 'causer_type' => $causer->getMorphClass(), 'causer_id' => $causer->getKey(), 'event' => 'created']);

    $matches = app(ActivityReader::class)->causers(SystemActor::Background, 'adalovelace');
    expect($matches)->toHaveCount(1)
        ->and($matches->first()?->getAttributes())->toBe([
            'causer_key' => $causer->getKey(),
            'name' => 'Ada Lovelace',
            'username' => 'adalovelace',
        ])
        ->and(app(ActivityReader::class)->causers(SystemActor::Background, 'top-secret'))->toHaveCount(0);
});
