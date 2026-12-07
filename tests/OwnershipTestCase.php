<?php

declare(strict_types=1);

namespace Nvl\Activity\Tests;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Nvl\Activity\Contracts\ActivityAuthorization;
use Nvl\Activity\Providers\ActivityServiceProvider;
use Nvl\Activity\Tests\Fixtures\AllowsActivity;
use Nvl\Activity\Tests\Fixtures\ConfiguresActivityPolicies;
use Nvl\Activity\Tests\Fixtures\OwnershipActor;
use Nvl\Activity\Tests\Fixtures\OwnershipCompany;
use Nvl\Activity\Tests\Fixtures\OwnershipSubject;
use Nvl\Activity\Tests\Fixtures\OwnershipSubjectAdapter;
use Nvl\Activity\Tests\Fixtures\OwnershipTrashableSubject;
use Nvl\Ownership\Contracts\CentralAccess;
use Nvl\Ownership\Contracts\OwnerAccess;
use Nvl\Ownership\Contracts\OwnershipAdoptionAccess;
use Nvl\Ownership\Providers\OwnershipServiceProvider;
use Nvl\Ownership\Services\OwnershipAdoptionCoordinator;
use Nvl\Ownership\Services\OwnershipAdoptionRegistry;
use Nvl\Ownership\Tests\Fixtures\ReusesAdoptedSchema;
use Nvl\Ownership\ValueObjects\OwnershipMapping;
use Nvl\Ownership\ValueObjects\OwnershipOperation;
use Nvl\Support\Ownership\Services\OwnershipResourceRegistry;
use Nvl\Support\Ownership\ValueObjects\OwnershipResourceDefinition;
use Nvl\Support\Providers\LocaleServiceProvider;
use Nvl\Support\Providers\SupportServiceProvider;
use Nvl\Support\Testing\TestServiceHosts;
use Orchestra\Testbench\TestCase;

/** Exercises committed ownership and audit behavior without NVL Tenancy or Auth providers. */
abstract class OwnershipTestCase extends TestCase
{
    use ReusesAdoptedSchema;

    protected function mayReuseAdoptedSchema(): bool
    {
        return false;
    }

    /** @return list<class-string> */
    protected function getPackageProviders($app): array
    {
        return [LocaleServiceProvider::class, SupportServiceProvider::class, OwnershipServiceProvider::class, ActivityServiceProvider::class];
    }

    /** Configure owned package roots before immutable resource registration. */
    protected function defineEnvironment($app): void
    {
        $app['config']->set([
            'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'nvl-core.owners' => [OwnershipCompany::class, OwnershipActor::class],
            'nvl-ownership.enabled' => true, 'nvl-ownership.migrations.enabled' => false,
            'nvl-ownership.central_operations' => ['activity-maintain'],
            'nvl-tenancy.enabled' => false,
            'nvl-activity.causer_suggestions.model' => OwnershipActor::class,
            'auth.providers.users.model' => OwnershipActor::class,
        ]);
        if (getenv('NVL_OWNERSHIP_TEST_DRIVER') === 'pgsql') {
            $database = getenv('NVL_OWNERSHIP_TEST_DATABASE');
            if (! is_string($database) || preg_match('/^nvl_own_test_[a-z0-9_]+$/D', $database) !== 1) {
                throw new \RuntimeException('Native integration tests require a dedicated nvl_own_test_ database.');
            }
            $driver = (string) getenv('NVL_OWNERSHIP_TEST_DRIVER');
            $host = getenv('NVL_OWNERSHIP_TEST_HOST') ?: '/tmp';
            $port = getenv('NVL_OWNERSHIP_TEST_PORT') ?: '5432';
            if (! TestServiceHosts::admitsDatabaseHost($host) || ! ctype_digit($port)) {
                throw new \RuntimeException('Native ownership fixtures require a loopback service and explicit numeric port.');
            }
            $connection = ['driver' => $driver, 'url' => null, 'host' => $host, 'port' => $port, 'database' => $database, 'username' => getenv('NVL_OWNERSHIP_TEST_USERNAME') ?: get_current_user(), 'password' => getenv('NVL_OWNERSHIP_TEST_PASSWORD') ?: '', 'prefix' => '', 'timezone' => 'UTC'];
            $connection += ['charset' => 'utf8', 'search_path' => 'public', 'sslmode' => 'prefer'];
            $app['config']->set('database.connections.sqlite', $connection);
        }
    }

