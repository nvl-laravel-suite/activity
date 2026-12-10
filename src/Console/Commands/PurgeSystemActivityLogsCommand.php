<?php

declare(strict_types=1);

namespace Nvl\Activity\Console\Commands;

use Illuminate\Console\Command;
use InvalidArgumentException;
use Nvl\Activity\Exceptions\ActivityException;
use Nvl\Activity\Services\ActivityPurgeDispatcher;
use Nvl\Activity\Support\ActivityPurgeCriteria;
use Nvl\Support\Enums\SystemActor;

/**
 * Convenience command to purge only system-generated activity logs.
 */
final class PurgeSystemActivityLogsCommand extends Command
{
    public function __construct(private readonly ActivityPurgeDispatcher $purges)
    {
        parent::__construct();
    }

    /**
     * @var string Console command signature
     */
    protected $signature = 'nvl:activity:purge-system
        {--days= : Delete system logs older than this many days}
        {--before= : Delete logs created before this absolute date/time}
        {--after= : Only delete logs created on or after this absolute date/time}
        {--event=* : Restrict purge to one or more event names}
        {--log-name=* : Restrict purge to one or more log names}
        {--subject-type=* : Restrict purge to one or more subject class names}
        {--subject-id=* : Restrict purge to one or more subject identifiers}
        {--causer-type=* : Restrict purge to one or more causer class names}
        {--causer-id=* : Restrict purge to one or more causer identifiers}
        {--store= : Restrict purge to a single registered activity store}
        {--include-important : Explicitly include protected important evidence}
        {--dry-run : Report count without deleting}';

    /**
     * @var string Console command description
     */
    protected $description = 'Purge system-generated activity logs (no causer) older than a given number of days';

    /**
     * Execute the console command.
     *
     * @return int Exit code
     */
    public function handle(): int
    {
        try {
            $criteria = ActivityPurgeCriteria::fromConsoleOptions(
                $this->options(),
                forceSystemOnly: true,
                defaultDays: $this->configuredDefaultDays(),
            );

            $this->writeCriteriaSummary($criteria);

            if ((bool) $this->option('dry-run')) {
                $count = $this->purges->count($criteria, SystemActor::Background);
                $this->info((string) trans(
                    'nvl-activity::activity/general.console.purge.system_dry_run',
                    ['count' => $count],
                ));

                return self::SUCCESS;
            }

            $this->purges->dispatch($criteria, SystemActor::Background);
        } catch (ActivityException|InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info((string) trans('nvl-activity::activity/general.console.purge.system_dispatched'));

        return self::SUCCESS;
    }

    /**
     * Render a concise summary of the active purge criteria.
     */
    private function writeCriteriaSummary(ActivityPurgeCriteria $criteria): void
    {
        foreach ($criteria->summaryParts() as $part) {
            $this->line($part);
        }
    }

    /**
     * Resolve the configured system-log retention window.
     */
    private function configuredDefaultDays(): int
    {
        $days = config('nvl-activity.retention.system_logs_days', 90);

        return is_int($days) && $days > 0 ? $days : 90;
    }
}
