<?php

declare(strict_types=1);

namespace Nvl\Activity\Services;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Nvl\Activity\Definitions\Tables\ActivityTables;
use Nvl\Activity\Enums\ActivityDoctorSeverity;
use Nvl\Activity\Jobs\PurgeActivityLogsJob;
use Nvl\Activity\Models\ActivityLog;
use Nvl\Support\Config\PackageOptions;
use Nvl\Support\Config\PackageStorage;
use Throwable;

/**
 * Validates the configured activity schema and runtime adoption contract.
 *
 * @api
 */
final class ActivityDoctor
{
    /** @var list<string> */
    private const array NON_DURABLE_QUEUE_DRIVERS = [
        'background',
        'deferred',
        'null',
        'sync',
    ];

    /**
     * Inspect every non-mutating package readiness requirement.
     *
     * @return list<array{key:string,severity:ActivityDoctorSeverity,passed:bool,message:string}>
     */
    public function inspect(): array
    {
        try {
            $model = ActivityModelRegistry::newInstance();
            $connection = $model->getConnection();
            $schema = $connection->getSchemaBuilder();
            $driver = $connection->getDriverName();
            $table = $model->getTable();
            $probe = static fn () => [
                $exists = $schema->hasTable($table),
                $schema,
                $driver,
                $table,
            ];
            [$exists, $schema, $driver, $table] = $connection->transactionLevel() > 0
                ? $connection->transaction($probe)
                : $probe();

            $runSchemaChecks = fn (): array => [
                $this->connectionCheck(true),
                $this->tableCheck($table, $exists),
                $this->columnCheck($schema, $table, $exists),
                $this->identifierCheck($schema, $table, $exists),
                $this->jsonCheck($schema, $table, $exists, $driver),
                $this->indexCheck($schema, $table, $exists, $driver),
            ];
            $schemaChecks = $connection->transactionLevel() > 0
                ? $connection->transaction($runSchemaChecks)
                : $runSchemaChecks();
        } catch (Throwable) {
            $schemaChecks = [$this->connectionCheck(false)];
        }

        return [
            ...$schemaChecks,
            ...$this->additionalStoreChecks(),
            $this->configurationCheck(),
            $this->migrationOwnershipCheck(),
            $this->activityModelCheck(),
            $this->eventPoliciesCheck(),
            $this->retentionImportanceCheck(),
            $this->queueCheck(),
            $this->cacheLockCheck(),
            $this->scheduleCheck(),
        ];
    }