    /** Install real package storage and activate through the reviewed coordinator. */
    use ConfiguresActivityPolicies;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureActivityPolicies();
        $this->app->bind(ActivityAuthorization::class, AllowsActivity::class);
        $this->startAdoptedSchema($this->mayReuseAdoptedSchema());
        $schema = DB::getSchemaBuilder();
        if (! $this->hasRetainedOwnershipSchema()) {
            if (getenv('NVL_OWNERSHIP_TEST_DRIVER') === 'pgsql') {
                $this->assertSame(getenv('NVL_OWNERSHIP_TEST_DRIVER'), DB::connection()->getDriverName());
                if (DB::connection()->getDatabaseName() !== getenv('NVL_OWNERSHIP_TEST_DATABASE')) {
                    throw new \RuntimeException('The actual native source differs from the dedicated test database.');
                }
                $schema->dropAllTables();
            }
            foreach (['activity_test_companies', 'activity_test_actors'] as $table) {
                $schema->create($table, static fn (Blueprint $table) => $table->unsignedBigInteger('id')->primary());
            }
            $schema->table('activity_test_actors', static function (Blueprint $table): void {
                $table->string('name')->nullable();
                $table->string('email')->nullable();
                $table->string('password')->nullable();
            });
        }
        OwnershipCompany::query()->insert([['id' => 7], ['id' => 8]]);
        OwnershipActor::query()->create(['id' => 1, 'name' => 'Operator', 'email' => 'operator@example.test', 'password' => 'private hash']);
        if (! $this->hasRetainedOwnershipSchema()) {
            $schema->create('activity_test_subjects', static function (Blueprint $table): void {
                $table->unsignedBigInteger('id')->primary();
                $table->unsignedBigInteger('company_id');
                $table->string('name');
                $table->foreign('company_id')->references('id')->on('activity_test_companies');
            });
            $schema->create('activity_test_trashable_subjects', static function (Blueprint $table): void {
                $table->unsignedBigInteger('id')->primary();
                $table->unsignedBigInteger('company_id');
                $table->string('name');
                $table->softDeletes();
                $table->foreign('company_id')->references('id')->on('activity_test_companies');
            });
        }
        $this->app->make(OwnershipResourceRegistry::class)->register(new OwnershipResourceDefinition('fixture.subjects', 'fixture', OwnershipSubject::class, OwnershipSubject::ownershipDefinition()));
        $this->app->make(OwnershipResourceRegistry::class)->register(new OwnershipResourceDefinition('fixture.trashable_subjects', 'fixture', OwnershipTrashableSubject::class, OwnershipTrashableSubject::ownershipDefinition()));
        $this->app->make(OwnershipAdoptionRegistry::class)->register('fixture', OwnershipSubjectAdapter::class);
        if (! $this->hasRetainedOwnershipSchema()) {
            foreach (glob(__DIR__.'/../database/migrations/*.php') ?: [] as $path) {
                (require $path)->up();
            }
            (require __DIR__.'/../../ownership/database/migrations/ownership/2026_10_18_000001_nvl_ownership_create_adoption_tables.php')->up();
        }
        $this->app->bind(OwnerAccess::class, static fn () => new class implements OwnerAccess
        {
            public function assertCanEnter(Authenticatable $actor, Model $owner): void {}
        });
        $this->app->bind(CentralAccess::class, static fn () => new class implements CentralAccess
        {
            public function assertCanRun(string $operation, Authenticatable $actor): void {}
        });
        $this->app->bind(OwnershipAdoptionAccess::class, static fn () => new class implements OwnershipAdoptionAccess
        {
            public function authorize(OwnershipOperation $operation): void {}
        });
        $this->app->instance(MaintenanceMode::class, new class implements MaintenanceMode
        {
            public function activate(array $payload): void {}

            public function deactivate(): void {}

            public function active(): bool
            {
                return true;
            }

            public function data(): array
            {
                return [];
            }
        });
        if (! $this->hasRetainedOwnershipSchema()) {
            $operation = new OwnershipOperation('adopt-activity', 'operator', '1');
            $coordinator = $this->app->make(OwnershipAdoptionCoordinator::class);
            $plan = $coordinator->prepare(['activity', 'fixture'], $this->reviewedMappings(), $operation);
            $coordinator->backfill($plan, 100, $operation);
            $coordinator->activate($plan, $operation);
        }
    }

    /** @return list<OwnershipMapping> */
    protected function reviewedMappings(): array
    {
        return [];
    }
}
