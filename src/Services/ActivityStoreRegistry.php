<?php

declare(strict_types=1);

namespace Nvl\Activity\Services;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use InvalidArgumentException;
use Nvl\Activity\Builders\ActivityLogBuilder;
use Nvl\Activity\Definitions\Tables\ActivityTables;
use Nvl\Activity\Exceptions\ActivityConfigurationException;
use Nvl\Activity\Models\ActivityLog;
use Nvl\Activity\Support\ActivityStoreDefinition;
use Nvl\Activity\Support\ActivitySubjectReference;
use Nvl\Support\Config\PackageStorage;

/**
 * Resolves named activity log stores, routes models/subjects to their dedicated tables,
 * and constructs store-bound ActivityLog instances and queries.
 *
 * @api
 */
final class ActivityStoreRegistry
{
    public const string DEFAULT_STORE = 'default';

    /** @var array<string, ActivityStoreDefinition> */
    private array $registered = [];

    public function __construct(
        private readonly Repository $configuration,
    ) {}

    /**
     * Programmatically register a named activity store during provider boot.
     */
    public function register(ActivityStoreDefinition $store): void
    {
        if ($store->name === self::DEFAULT_STORE) {
            throw new InvalidArgumentException('The default activity store is managed by nvl-activity.tables.log and nvl-activity.connection.');
        }

        $existing = $this->registered[$store->name] ?? null;
        if ($existing !== null && $existing == $store) {
            return;
        }
        if ($existing !== null) {
            throw new InvalidArgumentException("Activity store [{$store->name}] is already registered.");
        }

        $this->registered[$store->name] = $store;
    }

    /**
     * Resolve all configured and programmatically registered activity stores, including default.
     *
     * @return array<string, ActivityStoreDefinition>
     */
    public function all(): array
    {
        $default = $this->defaultStore();
        $stores = [self::DEFAULT_STORE => $default];

        foreach ($this->configuredStores() as $name => $definition) {
            $stores[$name] = $definition;
        }

        foreach ($this->registered as $name => $definition) {
            if (isset($stores[$name]) && $stores[$name] != $definition) {
                throw new InvalidArgumentException("Activity store [{$name}] conflicts with configuration.");
            }
            $stores[$name] = $definition;
        }

        $this->assertUniqueTargets($stores);

        return $stores;
    }

    /**
     * Return all store names in deterministic order (default first).
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->all());
    }

    /**
     * Report whether dedicated stores are configured alongside the default store.
     */
    public function isMultiStore(): bool
    {
        return count($this->all()) > 1;
    }

    /**
     * Report whether a named store is registered.
     */
    public function has(string $name): bool
    {
        return array_key_exists($name, $this->all());
    }

    /**
     * Resolve one named store definition or fail if unknown.
     */
    public function get(string $name): ActivityStoreDefinition
    {
        return $this->all()[$name] ?? throw new InvalidArgumentException("Activity store [{$name}] is not registered.");
    }

    /**
     * Return the default activity store definition.
     */
    public function defaultStore(): ActivityStoreDefinition
    {
        try {
            $table = ActivityTables::get(ActivityTables::ActivityLog);
        } catch (InvalidArgumentException) {
            throw ActivityConfigurationException::emptyTableName();
        }

        try {
            $connection = PackageStorage::connection('activity');
        } catch (InvalidArgumentException) {
            throw ActivityConfigurationException::invalidConnectionName();
        }

        return new ActivityStoreDefinition(
            name: self::DEFAULT_STORE,
            table: $table,
            connection: $connection,
        );
    }

    /**
     * Construct a configured ActivityLog instance bound to the given store.
     */
    public function newInstance(string $store = self::DEFAULT_STORE): ActivityLog
    {
        $definition = $this->get($store);
        $instance = ActivityModelRegistry::newInstance();

        return $instance->bindStore($definition->name, $definition->table, $definition->connection);
    }

    /**
     * Create a new Eloquent query builder bound to the given store.
     */
    public function query(string $store = self::DEFAULT_STORE): ActivityLogBuilder
    {
        return $this->newInstance($store)->newQuery();
    }

    /**
     * Resolve the configured store name for a model instance or class.
     *
     * @param  Model|class-string<Model>  $model
     */
    public function resolveForModel(Model|string $model): string
    {
        $class = $model instanceof Model ? $model::class : $model;

        if (! method_exists($class, 'activityLogStore')) {
            return self::DEFAULT_STORE;
        }

        $store = $class::activityLogStore();
        if (! is_string($store) || trim($store) === '') {
            throw new InvalidArgumentException("Model [{$class}] returned an invalid activity log store.");
        }

        return $this->get($store)->name;
    }

    /**
     * Resolve the target store name for a subject model, morph reference, or null.
     */
    public function resolveForSubject(Model|ActivitySubjectReference|null $subject): string
    {
        if ($subject instanceof Model) {
            return $this->resolveForModel($subject);
        }

        if ($subject instanceof ActivitySubjectReference) {
            $class = $this->resolveModelClassForMorphType($subject->type);

            return $class !== null ? $this->resolveForModel($class) : self::DEFAULT_STORE;
        }

        return self::DEFAULT_STORE;
    }