    /**
     * Inspect configured non-default activity stores and mapped model store bindings.
     *
     * @return list<array{key:string,severity:ActivityDoctorSeverity,passed:bool,message:string}>
     */
    private function additionalStoreChecks(): array
    {
        $registry = app(ActivityStoreRegistry::class);

        try {
            $stores = $registry->all();
        } catch (Throwable $exception) {
            return [$this->check(
                key: 'stores.configuration',
                severity: ActivityDoctorSeverity::Error,
                passed: false,
                message: $exception->getMessage(),
            )];
        }

        $checks = [];

        foreach ($stores as $name => $definition) {
            if ($name === ActivityStoreRegistry::DEFAULT_STORE) {
                continue;
            }

            $prefix = "stores.{$name}";
            try {
                $model = $registry->newInstance($name);
                $connection = $model->getConnection();
                $schema = $connection->getSchemaBuilder();
                $driver = $connection->getDriverName();
                $table = $definition->table;
                $probe = static fn (): array => [
                    $schema->hasTable($table),
                    $schema,
                    $driver,
                    $table,
                ];
                [$exists, $schema, $driver, $table] = $connection->transactionLevel() > 0
                    ? $connection->transaction($probe)
                    : $probe();

                $runStoreChecks = fn (): array => [
                    $this->prefixedCheck($prefix.'.connection', $this->connectionCheck(true)),
                    $this->prefixedCheck($prefix.'.table', $this->tableCheck($table, $exists)),
                    $this->prefixedCheck($prefix.'.columns', $this->columnCheck($schema, $table, $exists)),
                    $this->prefixedCheck($prefix.'.identifiers', $this->identifierCheck($schema, $table, $exists)),
                    $this->prefixedCheck($prefix.'.json', $this->jsonCheck($schema, $table, $exists, $driver)),
                    $this->prefixedCheck($prefix.'.indexes', $this->indexCheck($schema, $table, $exists, $driver)),
                ];
                $storeChecks = $connection->transactionLevel() > 0
                    ? $connection->transaction($runStoreChecks)
                    : $runStoreChecks();
                array_push($checks, ...$storeChecks);
            } catch (Throwable) {
                $checks[] = $this->prefixedCheck($prefix.'.connection', $this->connectionCheck(false));
            }
        }

        $invalidModels = [];
        foreach (app(MappingRegistry::class)->all() as $modelClass => $_mapping) {
            if (! is_subclass_of($modelClass, Model::class) || ! method_exists($modelClass, 'activityLogStore')) {
                continue;
            }
            try {
                $registry->resolveForModel($modelClass);
            } catch (Throwable) {
                $invalidModels[] = $modelClass;
            }
        }

        if ($invalidModels !== []) {
            $checks[] = $this->check(
                key: 'stores.models',
                severity: ActivityDoctorSeverity::Error,
                passed: false,
                message: 'Mapped models reference unregistered activity stores: '.implode(', ', $invalidModels),
            );
        }

        return $checks;
    }

    /**
     * Clone a schema check with a store-specific diagnostic key.
     *
     * @param  array{key:string,severity:ActivityDoctorSeverity,passed:bool,message:string}  $check
     * @return array{key:string,severity:ActivityDoctorSeverity,passed:bool,message:string}
     */
    private function prefixedCheck(string $key, array $check): array
    {
        $check['key'] = $key;

        return $check;
    }

    /**
     * Warn when automatic vendor loading overlaps a published migration copy.
     *
     * @return array{key:string,severity:ActivityDoctorSeverity,passed:bool,message:string}
     */
    private function migrationOwnershipCheck(): array
    {
        $duplicates = config('nvl-activity.migrations.enabled') === true
            ? $this->publishedMigrationDuplicates(dirname(__DIR__, 2).'/database/migrations')
            : [];

        return $this->check(
            key: 'migrations.ownership',
            severity: ActivityDoctorSeverity::Warning,
            passed: $duplicates === [],
            message: $this->translated(
                $duplicates === [] ? 'migration_ownership_clear' : 'migration_ownership_conflict',
                ['migrations' => implode(', ', $duplicates)],
            ),
        );
    }

    /**
     * Find host migrations whose timestamp-independent names match package migrations.
     *
     * @return list<string>
     */
    private function publishedMigrationDuplicates(string $packagePath): array
    {
        $packageMigrations = glob($packagePath.'/*.php') ?: [];
        $hostMigrations = glob(database_path('migrations/*.php')) ?: [];
        $packageNames = array_map($this->migrationName(...), $packageMigrations);
        $duplicates = [];

        foreach ($hostMigrations as $migration) {
            $name = $this->migrationName($migration);

            if (in_array($name, $packageNames, true)) {
                $duplicates[] = $name;
            }
        }

        sort($duplicates);

        return array_values(array_unique($duplicates));
    }

    /**
     * Remove Laravel's timestamp prefix from a migration filename.
     */
    private function migrationName(string $path): string
    {
        return (string) preg_replace(
            '/^\d{4}_\d{2}_\d{2}_\d{6}_/',
            '',
            pathinfo($path, PATHINFO_FILENAME),
        );
    }

