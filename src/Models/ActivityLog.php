<?php

declare(strict_types=1);

namespace Nvl\Activity\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Nvl\Activity\Builders\ActivityLogBuilder;
use Nvl\Activity\Builders\ActivityQuery;
use Nvl\Activity\Database\Factories\ActivityLogFactory;
use Nvl\Activity\Definitions\Tables\ActivityTables;
use Nvl\Activity\Exceptions\ActivityConfigurationException;
use Nvl\Activity\Services\ActivityModelRegistry;
use Nvl\Activity\Services\ActivityRelationLoader;
use Nvl\Activity\Services\ActivityStoreRegistry;
use Nvl\Activity\Support\ActivityInstantCast;
use Nvl\Support\Config\PackageStorage;

/**
 * Custom activity log model using UUID primary keys.
 *
 * @property string $id UUID primary key
 * @property string|null $log_name Activity log namespace
 * @property string $description Human-readable activity description
 * @property string|null $subject_type Polymorphic subject type
 * @property string|null $subject_id Subject identifier
 * @property string|null $causer_type Polymorphic causer type
 * @property string|null $causer_id Causer identifier
 * @property string|null $event Event identifier
 * @property Collection<int|string, mixed>|null $attribute_changes Tracked model attribute changes
 * @property Collection<int|string, mixed>|null $properties Structured activity metadata
 * @property string|null $batch_uuid Caller-owned activity batch UUID
 * @property Carbon|null $created_at Creation timestamp
 * @property Carbon|null $updated_at Last update timestamp
 *
 * @method static ActivityLogBuilder query()
 *
 * @api
 */
class ActivityLog extends Model
{
    /** @use HasFactory<ActivityLogFactory> */
    use HasFactory;

    use HasUuids;

    public const string DEFAULT_TABLE = ActivityTables::ActivityLog;

    private ?string $activityStoreName = null;

    /**
     * The primary key type.
     *
     * @var string
     */
    protected $keyType = 'string';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    /**
     * Indicates if the IDs are auto-incrementing.
     *
     * @var bool
     */
    public $incrementing = false;

    /** @var list<string> */
    protected $fillable = [
        'id', 'log_name', 'description', 'subject_type', 'subject_id', 'event',
        'causer_type', 'causer_id', 'attribute_changes', 'properties', 'batch_uuid',
        'created_at', 'updated_at',
    ];

    /** Native JSON casts belong to the package model, independently of logging adapters.
     * @return array<string,string>
     */
    protected function casts(): array
    {
        return [
            'properties' => 'collection', 'attribute_changes' => 'collection',
            'created_at' => ActivityInstantCast::class, 'updated_at' => ActivityInstantCast::class,
        ];
    }

    /**
     * Leave the timestamps to their UTC instant cast; Laravel's date handling would first format them as a wall clock.
     *
     * @return list<string>
     */
    public function getDates(): array
    {
        return [];
    }

    /** Take a fresh timestamp as a UTC instant. */
    public function freshTimestamp(): Carbon
    {
        return Carbon::now('UTC');
    }

    protected function newBaseQueryBuilder(): QueryBuilder
    {
        $connection = $this->getConnection();

        return new ActivityQuery($connection, $connection->getQueryGrammar(), $connection->getPostProcessor());
    }

    /** Resolve historical event semantics without changing the stored fact. */
    public function semanticEvent(): string
    {
        $event = trim($this->event ?? '');
        if ($event !== '') {
            return $event;
        }
        $changes = $this->attribute_changes?->all() ?? [];
        foreach ([$changes['attributes'] ?? [], $changes['old'] ?? [], $this->properties?->get('new', [])] as $values) {
            if (is_array($values) && $values !== []) {
                return 'updated';
            }
        }

        return 'activity_logged';
    }

    /**
     * Bind this instance to a registered activity store's table and connection.
     *
     * @internal
     */
    public function bindStore(string $store, string $table, ?string $connection = null): static
    {
        $this->activityStoreName = $store;
        $this->setTable($table);
        $this->setConnection($connection);

        return $this;
    }

    /**
     * Return the explicitly bound store name if set on this instance.
     *
     * @internal
     */
    public function boundActivityStore(): ?string
    {
        return $this->activityStoreName;
    }

    /**
     * Resolve the logical store name backing this activity log instance.
     */
    public function activityStore(): string
    {
        return $this->activityStoreName ?? ActivityStoreRegistry::instance()->storeNameForActivity($this);
    }

    /**
     * Resolve the package-owned activity storage table.
     */
    public function getTable(): string
    {
        if (is_string($this->table) && $this->table !== '') {
            return $this->table;
        }

        try {
            return ActivityTables::get(ActivityTables::ActivityLog);
        } catch (InvalidArgumentException) {
            throw ActivityConfigurationException::emptyTableName();
        }
    }

    /**
     * Resolve the optional package-owned activity storage connection.
     */
    public function getConnectionName(): ?string
    {
        try {
            return PackageStorage::connectionName($this->connection ?? PackageStorage::connection('activity') ?? parent::getConnectionName());
        } catch (InvalidArgumentException) {
            throw ActivityConfigurationException::invalidConnectionName();
        }
    }

    /**
     * Register the default Activity query builder.
     *
     * @param  QueryBuilder  $query
     */
    public function newEloquentBuilder($query): ActivityLogBuilder
    {
        return new ActivityLogBuilder($query);
    }

    /**
     * Create a query configured for Activity display surfaces.
     */
    public static function forDisplay(?string $store = null): ActivityLogBuilder
    {
        $query = $store !== null
            ? ActivityStoreRegistry::instance()->query($store)
            : ActivityModelRegistry::query();

        return $query->newestFirst();
    }

    /**
     * Create a query bound to a specific registered activity store.
     */
    public static function forStore(string $store): ActivityLogBuilder
    {
        return ActivityStoreRegistry::instance()->query($store);
    }

    /**
     * Create a query configured for a subject timeline surface.
     *
     * @param  string|int|list<string|int>  $subjectId
     */
    public static function forSubjectTimeline(string $subjectType, string|int|array $subjectId, ?string $store = null): ActivityLogBuilder
    {
        $resolvedStore = $store;
        if ($resolvedStore === null) {
            $stores = ActivityStoreRegistry::instance()->resolveForSubjectTypes([$subjectType]);
            if (count($stores) === 1) {
                $resolvedStore = $stores[0];
            }
        }

        return self::forDisplay($resolvedStore)->forSubject($subjectType, $subjectId);
    }

    /** @return MorphTo<Model, $this> */
    public function subject(): MorphTo
    {
        $relation = $this->morphTo('subject');
        if (config('nvl-activity.reads.include_soft_deleted_subjects', false)) {
            $relation->withTrashed();
        }

        return $relation;
    }

    /** @return MorphTo<Model, $this> */
    public function causer(): MorphTo
    {
        $relation = $this->morphTo('causer');
        $storedType = $this->getAttribute('causer_type');
        if (is_string($storedType) && trim($storedType) !== '') {
            $relatedClass = self::getActualClassNameForMorph($storedType);
            if (is_a($relatedClass, Model::class, true)) {
                $related = $this->newRelatedInstance($relatedClass);
                $relation->select(ActivityRelationLoader::causerColumns($related));
            }
        }

        return $relation;
    }

    /**
     * Return the package's runtime fixture factory.
     *
     * @internal
     */
    protected static function newFactory(): ActivityLogFactory
    {
        return ActivityLogFactory::new();
    }
}
