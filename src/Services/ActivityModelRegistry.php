<?php

declare(strict_types=1);

namespace Nvl\Activity\Services;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;
use Nvl\Activity\Builders\ActivityLogBuilder;
use Nvl\Activity\Models\ActivityLog;
use Nvl\Support\Models\ConfiguredModelResolver;
use Nvl\Support\OwnerRegistry;
use ReflectionMethod;

/** Resolves the deployment's Activity root without changing its persisted identity.
 * @api
 */
final class ActivityModelRegistry
{
    /** @var class-string<ActivityLog>|null */
    private ?string $definition = null;

    private bool $validated = false;

    public function __construct(
        private readonly Repository $configuration,
        private readonly OwnerRegistry $identities,
    ) {}

    /** Freeze the selected class before package queries run.
     * @internal
     *
     * @return class-string<ActivityLog>
     */
    public function prepare(): string
    {
        if ($this->definition !== null) {
            return $this->definition;
        }
        $configured = $this->configuration->get('nvl-activity.models.activity_log', ActivityLog::class);
        if (! is_string($configured)) {
            throw new InvalidArgumentException('ActivityLog model configuration must name a concrete ActivityLog subclass.');
        }
        $class = (new ConfiguredModelResolver)->resolve($configured, ActivityLog::class);
        $this->identities->registerReplacement('activity.events', ActivityLog::class, $class);

        return $this->definition = $class;
    }

    /** @return class-string<ActivityLog> */
    public function activityLogClass(): string
    {
        $class = $this->prepare();
        if (! $this->validated) {
            $model = new $class;
            $base = new ActivityLog;
            foreach ($base->getCasts() as $attribute => $cast) {
                if (($model->getCasts()[$attribute] ?? null) !== $cast) {
                    throw new InvalidArgumentException('Configured models must retain required package casts.');
                }
            }
            foreach (['save', 'delete', 'increment', 'decrement', 'incrementQuietly', 'decrementQuietly', 'incrementOrDecrement', 'incrementEach', 'decrementEach', 'incrementEachQuietly', 'decrementEachQuietly', 'incrementOrDecrementEach', 'newQueryForRestoration', 'newQuery', 'newModelQuery', 'registerGlobalScopes', 'newEloquentBuilder', 'newInstance', 'newFromBuilder', 'getConnection'] as $method) {
                if ((new ReflectionMethod($model, $method))->getDeclaringClass()->getName()
                    !== (new ReflectionMethod($base, $method))->getDeclaringClass()->getName()) {
                    throw new InvalidArgumentException('Configured models must retain canonical query and persistence hooks.');
                }
            }
            if ($model->getKeyName() !== $base->getKeyName() || $model->getKeyType() !== 'string' || $model->getIncrementing()) {
                throw new InvalidArgumentException('Configured models must retain native UUID identity.');
            }
            if ($model->getTable() !== $base->getTable() || $model->getConnection() !== $base->getConnection()) {
                throw new InvalidArgumentException('Activity replacement storage must use the package-configured table and connection.');
            }
            $this->validated = true;
        }

        return $class;
    }

    /** @internal
     * @return class-string<ActivityLog>
     */
    public static function modelClass(): string
    {
        return Container::getInstance()->make(self::class)->activityLogClass();
    }

    /** Construct the configured native model.
     * @internal
     */
    public static function newInstance(): ActivityLog
    {
        $class = self::modelClass();

        return new $class;
    }

    /** @internal */
    public static function query(): ActivityLogBuilder
    {
        return self::newInstance()->newQuery();
    }
}