    /**
     * Validate strict package switches and storage identity values.
     *
     * @return array{key:string,severity:ActivityDoctorSeverity,passed:bool,message:string}
     */
    private function configurationCheck(): array
    {
        try {
            $connection = PackageStorage::connection('activity');
            $table = ActivityTables::get(ActivityTables::ActivityLog);
            $storageValid = true;
        } catch (\InvalidArgumentException) {
            $connection = null;
            $table = '';
            $storageValid = false;
        }
        $migrationsEnabled = config('nvl-activity.migrations.enabled');
        $passed = is_bool($migrationsEnabled)
            && is_bool(config('nvl-activity.retention.schedule.enabled'))
            && trim($table) !== ''
            && ($connection === null || trim($connection) !== '')
            && $storageValid;

        return $this->check(
            key: 'configuration.values',
            severity: ActivityDoctorSeverity::Error,
            passed: $passed,
            message: $this->translated(
                $passed ? 'configuration_values_valid' : 'configuration_values_invalid',
            ),
        );
    }

    /**
     * Report whether the configured activity storage connection can be inspected safely.
     *
     * @return array{key:string,severity:ActivityDoctorSeverity,passed:bool,message:string}
     */
    private function connectionCheck(bool $available): array
    {
        return $this->check(
            key: 'schema.connection',
            severity: ActivityDoctorSeverity::Error,
            passed: $available,
            message: $this->translated(
                $available ? 'schema_connection_available' : 'schema_connection_unavailable',
            ),
        );
    }

    /**
     * Validate the configured activity table exists.
     *
     * @return array{key:string,severity:ActivityDoctorSeverity,passed:bool,message:string}
     */
    private function tableCheck(string $table, bool $exists): array
    {
        return $this->check(
            key: 'schema.table',
            severity: ActivityDoctorSeverity::Error,
            passed: $exists,
            message: $this->translated(
                $exists ? 'schema_table_exists' : 'schema_table_missing',
                ['table' => $table],
            ),
        );
    }

    /**
     * Validate the native fact schema.
     *
     * @return array{key:string,severity:ActivityDoctorSeverity,passed:bool,message:string}
     */
    private function columnCheck(Builder $schema, string $table, bool $exists): array
    {
        $columns = [
            'id',
            'log_name',
            'description',
            'subject_type',
            'subject_id',
            'event',
            'causer_type',
            'causer_id',
            'properties',
            'batch_uuid',
            'created_at',
            'updated_at',
        ];

        $columns[] = 'attribute_changes';

        $missing = $exists
            ? array_values(array_filter(
                $columns,
                static fn (string $column): bool => ! $schema->hasColumn($table, $column),
            ))
            : $columns;

        return $this->check(
            key: 'schema.columns',
            severity: ActivityDoctorSeverity::Error,
            passed: $missing === [],
            message: $missing === []
                ? $this->translated('schema_columns_present')
                : $this->translated('schema_columns_missing', [
                    'columns' => implode(', ', $missing),
                ]),
        );
    }

    /**
     * Validate UUID primary and polymorphic identifier storage compatibility.
     *
     * @return array{key:string,severity:ActivityDoctorSeverity,passed:bool,message:string}
     */
    private function identifierCheck(Builder $schema, string $table, bool $exists): array
    {
        if (! $exists || ! $this->hasColumns($schema, $table, ['id', 'subject_id', 'causer_id', 'batch_uuid'])) {
            return $this->check(
                key: 'schema.identifiers',
                severity: ActivityDoctorSeverity::Error,
                passed: false,
                message: $this->translated('schema_identifiers_unavailable'),
            );
        }

        $columns = collect($schema->getColumns($table))->keyBy('name');
        $id = $columns->get('id');
        $subjectId = $columns->get('subject_id');
        $causerId = $columns->get('causer_id');
        $batchUuid = $columns->get('batch_uuid');
        $hasPrimaryId = collect($schema->getIndexes($table))->contains(
            static fn (array $index): bool => $index['primary'] === true
                && $index['columns'] === ['id'],
        );
        $passed = is_array($id)
            && is_array($subjectId)
            && is_array($causerId)
            && is_array($batchUuid)
            && $this->isStringColumn($id)
            && $this->isStringColumn($subjectId)
            && $this->isStringColumn($causerId)
            && $this->isStringColumn($batchUuid)
            && $id['auto_increment'] === false
            && $hasPrimaryId;

        return $this->check(
            key: 'schema.identifiers',
            severity: ActivityDoctorSeverity::Error,
            passed: $passed,
            message: $passed
                ? $this->translated('schema_identifiers_compatible')
                : $this->translated('schema_identifiers_incompatible'),
        );
    }

