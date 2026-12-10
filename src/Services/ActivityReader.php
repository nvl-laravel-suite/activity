<?php

declare(strict_types=1);

namespace Nvl\Activity\Services;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Nvl\Activity\Builders\ActivityLogBuilder;
use Nvl\Activity\Contracts\ActivityTimelineSource;
use Nvl\Activity\Models\ActivityLog;
use Nvl\Activity\Support\ActivityInstantCast;
use Nvl\Activity\Support\ActivitySearch;
use Nvl\Activity\Support\ActivitySubjectReference;
use Nvl\Activity\Support\ModelKeyIdentifierValidator;
use Nvl\Support\Enums\SystemActor;
use ReflectionClass;

/**
 * Authorized native activity queries, bounded merged timelines and safe historical causers.
 *
 * @api
 */
final readonly class ActivityReader
{
    private const int MAXIMUM_MULTI_STORE_WINDOW = 10_000;

    public function __construct(
        private ActivityAccess $access,
        private ActivityRelationLoader $relations,
        private TimelineFilter $timelineFilter,
        private ModelKeyIdentifierValidator $modelKeyIdentifierValidator,
        private ActivityPolicyRegistry $policies,
        private ActivityStoreRegistry $stores,
    ) {}

    /**
     * All filters use snake_case; null omits an optional predicate. Unknown keys fail.
     *
     * @param array{store?:string|null,search?: string|null,event?:string|null,events?:list<string>,causer_id?:string|int|null,
     * subject_type?:string|null,subject_id?:string|int|null,subjects?:list<ActivitySubjectReference>,
     * subject_or_causer?:ActivitySubjectReference,created_at_from?:DateTimeInterface|string|null,
     * created_at_to?:DateTimeInterface|string|null,per_page?:int,page?:int} $filters
     * @return LengthAwarePaginator<int, ActivityLog>
     */
    public function paginate(array $filters, Authenticatable|SystemActor $actor): LengthAwarePaginator
    {
        $filters = $this->filters($filters);
        $this->access->authorize($actor, 'read');
        $targetStores = $this->targetStores($filters);

        if (count($targetStores) === 1) {
            $query = $this->indexQueryForStore($targetStores[0], $filters, $actor);
            $page = $query->paginate($filters['per_page'], ['*'], 'page', $filters['page']);
            $this->relations->load(new EloquentCollection($page->items()));

            return $page;
        }

        $perPage = $filters['per_page'];
        $currentPage = $filters['page'];
        $offset = ($currentPage - 1) * $perPage;
        $needed = $offset + $perPage;

        if ($needed > self::MAXIMUM_MULTI_STORE_WINDOW) {
            throw new InvalidArgumentException(sprintf(
                'Multi-store offset pagination is bounded to %d rows; filter by store or use cursor pagination.',
                self::MAXIMUM_MULTI_STORE_WINDOW,
            ));
        }

        $total = 0;
        foreach ($targetStores as $store) {
            $total += $this->indexQueryForStore($store, $filters, $actor)->count();
        }

        if ($total === 0 || $offset >= $total) {
            return new LengthAwarePaginator(
                new EloquentCollection,
                $total,
                $perPage,
                $currentPage,
                ['path' => Paginator::resolveCurrentPath(), 'pageName' => 'page'],
            );
        }

        $candidates = [];
        foreach ($targetStores as $store) {
            foreach ($this->indexQueryForStore($store, $filters, $actor)->limit($needed)->get() as $item) {
                $candidates[] = ['store' => $store, 'item' => $item];
            }
        }

        usort($candidates, fn (array $left, array $right): int => $this->compareNewestFirst($left['item'], $left['store'], $right['item'], $right['store']));
        $pageItems = new EloquentCollection(array_map(
            static fn (array $entry): ActivityLog => $entry['item'],
            array_slice($candidates, $offset, $perPage),
        ));
        $this->relations->load($pageItems);

        return new LengthAwarePaginator(
            $pageItems,
            $total,
            $perPage,
            $currentPage,
            ['path' => Paginator::resolveCurrentPath(), 'pageName' => 'page'],
        );
    }

    /** @param array{store?:string|null,search?:string|null,event?:string|null,events:list<string>,causer_id?:string|int|null,subject_type?:string|null,subject_id?:string|int|null,subjects?:list<ActivitySubjectReference>,subject_or_causer?:ActivitySubjectReference,created_at_from?:CarbonImmutable|null,created_at_to?:CarbonImmutable|null,per_page:int,page:int} $filters
     */
    private function indexQueryForStore(string $store, array $filters, Authenticatable|SystemActor $actor): ActivityLogBuilder
    {
        $query = $this->stores->query($store)->newestFirst()->applyIndexFilters($filters);
        $this->policies->visible($query, $actor, $this->access);
        if (isset($filters['subjects'])) {
            $references = $filters['subjects'];
            if ($references === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where(function (Builder $query) use ($references): void {
                    foreach ($references as $reference) {
                        $query->orWhere(fn (Builder $pair) => $pair->where('subject_type', $reference->type)->where('subject_id', (string) $reference->id));
                    }
                });
            }
        }
        if (isset($filters['subject_or_causer'])) {
            $reference = $filters['subject_or_causer'];
            $query->where(fn (Builder $query) => $query
                ->where(fn (Builder $subject) => $subject->where('subject_type', $reference->type)->where('subject_id', (string) $reference->id))
                ->orWhere(fn (Builder $causer) => $causer->where('causer_type', $reference->type)->where('causer_id', (string) $reference->id)));
        }

        return $query;
    }

    /** Return an authorized fact or null without disclosing whether a hidden identity exists. */
    public function find(string $id, Authenticatable|SystemActor $actor, ?string $store = null): ?ActivityLog
    {
        $this->access->authorize($actor, 'read');
        $targetStores = $store !== null ? [$this->stores->get($store)->name] : $this->stores->names();
        if (! Str::isUuid($id)) {
            return null;
        }

        foreach ($targetStores as $candidateStore) {
            $query = $this->stores->query($candidateStore)->whereKey($id);
            $this->policies->visible($query, $actor, $this->access);
            $fact = $query->first();
            if ($fact !== null) {
                $this->relations->load(new EloquentCollection([$fact]));

                return $fact;
            }
        }

        return null;
    }

    /** Opaque keyset pagination preserving the stored timestamp precision and visibility predicates.
     * @param  array<string,mixed>  $filters
     * @return array{items:EloquentCollection<int,ActivityLog>,next_cursor:?string}
     */
    public function cursor(array $filters, Authenticatable|SystemActor $actor, ?string $cursor = null): array
    {
        if (array_key_exists('page', $filters)) {
            throw new InvalidArgumentException('Cursor reads do not accept page offsets.');
        }
        $filters = $this->filters($filters);
        $this->access->authorize($actor, 'read');
        $targetStores = $this->targetStores($filters);
        $position = $cursor !== null ? $this->decodeCursor($cursor) : null;

        if (count($targetStores) === 1) {
            $query = $this->indexQueryForStore($targetStores[0], $filters, $actor);
            if ($position !== null) {
                $this->applyCursorConstraint($query, $position, $targetStores[0]);
            }
            $items = $query->limit($filters['per_page'] + 1)->get();
            $hasMore = $items->count() > $filters['per_page'];
            if ($hasMore) {
                $items->pop();
            }
            $last = $items->last();
            $next = $hasMore && $last !== null ? $this->encodeCursor($last, null) : null;
            $this->relations->load($items);

            return ['items' => $items, 'next_cursor' => $next];
        }

        $branchLimit = $filters['per_page'] + 1;
        $candidates = [];
        foreach ($targetStores as $store) {
            $query = $this->indexQueryForStore($store, $filters, $actor);
            if ($position !== null) {
                $this->applyCursorConstraint($query, $position, $store);
            }
            foreach ($query->limit($branchLimit)->get() as $item) {
                $candidates[] = ['store' => $store, 'item' => $item];
            }
        }

        usort($candidates, fn (array $left, array $right): int => $this->compareNewestFirst($left['item'], $left['store'], $right['item'], $right['store']));
        $hasMore = count($candidates) > $filters['per_page'];
        $sliced = array_slice($candidates, 0, $filters['per_page']);
        $items = new EloquentCollection(array_map(
            static fn (array $entry): ActivityLog => $entry['item'],
            $sliced,
        ));
        $lastEntry = $sliced !== [] ? $sliced[array_key_last($sliced)] : null;
        $next = $hasMore && $lastEntry !== null ? $this->encodeCursor($lastEntry['item'], $lastEntry['store']) : null;
        $this->relations->load($items);

        return ['items' => $items, 'next_cursor' => $next];
    }

    /**
     * Read at most 1000 visible records, scanning at most 5000 base facts in 100-row batches.
     *
     * @template TModel of Model
     *
     * @param  list<ActivityTimelineSource<TModel>>  $sources
     * @return Collection<int, Model>
     */
    public function timeline(Model|ActivitySubjectReference $subject, Authenticatable|SystemActor $actor, int $limit = 100, array $sources = [], ?string $store = null): Collection
    {
        if ($limit < 1 || $limit > 1000 || count($sources) > 10) {
            throw new InvalidArgumentException('Activity timelines require 1 to 1000 rows and at most 10 sources.');
        }
        $this->access->authorize($actor, 'timeline', $subject);
        if ($subject instanceof Model) {
            $identifier = $subject->getKey();
            if (! $subject->exists || (! is_string($identifier) && ! is_int($identifier))) {
                throw new InvalidArgumentException('Activity timelines require persisted subjects.');
            }
            $reference = new ActivitySubjectReference($subject->getMorphClass(), $identifier);
        } else {
            $reference = $subject;
        }
        $targetStore = $store !== null
            ? $this->stores->get($store)->name
            : $this->stores->resolveForSubject($subject);
        /** @var Collection<int, Model> $rows */
        $rows = new Collection;
        $suppressed = [];
        foreach ($sources as $source) {
            $records = $this->sourceRecords($source, $subject, $limit);
            if ($records->isNotEmpty()) {
                $suppressed = [...$suppressed, ...$source->supersedes()];
                $rows = $rows->concat($records);
            }
        }
        $cursor = null;
        $base = new EloquentCollection;
        for ($scanned = 0; $scanned < 5000 && $base->count() < $limit; $scanned += 100) {
            $query = $this->stores->query($targetStore)->forSubject($reference->type, $reference->id)->newestFirst();
            $this->policies->visible($query, $actor, $this->access);
            if ($cursor instanceof ActivityLog) {
                $this->afterCursor($query, $cursor);
            }
            $batch = $query->limit(100)->get();
            foreach ($batch as $record) {
                if (! in_array($record->event, $suppressed, true) && $this->timelineFilter->shouldIncludeInSignalTimeline($record)) {
                    $base->push($record);
                    if ($base->count() === $limit) {
                        break;
                    }
                }
            }
            $cursor = $batch->last();
            if ($batch->count() < 100) {
                break;
            }
        }
        $this->relations->load($base);

        $merged = $rows->concat($base);
        $instants = [];
        foreach ($merged as $row) {
            $instants[spl_object_id($row)] = $this->timelineInstant($row);
        }

        return $merged->sort(fn (Model $a, Model $b): int => strcmp($instants[spl_object_id($b)], $instants[spl_object_id($a)])
            ?: $this->compareTimelineIdentity($a, $b))->take($limit)->values();
    }

    /**
     * Return one timeline row's instant as stored UTC text: facts cast from UTC, source records through
     * their own casts or, uncast, in the application timezone. Reading through a clone keeps the cast
     * cache from rewriting the row's raw attributes.
     */
    private function timelineInstant(Model $row): string
    {
        $value = (clone $row)->getAttribute('created_at');

        return $value instanceof DateTimeInterface || is_string($value) ? ActivityInstantCast::format($value) : '';
    }

    /** Match each source's native primary-key SQL order within a stable morph-type order. */
    private function compareTimelineIdentity(Model $left, Model $right): int
    {
        $typeOrder = strcmp($right->getMorphClass(), $left->getMorphClass());
        if ($typeOrder !== 0) {
            return $typeOrder;
        }
        $leftKey = $this->identifier($left->getKey());
        $rightKey = $this->identifier($right->getKey());

        return $left->getKeyType() === 'int' && $right->getKeyType() === 'int'
            ? $rightKey <=> $leftKey
            : strcmp((string) $rightKey, (string) $leftKey);
    }

    /**
     * @template TModel of Model
     *
     * @param  ActivityTimelineSource<TModel>  $source
     * @return EloquentCollection<int, Model>
     */
    private function sourceRecords(ActivityTimelineSource $source, Model|ActivitySubjectReference $subject, int $limit): EloquentCollection
    {
        $query = $source->query($subject);
        $model = $query->getModel();
        $createdAt = $model->qualifyColumn('created_at');
        $query->reorder();
        // PostgreSQL sorts nulls first when descending; keep undated records behind recent ones as SQLite does.
        if ($model->getConnection()->getDriverName() === 'pgsql') {
            $sql = $query->getQuery()->getGrammar()->wrap($createdAt).' DESC NULLS LAST';
            $this->assertSafeNullsLastSql($sql);
            $query->orderByRaw($sql);
        } else {
            $query->orderByDesc($createdAt);
        }

        return $query->orderByDesc($model->getQualifiedKeyName())->limit($limit)->get();
    }

    /**
     * Accept only a grammar-wrapped column followed by the fixed ordering. Each segment is a
     * double-quoted identifier with embedded quotes doubled, so names such as "audit-events" pass
     * while nothing can escape the identifier.
     *
     * @phpstan-assert literal-string $sql
     */
    private function assertSafeNullsLastSql(string $sql): void
    {
        if (preg_match('/^"(?:[^"]|"")+"(?:\."(?:[^"]|"")+")* DESC NULLS LAST$/D', $sql) !== 1) {
            throw new InvalidArgumentException('Activity source ordering produced unsafe SQL.');
        }
    }

    /** Apply a deterministic cursor without skipping legacy rows with null timestamps. */
    private function afterCursor(ActivityLogBuilder $query, ActivityLog $cursor): void
    {
        $date = $cursor->getRawOriginal('created_at');
        if ($date === null) {
            $query->whereNull('created_at')->where('id', '<', $cursor->getKey());
        } else {
            $query->where(fn (Builder $query) => $query->where('created_at', '<', $date)
                ->orWhere(fn (Builder $same) => $same->where('created_at', $date)->where('id', '<', $cursor->getKey()))
                ->orWhereNull('created_at'));
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{store?:string|null,search?:string|null,event?:string|null,events:list<string>,causer_id?:string|int|null,subject_type?:string|null,subject_id?:string|int|null,subjects?:list<ActivitySubjectReference>,subject_or_causer?:ActivitySubjectReference,created_at_from?:CarbonImmutable|null,created_at_to?:CarbonImmutable|null,per_page:int,page:int}
     */
    private function filters(array $filters): array
    {
        if (array_diff(array_keys($filters), ['store', 'search', 'event', 'events', 'causer_id', 'subject_type', 'subject_id', 'subjects', 'subject_or_causer', 'created_at_from', 'created_at_to', 'per_page', 'page']) !== []) {
            throw new InvalidArgumentException('Unknown Activity filters.');
        }
        $store = $this->optionalText($filters['store'] ?? null);
        if ($store !== null) {
            $store = $this->stores->get($store)->name;
        }
        $events = $filters['events'] ?? [];
        if (! is_array($events) || ! array_is_list($events) || count($events) > 100) {
            throw new InvalidArgumentException('Activity events must be a bounded list.');
        }
        $validatedEvents = [];
        foreach ($events as $event) {
            $validated = $this->optionalText($event);
            if ($validated === null || trim($validated) === '') {
                throw new InvalidArgumentException('Activity event filters must be non-blank strings.');
            }
            $validatedEvents[] = $validated;
        }
        $from = $this->date($filters['created_at_from'] ?? null);
        $to = $this->date($filters['created_at_to'] ?? null);
        if ($from !== null && $to !== null && $from->gt($to)) {
            throw new InvalidArgumentException('Activity date range is reversed.');
        }
        $result = [
            'store' => $store,
            'search' => $this->optionalText($filters['search'] ?? null),
            'event' => $this->optionalText($filters['event'] ?? null),
            'events' => $validatedEvents,
            'subject_type' => $this->optionalText($filters['subject_type'] ?? null),
            'subject_id' => $this->identifier($filters['subject_id'] ?? null),
            'causer_id' => $this->identifier($filters['causer_id'] ?? null),
            'created_at_from' => $from, 'created_at_to' => $to,
            'per_page' => $perPage = $this->positiveInteger($filters['per_page'] ?? 20, 100),
            'page' => $this->positiveInteger($filters['page'] ?? 1, intdiv(PHP_INT_MAX, $perPage)),
        ];
        if (isset($filters['subjects'])) {
            $subjects = $filters['subjects'];
            if (! is_array($subjects) || ! array_is_list($subjects) || count($subjects) > 100) {
                throw new InvalidArgumentException('Activity subjects must be a bounded list of references.');
            }
            $references = [];
            foreach ($subjects as $subject) {
                if (! $subject instanceof ActivitySubjectReference) {
                    throw new InvalidArgumentException('Activity subjects require immutable references.');
                }
                $references[] = $subject;
            }
            $result['subjects'] = $references;
        }
        if (isset($filters['subject_or_causer'])) {
            $reference = $filters['subject_or_causer'];
            if (! $reference instanceof ActivitySubjectReference) {
                throw new InvalidArgumentException('Activity subject_or_causer requires an immutable reference.');
            }
            $result['subject_or_causer'] = $reference;
        }

        return $result;
    }

    private function optionalText(mixed $value): ?string
    {
        if ($value !== null && ! is_string($value)) {
            throw new InvalidArgumentException('Activity text filters require strings.');
        }

        return $value === null ? null : $this->storableText($value);
    }

    private function identifier(mixed $value): string|int|null
    {
        if ($value !== null && ! is_string($value) && ! is_int($value)) {
            throw new InvalidArgumentException('Activity identifiers must be scalar strings or integers.');
        }

        return is_string($value) ? $this->storableText($value) : $value;
    }

    /** Reject filter text no stored value can equal: PostgreSQL truncates it at a NUL byte and refuses invalid UTF-8. */
    private function storableText(string $value): string
    {
        if (! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
            throw new InvalidArgumentException('Activity filters require valid UTF-8 text without NUL bytes.');
        }

        return $value;
    }

    private function positiveInteger(mixed $value, int $maximum): int
    {
        if (! is_int($value) || $value < 1 || $value > $maximum) {
            throw new InvalidArgumentException('Activity pagination values are outside their bounds.');
        }

        return $value;
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }
        if ((! is_string($value) && ! $value instanceof DateTimeInterface) || (is_string($value) && trim($value) === '')) {
            throw new InvalidArgumentException('Activity dates require nonblank strings or DateTimeInterface.');
        }
        try {
            return CarbonImmutable::parse($value);
        } catch (\Throwable $exception) {
            throw new InvalidArgumentException('Invalid Activity date.', previous: $exception);
        }
    }

    /**
     * Retrieve recently active historical causers, including soft-deleted models when supported.
     *
     * @return EloquentCollection<int, Model>
     */
    public function causers(Authenticatable|SystemActor $actor, ?string $search = null, int $limit = 10, ?string $store = null): EloquentCollection
    {
        $this->access->authorize($actor, 'causers');
        $targetStores = $store !== null ? [$this->stores->get($store)->name] : $this->stores->names();
        $resolvedLimit = min(50, max(1, $limit));
        $term = trim(ActivitySearch::validate((string) $search));

        $userClass = $this->resolveCauserModelClass();
        if ($userClass === null) {
            return new EloquentCollection;
        }

        /** @var Model $user */
        $user = new $userClass;

        $userTable = $user->getTable();
        $userKey = $user->getKeyName();
        $schema = $user->getConnection()->getSchemaBuilder();

        if (! $schema->hasTable($userTable) || ! $schema->hasColumn($userTable, $userKey)) {
            return new EloquentCollection;
        }

        $searchAttributes = $this->searchAttributes($schema->getColumns($userTable));
        $searchAttributes = array_values(array_intersect($searchAttributes, ActivityRelationLoader::causerColumns($user)));
        $searchKey = $this->searchableKeyValue($user, $term);

        if ($term !== '' && $searchAttributes === [] && $searchKey === null) {
            return new EloquentCollection;
        }

        $configuredScanLimit = config('nvl-activity.causer_suggestions.scan_limit', 5000);
        $scanLimit = min(50000, max(
            $resolvedLimit,
            is_int($configuredScanLimit) ? $configuredScanLimit : 5000,
        ));

        // Read the newest attributed facts the actor may see through the timestamp index instead of aggregating the whole log.
        if (count($targetStores) === 1) {
            $causerFacts = $this->stores->query($targetStores[0])
                ->where('causer_type', $user->getMorphClass())
                ->whereNotNull('causer_id');
            $this->policies->visible($causerFacts, $actor, $this->access);
            $latestCausers = $causerFacts
                ->newestFirst()
                ->limit($scanLimit)
                ->get(['causer_id'])
                ->unique('causer_id')
                ->values();
        } else {
            $entries = [];
            foreach ($targetStores as $candidateStore) {
                $causerFacts = $this->stores->query($candidateStore)
                    ->where('causer_type', $user->getMorphClass())
                    ->whereNotNull('causer_id');
                $this->policies->visible($causerFacts, $actor, $this->access);
                foreach ($causerFacts->newestFirst()->limit($scanLimit)->get(['id', 'causer_id', 'created_at']) as $fact) {
                    $entries[] = ['store' => $candidateStore, 'item' => $fact];
                }
            }
            usort($entries, fn (array $left, array $right): int => $this->compareNewestFirst($left['item'], $left['store'], $right['item'], $right['store']));
            $latestCausers = collect(array_slice($entries, 0, $scanLimit))
                ->map(static fn (array $entry): ActivityLog => $entry['item'])
                ->unique('causer_id')
                ->values();
        }

        if ($latestCausers->isEmpty()) {
            return new EloquentCollection;
        }

        $normalizedCauserIds = $this->modelKeyIdentifierValidator->normalizedIdentifiers(
            $user,
            array_values($latestCausers->pluck('causer_id')->all()),
        );

        /** @var array<int|string, int> $recencyByCauser Position in the newest-first scan; lower is more recent. */
        $recencyByCauser = [];
        /** @var array<int|string, int|string> $validCauserIdsByKey */
        $validCauserIdsByKey = [];

        foreach ($normalizedCauserIds as $index => $causerId) {
            if (array_key_exists((string) $causerId, $recencyByCauser)) {
                continue;
            }

            $recencyByCauser[(string) $causerId] = $index;
            $validCauserIdsByKey[(string) $causerId] = $causerId;
        }

        $validCauserIds = array_values($validCauserIdsByKey);

        if ($validCauserIds === []) {
            return new EloquentCollection;
        }

        $usersQuery = $user->newQuery()->select(ActivityRelationLoader::causerColumns($user));

        if (in_array(SoftDeletes::class, class_uses_recursive($userClass), true)) {
            $usersQuery->withoutGlobalScope(SoftDeletingScope::class);
        }

        $users = $usersQuery
            ->whereKey($validCauserIds)
            ->when($term !== '', function (Builder $query) use ($searchAttributes, $searchKey, $term, $userKey, $userTable): void {
                $query->where(function (Builder $searchQuery) use ($searchAttributes, $searchKey, $term, $userKey, $userTable): void {
                    foreach ($searchAttributes as $attribute) {
                        ActivitySearch::contains($searchQuery, "{$userTable}.{$attribute}", $term, or: true);
                    }

                    if ($searchKey !== null) {
                        $searchQuery->getQuery()->orWhere("{$userTable}.{$userKey}", $searchKey);
                    }
                });
            })
            ->get()
            ->sortBy(
                static function (Model $causer) use ($recencyByCauser): int {
                    $key = $causer->getKey();

                    return is_string($key) || is_int($key) ? ($recencyByCauser[(string) $key] ?? PHP_INT_MAX) : PHP_INT_MAX;
                },
            )
            ->take($resolvedLimit)
            ->values();

        return $users;
    }

    /**
     * Resolve the explicitly configured causer model or the application's
     * Eloquent auth provider model without assuming a host namespace.
     *
     * @return class-string<Model>|null
     */
    private function resolveCauserModelClass(): ?string
    {
        $configuredModel = config('nvl-activity.causer_suggestions.model');

        if ($configuredModel === null || $configuredModel === '') {
            $configuredModel = config('auth.providers.users.model');
        }

        if (
            ! is_string($configuredModel)
            || ! class_exists($configuredModel)
            || ! is_subclass_of($configuredModel, Model::class)
        ) {
            return null;
        }

        $modelClass = new ReflectionClass($configuredModel);
        $constructor = $modelClass->getConstructor();

        if (! $modelClass->isInstantiable()
            || ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0)) {
            return null;
        }

        /** @var class-string<Model> $configuredModel */
        return $configuredModel;
    }

    /**
     * Resolve safe model attributes used by the causer search query.
     *
     * @param  list<array{name: string, type_name: string}>  $columns
     * @return list<string>
     */
    private function searchAttributes(array $columns): array
    {
        $configuredAttributes = config('nvl-activity.causer_suggestions.search_attributes', ['name', 'email']);

        if (! is_array($configuredAttributes)) {
            return [];
        }

        $availableColumns = collect($columns)->keyBy('name');

        $searchAttributes = [];

        foreach ($configuredAttributes as $attribute) {
            if (! is_string($attribute)) {
                continue;
            }

            $column = $availableColumns->get($attribute);

            if (! is_array($column)
                || ! in_array(strtolower($column['type_name']), [
                    'char',
                    'character',
                    'character varying',
                    'citext',
                    'longtext',
                    'mediumtext',
                    'nchar',
                    'nvarchar',
                    'string',
                    'text',
                    'tinytext',
                    'varchar',
                ], true)) {
                continue;
            }

            $searchAttributes[] = $attribute;
        }

        return $searchAttributes;
    }

    /**
     * Normalize an exact primary-key search without asking strict databases
     * to compare an integer key column to arbitrary text.
     */
    private function searchableKeyValue(Model $model, string $term): int|string|null
    {
        return $this->modelKeyIdentifierValidator->normalizeIdentifier($model, $term);
    }

    /**
     * Resolve the minimal set of registered stores needed to satisfy the supplied filters.
     *
     * @param  array{store?:string|null,search?:string|null,event?:string|null,events:list<string>,causer_id?:string|int|null,subject_type?:string|null,subject_id?:string|int|null,subjects?:list<ActivitySubjectReference>,subject_or_causer?:ActivitySubjectReference,created_at_from?:CarbonImmutable|null,created_at_to?:CarbonImmutable|null,per_page:int,page:int}  $filters
     * @return list<string>
     */
    private function targetStores(array $filters): array
    {
        if (($filters['store'] ?? null) !== null) {
            return [$filters['store']];
        }

        if (! $this->stores->isMultiStore()) {
            return [ActivityStoreRegistry::DEFAULT_STORE];
        }

        if (isset($filters['subject_or_causer'])) {
            return $this->stores->names();
        }

        if (($filters['subject_type'] ?? null) !== null) {
            return $this->stores->resolveForSubjectTypes([$filters['subject_type']]);
        }

        if (isset($filters['subjects'])) {
            if ($filters['subjects'] === []) {
                return [ActivityStoreRegistry::DEFAULT_STORE];
            }

            $types = array_values(array_unique(array_map(
                static fn (ActivitySubjectReference $reference): string => $reference->type,
                $filters['subjects'],
            )));

            return $this->stores->resolveForSubjectTypes($types);
        }

        return $this->stores->names();
    }

    /**
     * Decode and validate an opaque keyset pagination cursor.
     *
     * @return array{created_at: ?string, id: string, store: ?string}
     */
    private function decodeCursor(string $cursor): array
    {
        if (strlen($cursor) > 2048) {
            throw new InvalidArgumentException('Invalid Activity cursor.');
        }
        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
        try {
            $position = $decoded === false ? null : json_decode($decoded, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidArgumentException('Invalid Activity cursor.');
        }

        if (! is_array($position)) {
            throw new InvalidArgumentException('Invalid Activity cursor.');
        }

        $keys = array_keys($position);
        $validKeys = $keys === ['created_at', 'id'] || $keys === ['created_at', 'id', 'store'];
        $store = $position['store'] ?? null;

        if (! $validKeys
            || ! is_string($position['id'])
            || ! Str::isUuid($position['id'])
            || ($position['created_at'] !== null && (! is_string($position['created_at']) || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?$/D', $position['created_at']) !== 1))
            || ($store !== null && (! is_string($store) || ! $this->stores->has($store)))) {
            throw new InvalidArgumentException('Invalid Activity cursor.');
        }

        return [
            'created_at' => $position['created_at'],
            'id' => $position['id'],
            'store' => $store,
        ];
    }

    /** Encode an opaque keyset cursor preserving raw timestamp precision and optional store tie-breaker. */
    private function encodeCursor(ActivityLog $last, ?string $store): string
    {
        $payload = [
            'created_at' => $last->getRawOriginal('created_at'),
            'id' => $last->id,
        ];
        if ($store !== null) {
            $payload['store'] = $store;
        }

        return rtrim(strtr(base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /**
     * Apply the keyset cursor predicate to one store's query branch.
     *
     * @param  array{created_at: ?string, id: string, store: ?string}  $position
     */
    private function applyCursorConstraint(ActivityLogBuilder $query, array $position, string $store): void
    {
        $allowEqualId = $position['store'] !== null && strcmp($store, $position['store']) < 0;

        $query->where(function (Builder $query) use ($position, $allowEqualId): void {
            if ($position['created_at'] === null) {
                $query->whereNull('created_at')->where(function (Builder $idQuery) use ($position, $allowEqualId): void {
                    $idQuery->where('id', '<', $position['id']);
                    if ($allowEqualId) {
                        $idQuery->orWhere('id', $position['id']);
                    }
                });
            } else {
                $query->where('created_at', '<', $position['created_at'])
                    ->orWhere(function (Builder $equal) use ($position, $allowEqualId): void {
                        $equal->where('created_at', $position['created_at'])
                            ->where(function (Builder $idQuery) use ($position, $allowEqualId): void {
                                $idQuery->where('id', '<', $position['id']);
                                if ($allowEqualId) {
                                    $idQuery->orWhere('id', $position['id']);
                                }
                            });
                    })
                    ->orWhereNull('created_at');
            }
        });
    }

    /** Compare two activity rows newest-first (created_at DESC NULLS LAST, id DESC, store DESC). */
    private function compareNewestFirst(ActivityLog $left, string $leftStore, ActivityLog $right, string $rightStore): int
    {
        $leftDate = $left->getRawOriginal('created_at');
        $rightDate = $right->getRawOriginal('created_at');
        $leftString = is_string($leftDate) ? $leftDate : null;
        $rightString = is_string($rightDate) ? $rightDate : null;

        if ($leftString !== $rightString) {
            if ($leftString === null) {
                return 1;
            }
            if ($rightString === null) {
                return -1;
            }

            return strcmp($rightString, $leftString);
        }

        $idComparison = strcmp((string) $right->id, (string) $left->id);
        if ($idComparison !== 0) {
            return $idComparison;
        }

        return strcmp($rightStore, $leftStore);
    }
}
