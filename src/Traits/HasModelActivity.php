<?php

declare(strict_types=1);

namespace Nvl\Activity\Traits;

use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use InvalidArgumentException;
use Nvl\Activity\Models\ActivityLog;
use Nvl\Activity\Services\ActivityAccess;
use Nvl\Activity\Services\ActivityCaptureContext;
use Nvl\Activity\Services\ActivityModelRegistry;
use Nvl\Activity\Services\ActivityPolicyRegistry;
use Nvl\Activity\Services\ActivityRecorder;
use Nvl\Activity\Services\ActivityStoreRegistry;
use Nvl\Activity\Support\ActivityCauserReference;
use Nvl\Activity\Support\ActivityMetadata;
use Nvl\Activity\Support\ActivityRecordEnvelope;
use Nvl\Activity\Support\ActivitySubjectMorphMany;
use Nvl\Activity\Support\ActivitySubjectReference;
use Nvl\Activity\Support\ModelActivityMappingResolver;
use Nvl\Support\Enums\SystemActor;

/**
 * Optional explicit-field CRUD capture through native complete operations.
 *
 * @mixin Model
 *
 * @api
 *
 * @nvl-consumer-relation activitiesAsSubject
 */
trait HasModelActivity
{
    /** @var array<string,array{attributes:array<string,mixed>,old:array<string,mixed>,deletedActor:?ActivityCauserReference,logName:string}> */
    private array $nativeActivityChanges = [];

    protected static function bootHasModelActivity(): void
    {
        try {
            self::assertSingleActivityEngine(static::class);
        } catch (\LogicException $exception) {
            // Let the next instantiation boot again and report this error, not "while it is being booted".
            unset(static::$booting[static::class]);

            throw $exception;
        }
        static::deleting(static function (Model $subject): void {
            $mapping = ModelActivityMappingResolver::forModel($subject);
            $options = $mapping?->captureOptions();
            if ($options !== null && in_array('deleted', $options->events, true)) {
                app(ActivityRecorder::class)->captureDeletingSubject($subject);
            }
        });
        foreach (['created' => 'creating', 'updated' => 'updating', 'deleted' => 'deleting', 'restored' => 'restoring'] as $event => $before) {
            static::registerModelEvent($before, static function (self $model) use ($event): void {
                unset($model->nativeActivityChanges[$event]);
                $mapping = ModelActivityMappingResolver::forModel($model);
                $options = $mapping?->captureOptions();
                if ($options === null || ! in_array($event, $options->events, true)) {
                    return;
                }
                self::assertSingleActivityEngine($model::class);
                if ($event === 'updated' && self::isActivityRestoration($model)) {
                    return;
                }
                $values = $model->nativeActivityValues($options->fields);
                $original = (clone $model)->setRawAttributes($model->getRawOriginal());
                $old = $original->nativeActivityValues($options->fields);
                if ($event === 'updated' && $options->onlyDirty) {
                    $values = array_filter($values, static fn (mixed $value, string $field): bool => ! array_key_exists($field, $old)
                        || ($old[$field] !== $value && ! $model->originalIsEquivalent(explode('.', $field, 2)[0])), ARRAY_FILTER_USE_BOTH);
                    $old = array_intersect_key($old, $values);
                }
                if ($event === 'created' || $event === 'restored') {
                    $old = [];
                } elseif ($event === 'deleted') {
                    $old = $values;
                    $values = [];
                }
                if ($options->suppressEmpty && $values === [] && $old === []) {
                    return;
                }
                $actor = app(ActivityCaptureContext::class)->actor();
                app(ActivityAccess::class)->authorize($actor, 'record', $model);
                app(ActivityStoreRegistry::class)->resolveForModel($model);
                app(ActivityPolicyRegistry::class)->get($event)->prepare($model->getMorphClass(), $actor instanceof Model ? $actor->getMorphClass() : null, $actor instanceof SystemActor, $values, $old, []);
                $model->nativeActivityChanges[$event] = [
                    'attributes' => $values, 'old' => $old,
                    'deletedActor' => $event === 'deleted' ? self::actorDeletingItself($actor, $model) : null,
                    'logName' => $options->logName ?? $mapping->logName(),
                ];
            });
            static::registerModelEvent($event, static function (self $model) use ($event): void {
                $changes = $model->nativeActivityChanges[$event] ?? null;
                unset($model->nativeActivityChanges[$event]);
                if ($changes === null) {
                    return;
                }
                $deletedActor = $changes['deletedActor'];
                if ($deletedActor !== null) {
                    app(ActivityRecorder::class)->consumeDeletingSubject($model);
                    $store = app(ActivityStoreRegistry::class)->resolveForModel($model);
                    app(ActivityRecorder::class)->recordEnvelope(new ActivityRecordEnvelope(
                        id: ActivityModelRegistry::newInstance()->newUniqueId(),
                        subject: new ActivitySubjectReference($deletedActor->type, $deletedActor->id), causer: $deletedActor,
                        event: $event, logName: trim($changes['logName']) ?: 'default', occurredAt: CarbonImmutable::now(),
                        attributes: $changes['attributes'], old: $changes['old'],
                        store: $store === ActivityStoreRegistry::DEFAULT_STORE ? null : $store,
                    ));

                    return;
                }
                app(ActivityRecorder::class)->record([
                    'subject' => $event === 'created' ? (clone $model)->syncOriginal() : $model, 'event' => $event, 'log_name' => $changes['logName'],
                    'attributes' => $changes['attributes'], 'old' => $changes['old'], 'resolve_changes' => false,
                ], app(ActivityCaptureContext::class)->actor());
            });
        }
    }