    /**
     * Validate structured activity properties use JSON-compatible columns.
     *
     * @return array{key:string,severity:ActivityDoctorSeverity,passed:bool,message:string}
     */
    private function jsonCheck(
        Builder $schema,
        string $table,
        bool $exists,
        string $driver,
    ): array {
        $columns = ['properties', 'attribute_changes'];

        if (! $exists || ! $this->hasColumns($schema, $table, $columns)) {
            return $this->check(
                key: 'schema.json',
                severity: ActivityDoctorSeverity::Error,
                passed: false,
                message: $this->translated('schema_json_unavailable'),
            );
        }

        $compatibleTypes = $driver === 'pgsql'
            ? ['json', 'jsonb']
            : ['json', 'jsonb', 'longtext', 'text'];
        $invalid = array_values(array_filter(
            $columns,
            fn (string $column): bool => ! in_array(
                strtolower($schema->getColumnType($table, $column)),
                $compatibleTypes,
                true,
            ),
        ));

        return $this->check(
            key: 'schema.json',
            severity: ActivityDoctorSeverity::Error,
            passed: $invalid === [],
            message: $invalid === []
                ? $this->translated('schema_json_compatible')
                : $this->translated('schema_json_incompatible', [
                    'columns' => implode(', ', $invalid),
                ]),
        );
    }

    /**
     * Validate indexes used by subject, causer, feed, and purge queries.
     *
     * @return array{key:string,severity:ActivityDoctorSeverity,passed:bool,message:string}
     */
    private function indexCheck(Builder $schema, string $table, bool $exists, string $driver): array
    {
        if (! $exists) {
            return $this->check(
                key: 'schema.indexes',
                severity: ActivityDoctorSeverity::Warning,
                passed: false,
                message: $this->translated('schema_indexes_unavailable'),
            );
        }

        $indexes = $schema->getIndexes($table);
        $required = [
            ['subject_type', 'subject_id'],
            ['causer_type', 'causer_id'],
            ['created_at', 'id'],
            ['event', 'created_at'],
        ];
        $missing = array_values(array_filter(
            $required,
            fn (array $columns): bool => ! $this->hasIndexColumns($indexes, $columns),
        ));
        if ($driver === 'pgsql' && ! $schema->hasIndex($table, str_replace('.', '_', $table).'_newest_first_index')) {
            $missing[] = ['created_at DESC NULLS LAST', 'id DESC'];
        }

        return $this->check(
            key: 'schema.indexes',
            severity: ActivityDoctorSeverity::Warning,
            passed: $missing === [],
            message: $missing === []
                ? $this->translated('schema_indexes_present')
                : $this->translated('schema_indexes_missing', [
                    'indexes' => implode(', ', array_map(
                        static fn (array $columns): string => '('.implode(', ', $columns).')',
                        $missing,
                    )),
                ]),
        );
    }

    /**
     * Validate the configured activity model binding.
     *
     * @return array{key:string,severity:ActivityDoctorSeverity,passed:bool,message:string}
     */
    private function activityModelCheck(): array
    {
        $class = ActivityModelRegistry::modelClass();

        return $this->check('binding.activity_model', ActivityDoctorSeverity::Error,
            is_subclass_of($class, ActivityLog::class) || $class === ActivityLog::class,
            'Native Activity model: '.$class);
    }