    /**
     * Resolve the candidate stores that may hold facts for the given subject types.
     *
     * Unknown or historical morph aliases cannot be mapped safely to a single model class,
     * so all registered stores are returned whenever any type cannot be resolved.
     *
     * @param  list<string>  $subjectTypes
     * @return list<string>
     */
    public function resolveForSubjectTypes(array $subjectTypes): array
    {
        if ($subjectTypes === []) {
            return $this->names();
        }

        $stores = [];
        foreach ($subjectTypes as $type) {
            $class = $this->resolveModelClassForMorphType($type);
            if ($class === null) {
                return $this->names();
            }
            $stores[$this->resolveForModel($class)] = true;
        }

        return array_keys($stores);
    }

    /**
     * Resolve the store name for an ActivityLog instance based on its bound store or table/connection.
     */
    public function storeNameForActivity(ActivityLog $activity): string
    {
        $bound = $activity->boundActivityStore();
        if ($bound !== null && $this->has($bound)) {
            return $bound;
        }

        $table = $activity->getTable();
        $connection = $activity->getConnectionName() ?? $this->defaultDatabaseConnectionName();

        foreach ($this->all() as $name => $definition) {
            if ($definition->table === $table && $this->effectiveConnectionName($definition->connection) === $connection) {
                return $name;
            }
        }

        return self::DEFAULT_STORE;
    }

    /**
     * Resolve the container-bound registry instance.
     *
     * @internal
     */
    public static function instance(): self
    {
        return Container::getInstance()->make(self::class);
    }

    /**
     * @return array<string, ActivityStoreDefinition>
     */
    private function configuredStores(): array
    {
        $configured = $this->configuration->get('nvl-activity.stores', []);
        if ($configured === null) {
            return [];
        }
        if (! is_array($configured)) {
            throw new InvalidArgumentException('Activity stores configuration must be a store-keyed map.');
        }

        $stores = [];
        foreach ($configured as $name => $options) {
            if (! is_string($name) || ! is_array($options)) {
                throw new InvalidArgumentException('Invalid Activity store configuration.');
            }
            if ($name === self::DEFAULT_STORE) {
                throw new InvalidArgumentException('The default activity store cannot be redefined in nvl-activity.stores.');
            }
            if (array_diff(array_keys($options), ['table', 'connection', 'retention_days']) !== []) {
                throw new InvalidArgumentException("Activity store [{$name}] contains unknown configuration keys.");
            }
            $table = $options['table'] ?? null;
            if (! is_string($table)) {
                throw new InvalidArgumentException("Activity store [{$name}] requires a string table name.");
            }
            $connection = $options['connection'] ?? null;
            if ($connection !== null && ! is_string($connection)) {
                throw new InvalidArgumentException("Activity store [{$name}] connection must be null or a connection name.");
            }
            $retentionDays = $options['retention_days'] ?? null;
            if ($retentionDays !== null && ! is_int($retentionDays)) {
                throw new InvalidArgumentException("Activity store [{$name}] retention_days must be null or a positive integer.");
            }

            $stores[$name] = new ActivityStoreDefinition(
                name: $name,
                table: $table,
                connection: $connection,
                retentionDays: $retentionDays,
            );
        }

        return $stores;
    }

    /**
     * Reject duplicate (connection, table) storage targets across different store names.
     *
     * @param  array<string, ActivityStoreDefinition>  $stores
     */
    private function assertUniqueTargets(array $stores): void
    {
        $seen = [];

        foreach ($stores as $name => $definition) {
            $connectionKey = $this->effectiveConnectionName($definition->connection) ?? '';
            $targetKey = $connectionKey.'|'.$definition->table;
            if (isset($seen[$targetKey])) {
                throw new InvalidArgumentException(sprintf(
                    'Activity stores [%s] and [%s] cannot target the same table [%s].',
                    $seen[$targetKey],
                    $name,
                    $definition->table,
                ));
            }
            $seen[$targetKey] = $name;
        }
    }

    /**
     * Resolve the effective database connection name for a store definition.
     */
    private function effectiveConnectionName(?string $storeConnection): ?string
    {
        if ($storeConnection !== null) {
            return $storeConnection;
        }

        $packageConnection = PackageStorage::connection('activity');
        if ($packageConnection !== null) {
            return $packageConnection;
        }

        return $this->defaultDatabaseConnectionName();
    }

    private function defaultDatabaseConnectionName(): ?string
    {
        $defaultConnection = $this->configuration->get('database.default');

        return is_string($defaultConnection) ? $defaultConnection : null;
    }

    /**
     * Resolve a morph alias or FQCN to an existing Eloquent model class without hydrating it.
     *
     * @return class-string<Model>|null
     */
    private function resolveModelClassForMorphType(string $morphType): ?string
    {
        $class = Relation::getMorphedModel($morphType) ?? $morphType;

        if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            return null;
        }

        /** @var class-string<Model> $class */
        return $class;
    }
}