    /**
     * Reject a model that also uses Spatie capture, so both engines never record the same change.
     *
     * @param  class-string  $class
     */
    private static function assertSingleActivityEngine(string $class): void
    {
        $traits = class_uses_recursive($class);
        if (isset($traits['Spatie\\Activitylog\\Models\\Concerns\\LogsActivity']) || isset($traits['Spatie\\Activitylog\\Traits\\LogsActivity'])) {
            throw new \LogicException('Remove the Spatie logging trait before enabling native capture on this model.');
        }
    }

    /**
     * Identify an admitted actor that is the record being deleted: its row is gone or trashed
     * once the fact is written, so the fact is delivered as an already-authorized envelope.
     */
    private static function actorDeletingItself(Authenticatable|SystemActor $actor, Model $model): ?ActivityCauserReference
    {
        if (! $actor instanceof Model || $actor::class !== $model::class || ! $actor->is($model)) {
            return null;
        }
        $identifier = $actor->getKey();
        if (! is_string($identifier) && ! is_int($identifier)) {
            throw new InvalidArgumentException('Activity causers require scalar identities.');
        }

        return new ActivityCauserReference($actor->getMorphClass(), $identifier);
    }

    /** @param list<string> $fields
     * @return array<string,mixed>
     */
    private function nativeActivityValues(array $fields): array
    {
        $values = [];
        foreach ($fields as $field) {
            if (! array_key_exists(explode('.', $field, 2)[0], $this->getAttributes())) {
                continue;
            }
            $values[$field] = self::nativeActivityValue(data_get($this, $field));
        }

        return ActivityMetadata::record($values, 'captured changes');
    }

    private static function isActivityRestoration(Model $model): bool
    {
        if (! method_exists($model, 'getDeletedAtColumn')) {
            return false;
        }
        $column = $model->getDeletedAtColumn();

        return is_string($column) && $model->isDirty($column) && $model->getOriginal($column) !== null && $model->getAttribute($column) === null;
    }

    private static function nativeActivityValue(mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d\TH:i:s.uP');
        }
        if ($value instanceof Arrayable) {
            $value = $value->toArray();
        }

        return is_array($value) ? array_map(self::nativeActivityValue(...), $value) : $value;
    }

    /**
     * Declare the registered activity store that persists facts for this model.
     */
    public static function activityLogStore(): string
    {
        return ActivityStoreRegistry::DEFAULT_STORE;
    }

    /** @return MorphMany<ActivityLog,$this> @internal */
    public function activitiesAsSubject(): MorphMany
    {
        $related = ActivityStoreRegistry::instance()->newInstance(static::activityLogStore());

        return new ActivitySubjectMorphMany($related->newQuery(), $this, $related->qualifyColumn('subject_type'), $related->qualifyColumn('subject_id'), $this->getKeyName());
    }
}