    /** @return array{key:string,severity:ActivityDoctorSeverity,passed:bool,message:string} */
    private function eventPoliciesCheck(): array
    {
        try {
            $passed = app(ActivityPolicyRegistry::class)->all() !== [];
        } catch (Throwable) {
            $passed = false;
        }

        return $this->check('events.policies', ActivityDoctorSeverity::Error, $passed,
            $passed ? 'Native Activity event policies are registered.' : 'Register valid nvl-activity.events policies before recording facts.');
    }

    /**
     * Report the fail-safe retention policy for important activity evidence.
     *
     * @return array{key:string,severity:ActivityDoctorSeverity,passed:bool,message:string}
     */
    private function retentionImportanceCheck(): array
    {
        return $this->check(
            key: 'retention.importance',
            severity: ActivityDoctorSeverity::Error,
            passed: true,
            message: $this->translated('retention_importance_protected'),
        );
    }

    /**
     * Validate queued maintenance configuration when automated entrypoints are enabled.
     *
     * @return array{key:string,severity:ActivityDoctorSeverity,passed:bool,message:string}
     */
    private function queueCheck(): array
    {
        try {
            $queue = PackageOptions::queueName('activity');
            $defaultConnection = PackageOptions::queueConnection('activity');
        } catch (\InvalidArgumentException $exception) {
            return $this->check('retention.queue', ActivityDoctorSeverity::Warning, false, $exception->getMessage());
        }
        $connections = config('queue.connections');
        $passed = trim($queue) !== ''
            && trim($defaultConnection) !== ''
            && is_array($connections)
            && $this->queueConnectionHasSafeVisibility(trim($defaultConnection), $connections);

        return $this->check(
            key: 'retention.queue',
            severity: ActivityDoctorSeverity::Warning,
            passed: $passed,
            message: $passed
                ? $this->translated('queue_safe', [
                    'seconds' => PurgeActivityLogsJob::TIMEOUT_SECONDS,
                ])
                : $this->translated('queue_unsafe', [
                    'seconds' => PurgeActivityLogsJob::TIMEOUT_SECONDS,
                ]),
        );
    }

    /**
     * Validate one queue connection and every connection behind a failover driver.
     *
     * @param  array<array-key, mixed>  $connections
     * @param  list<string>  $visited
     */
    private function queueConnectionHasSafeVisibility(
        string $connectionName,
        array $connections,
        array $visited = [],
    ): bool {
        if ($connectionName === '' || in_array($connectionName, $visited, true)) {
            return false;
        }

        $connection = $connections[$connectionName] ?? null;

        if (! is_array($connection)) {
            return false;
        }

        $driver = $connection['driver'] ?? null;

        if (! is_string($driver) || trim($driver) === '') {
            return false;
        }

        $driver = strtolower(trim($driver));

        if (in_array($driver, self::NON_DURABLE_QUEUE_DRIVERS, true)) {
            return false;
        }

        if ($driver === 'failover') {
            $failoverConnections = $connection['connections'] ?? null;

            if (! is_array($failoverConnections)
                || ! array_is_list($failoverConnections)
                || $failoverConnections === []) {
                return false;
            }

            $visited[] = $connectionName;

            foreach ($failoverConnections as $failoverConnection) {
                if (! is_string($failoverConnection)
                    || ! $this->queueConnectionHasSafeVisibility(
                        trim($failoverConnection),
                        $connections,
                        $visited,
                    )) {
                    return false;
                }
            }

            return true;
        }

        $retryAfter = $connection['retry_after'] ?? null;

        return is_int($retryAfter) && $retryAfter > PurgeActivityLogsJob::TIMEOUT_SECONDS;
    }

