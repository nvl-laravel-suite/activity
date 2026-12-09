<?php

declare(strict_types=1);

namespace Nvl\Activity\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Nvl\Activity\Events\ActivityLogPurgeQueued;
use Nvl\Activity\Jobs\PurgeActivityLogsJob;
use Nvl\Activity\Support\ActivityPurgeCriteria;
use Nvl\Support\Enums\SystemActor;
use Nvl\Support\Events\ConnectionCommitCallbacks;
use Nvl\Support\Events\DomainEventDispatcher;

/**
 * Schedules recoverable retention work.
 *
 * @api
 */
final readonly class ActivityPurgeDispatcher
{
    public function __construct(
        private ActivityAccess $access,
        private DomainEventDispatcher $events,
        private ActivityStoreRegistry $stores,
    ) {}

    /** Dispatch after each target Activity store connection's outer commit; rollback cancels delivery. */
    public function dispatch(ActivityPurgeCriteria $criteria, Authenticatable|SystemActor $actor): int
    {
        $this->access->authorize($actor, 'purge');
        $targetStores = $criteria->store !== null
            ? [$this->stores->get($criteria->store)->name]
            : $this->stores->names();

        foreach ($targetStores as $store) {
            $job = new PurgeActivityLogsJob($criteria->days ?? 0, $criteria->systemOnly, $criteria, store: $store);
            $job->beforeCommit();
            $connection = $this->stores->newInstance($store)->getConnection();
            app(ConnectionCommitCallbacks::class)->afterCommit($connection, static function () use ($job): void {
                dispatch($job);
            });
            $this->events->dispatch(new ActivityLogPurgeQueued($criteria->days ?? 0, $criteria->systemOnly, $criteria->includeImportant), $connection);
        }

        return count($targetStores);
    }

    /** Count entries matching the supplied purge criteria. */
    public function count(ActivityPurgeCriteria $criteria, Authenticatable|SystemActor $actor): int
    {
        $this->access->authorize($actor, 'purge');

        return PurgeActivityLogsJob::countPurgeableForCriteria($criteria);
    }
}