    /**
     * Validate that purge and scheduler locks use a production-capable cache store.
     *
     * @return array{key:string,severity:ActivityDoctorSeverity,passed:bool,message:string}
     */
    private function cacheLockCheck(): array
    {
        $defaultStore = config('cache.default');
        $stores = config('cache.stores');
        $passed = is_string($defaultStore)
            && trim($defaultStore) !== ''
            && is_array($stores)
            && $this->cacheStoreHasSafeLocks(trim($defaultStore), $stores);

        return $this->check(
            key: 'retention.cache_lock',
            severity: ActivityDoctorSeverity::Warning,
            passed: $passed,
            message: $this->translated(
                $passed ? 'cache_lock_safe' : 'cache_lock_unsafe',
            ),
        );
    }

    /**
     * Validate one canonical cache store without cross-domain failover.
     *
     * @param  array<array-key, mixed>  $stores
     */
    private function cacheStoreHasSafeLocks(
        string $storeName,
        array $stores,
    ): bool {
        if ($storeName === '') {
            return false;
        }

        $storeConfiguration = $stores[$storeName] ?? null;
        if (! is_array($storeConfiguration)) {
            return false;
        }

        $driver = $storeConfiguration['driver'] ?? null;
        if (! is_string($driver) || trim($driver) === '') {
            return false;
        }

        $driver = strtolower(trim($driver));
        if (in_array($driver, ['array', 'failover', 'null'], true)) {
            return false;
        }

        try {
            return Cache::store($storeName)->getStore() instanceof LockProvider;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Validate opt-in retention scheduling configuration.
     *
     * @return array{key:string,severity:ActivityDoctorSeverity,passed:bool,message:string}
     */
    private function scheduleCheck(): array
    {
        $enabled = config('nvl-activity.retention.schedule.enabled', false) === true;

        if (! $enabled) {
            return $this->check(
                key: 'retention.schedule',
                severity: ActivityDoctorSeverity::Warning,
                passed: true,
                message: $this->translated('schedule_disabled'),
            );
        }

        $time = config('nvl-activity.retention.schedule.time');
        $days = config('nvl-activity.retention.system_logs_days');
        $passed = is_string($time)
            && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time) === 1
            && is_int($days)
            && $days > 0;

        return $this->check(
            key: 'retention.schedule',
            severity: ActivityDoctorSeverity::Warning,
            passed: $passed,
            message: $passed
                ? $this->translated('schedule_enabled', ['time' => (string) $time])
                : $this->translated('schedule_invalid'),
        );
    }

    /**
     * Determine whether all requested columns exist.
     *
     * @param  list<string>  $columns
     */
    private function hasColumns(Builder $schema, string $table, array $columns): bool
    {
        return collect($columns)->every(
            static fn (string $column): bool => $schema->hasColumn($table, $column),
        );
    }

    /**
     * Determine whether a schema column provides string identifier storage.
     *
     * @param  array<string, mixed>  $column
     */
    private function isStringColumn(array $column): bool
    {
        $typeName = $column['type_name'] ?? null;

        if (! is_string($typeName)) {
            return false;
        }

        $type = strtolower($typeName);

        return in_array($type, ['char', 'string', 'text', 'uuid', 'varchar'], true);
    }

    /**
     * Determine whether an index starts with the required ordered columns.
     *
     * @param  list<array{name: string, columns: list<string>, type: string, unique: bool, primary: bool}>  $indexes
     * @param  list<string>  $requiredColumns
     */
    private function hasIndexColumns(array $indexes, array $requiredColumns): bool
    {
        return collect($indexes)->contains(
            static fn (array $index): bool => array_slice(
                $index['columns'],
                0,
                count($requiredColumns),
            ) === $requiredColumns,
        );
    }

    /**
     * Resolve one localized package-doctor message.
     *
     * @param  array<string, scalar>  $replacements
     */
    private function translated(string $key, array $replacements = []): string
    {
        return (string) trans(
            "nvl-activity::activity/general.doctor.messages.{$key}",
            $replacements,
        );
    }

    /** @return array{key:string,severity:ActivityDoctorSeverity,passed:bool,message:string} */
    private function check(string $key, ActivityDoctorSeverity $severity, bool $passed, string $message): array
    {
        return compact('key', 'severity', 'passed', 'message');
    }
}
