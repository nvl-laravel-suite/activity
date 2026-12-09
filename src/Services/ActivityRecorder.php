<?php

declare(strict_types=1);

namespace Nvl\Activity\Services;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Nvl\Activity\Enums\ActivityEvent;
use Nvl\Activity\Enums\ActivityImportance;
use Nvl\Activity\Enums\ActivitySource;
use Nvl\Activity\Enums\ActivityVisibility;
use Nvl\Activity\Exceptions\ActivityRecordingException;
use Nvl\Activity\Models\ActivityLog;
use Nvl\Activity\Support\ActivityInstantCast;
use Nvl\Activity\Support\ActivityMetadata;
use Nvl\Activity\Support\ActivityRecordEnvelope;
use Nvl\Activity\Support\ActivitySubjectReference;
use Nvl\Activity\Support\TimelineActivityRules;
use Nvl\Support\Enums\SystemActor;
use WeakMap;

/**
 * Writes canonical activity records with consistent metadata, source, and diffs.
 *
 * Direct calls authorize an explicit principal; immutable envelopes deliver already-authorized facts.
 *
 * @api
 */
final class ActivityRecorder
{
    /** @var WeakMap<Model, true> */
    private readonly WeakMap $deletingSubjects;

    public function __construct(
        private readonly ActivityAccess $access,
        private readonly ActivityPolicyRegistry $policies,
        private readonly ActivityStoreRegistry $stores,
    ) {
        $this->deletingSubjects = new WeakMap;
    }

    /** Track a model entering deletion so automatic capture can record its deleted event.
     * @internal
     */
    public function captureDeletingSubject(Model $subject): void
    {
        $this->deletingSubjects[$subject] = true;
    }

    /** Consume the pre-deletion marker for a subject being recorded on its deleted event.
     * @internal
     */
    public function consumeDeletingSubject(Model $subject): bool
    {
        if (! isset($this->deletingSubjects[$subject])) {
            return false;
        }
        unset($this->deletingSubjects[$subject]);

        return true;
    }

    /** Deliver one immutable activity fact and return the same row on an identical retry. */
    public function recordEnvelope(ActivityRecordEnvelope $envelope): ActivityLog
    {
        $this->policies->get($envelope->event);
        $store = $envelope->store !== null
            ? $this->stores->get($envelope->store)->name
            : $this->stores->resolveForSubject($envelope->subject);
        $existing = $this->stores->query($store)->find($envelope->id);
        if ($existing instanceof ActivityLog) {
            return $this->assertMatchingEnvelope($existing, $envelope);
        }

        $properties = $this->envelopeProperties($envelope);
        $model = $this->stores->newInstance($store);
        $occurredAt = $this->storedOccurrence($envelope);

        try {
            return $model->getConnection()->transaction(fn (): ActivityLog => $this->stores->query($store)->create([
                'id' => $envelope->id,
                'subject_type' => $envelope->subject->type,
                'subject_id' => (string) $envelope->subject->id,
                'causer_type' => $envelope->causer?->type,
                'causer_id' => $envelope->causer === null ? null : (string) $envelope->causer->id,
                'event' => $envelope->event,
                'log_name' => $envelope->logName,
                'description' => $envelope->event,
                'properties' => array_diff_key($properties, ['attributes' => true, 'old' => true]),
                'attribute_changes' => ['attributes' => $properties['attributes'], 'old' => $properties['old']],
                'created_at' => $occurredAt,
                'updated_at' => $occurredAt,
            ]));
        } catch (UniqueConstraintViolationException $exception) {
            $existing = $this->stores->query($store)->find($envelope->id);
            if (! $existing instanceof ActivityLog) {
                throw $exception;
            }

            return $this->assertMatchingEnvelope($existing, $envelope);
        }
    }

    /** Store the occurrence as the UTC instant every fact uses. */
    private function storedOccurrence(ActivityRecordEnvelope $envelope): CarbonImmutable
    {
        return $envelope->occurredAt->utc();
    }

    /**
     * The wall clocks one occurrence may be stored as: UTC, and the application-timezone wall
     * clock written by releases before facts were stored in UTC.
     *
     * @return list<string>
     */
    private function storedOccurrenceForms(ActivityRecordEnvelope $envelope): array
    {
        return [
            ActivityInstantCast::format($envelope->occurredAt),
            $envelope->occurredAt->setTimezone(date_default_timezone_get())->format(ActivityInstantCast::FORMAT),
        ];
    }

    /** @return array<string, mixed> */
    private function envelopeProperties(ActivityRecordEnvelope $envelope): array
    {
        $serialized = json_encode($this->canonicalEnvelopeValue($envelope->toArray()), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);

        [$attributes, $old, $context] = $this->policies->get($envelope->event)->prepare(
            $envelope->subject->type, $envelope->causer?->type, $envelope->causer === null && $envelope->scalarActorId === null,
            $envelope->attributes ?? [], $envelope->old ?? [], $envelope->context,
        );

        return [
            'source' => $envelope->causer !== null || $envelope->scalarActorId !== null
                ? ActivitySource::User->value : ActivitySource::System->value,
            'visibility' => ActivityVisibility::Timeline->value,
            'importance' => ActivityImportance::Normal->value,
            'context' => $context,
            'attributes' => $attributes,
            'old' => $old,
            'actor_id' => $envelope->scalarActorId,
            'occurred_at' => $envelope->occurredAt->format('Y-m-d\TH:i:s.uP'),
            '_envelope_hash' => hash('sha256', $serialized),
        ];
    }

    /** Require an existing ID to represent the exact same immutable event. */
    private function assertMatchingEnvelope(ActivityLog $existing, ActivityRecordEnvelope $envelope): ActivityLog
    {
        $properties = [...($existing->properties?->toArray() ?? []), ...($existing->attribute_changes?->all() ?? [])];
        $expected = $this->envelopeProperties($envelope);
        $actualPayload = array_intersect_key($properties, $expected);

        if ($existing->subject_type !== $envelope->subject->type
            || (string) $existing->subject_id !== (string) $envelope->subject->id
            || $existing->causer_type !== $envelope->causer?->type
            || $existing->causer_id !== ($envelope->causer === null ? null : (string) $envelope->causer->id)
            || $existing->event !== $envelope->event
            || $existing->log_name !== $envelope->logName
            || $existing->description !== $envelope->event
            || ! in_array($existing->created_at?->format('Y-m-d H:i:s.u'), $this->storedOccurrenceForms($envelope), true)
            || count($actualPayload) !== count($expected)
            || json_encode($this->canonicalEnvelopeValue($actualPayload), JSON_THROW_ON_ERROR)
                !== json_encode($this->canonicalEnvelopeValue($expected), JSON_THROW_ON_ERROR)) {
            throw ActivityRecordingException::conflictingEnvelope();
        }

        return $existing;
    }

    /** Keep JSON object key order from changing an envelope's immutable identity. */
    private function canonicalEnvelopeValue(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        foreach ($value as $key => $item) {
            $value[$key] = $this->canonicalEnvelopeValue($item);
        }

        return $value;
    }

    /**
     * Record an authorized fact on Activity's connection, participating in an outer transaction.
     * Omitted diff arrays infer changes; explicit null suppresses that side of the diff.
     *
     * @param  array<string, mixed>  $entry  Validated against the documented entry allowlist.
     */
    public function record(array $entry, Authenticatable|SystemActor $actor): ActivityLog
    {
        $allowed = ['subject', 'event', 'description', 'context', 'attributes', 'old', 'log_name', 'store', 'visibility', 'importance', 'resolve_changes', 'batch_uuid'];
        if (array_diff(array_keys($entry), $allowed) !== []) {
            throw new InvalidArgumentException('Activity entries contain unknown or protected fields.');
        }
        $event = $entry['event'] ?? null;
        if ($event instanceof BackedEnum) {
            $event = $event->value;
        }
        if (! is_string($event) || ! mb_check_encoding($event, 'UTF-8') || trim($event) === '' || mb_strlen($event) > 255 || str_contains($event, "\0")) {
            throw new InvalidArgumentException('Activity events require 1 to 255 non-blank characters.');
        }
        $event = trim($event);
        $subject = $entry['subject'] ?? null;
        if ($subject !== null && ! $subject instanceof Model && ! $subject instanceof ActivitySubjectReference) {
            throw new InvalidArgumentException('Activity subjects must be persisted models or immutable references.');
        }
        $capturedDeletion = $subject instanceof Model && ! $subject->exists && $event === 'deleted'
            && $this->consumeDeletingSubject($subject);
        if ($subject instanceof Model && ((! $subject->exists && ! $capturedDeletion) || $subject->getKey() === null
            || $subject->getRawOriginal($subject->getKeyName()) !== $subject->getKey())) {
            throw new InvalidArgumentException('Activity model subjects must have persisted identities.');
        }
        $description = $this->text($entry['description'] ?? '', 65535);
        $logName = $this->text($entry['log_name'] ?? '', 255);
        $explicitStore = $entry['store'] ?? null;
        if ($explicitStore !== null && (! is_string($explicitStore) || trim($explicitStore) === '')) {
            throw new InvalidArgumentException('Activity store must be null or a registered store name.');
        }
        $store = $explicitStore !== null
            ? $this->stores->get($explicitStore)->name
            : $this->stores->resolveForSubject($subject);
        if (array_key_exists('resolve_changes', $entry) && ! is_bool($entry['resolve_changes'])) {
            throw new InvalidArgumentException('Activity resolve_changes must be boolean.');
        }
        $context = ActivityMetadata::record($entry['context'] ?? [], 'context');
        $attributes = array_key_exists('attributes', $entry) ? ActivityMetadata::nullableRecord($entry['attributes'], 'attributes') : null;
        $old = array_key_exists('old', $entry) ? ActivityMetadata::nullableRecord($entry['old'], 'old') : null;
        $visibility = $this->classification($entry['visibility'] ?? ActivityVisibility::Timeline, ActivityVisibility::class);
        $importance = $this->classification($entry['importance'] ?? ActivityImportance::Normal, ActivityImportance::class);
        $batch = $entry['batch_uuid'] ?? null;
        if ($batch !== null && (! is_string($batch) || ! Str::isUuid($batch))) {
            throw ActivityRecordingException::invalidBatchIdentifier();
        }
        $this->access->authorize($actor, 'record', $subject);
        [$attributes, $old] = $this->resolveChangePayload(
            $subject instanceof Model ? $subject : null, $event, $attributes, $old,
            ($entry['resolve_changes'] ?? true) && ! array_key_exists('attributes', $entry) && ! array_key_exists('old', $entry),
        );
        [$attributes, $old, $context] = $this->policies->get($event)->prepare(
            $subject instanceof Model ? $subject->getMorphClass() : $subject?->type,
            $actor instanceof Model ? $actor->getMorphClass() : null,
            $actor instanceof SystemActor, $attributes, $old, $context,
        );
        $properties = [
            'source' => $actor instanceof SystemActor ? ActivitySource::System->value : ActivitySource::User->value,
            'visibility' => $visibility, 'importance' => $importance, 'context' => $context,
        ];
        $reference = $subject instanceof ActivitySubjectReference ? $subject : null;
        $causer = $actor instanceof Model ? $actor : null;
        $causerId = $causer?->getKey();
        if ($causerId !== null && ! is_string($causerId) && ! is_int($causerId)) {
            throw new InvalidArgumentException('Activity causers require scalar identities.');
        }
        $subjectId = $subject instanceof Model ? $subject->getKey() : $reference?->id;
        if ($subjectId !== null && ! is_string($subjectId) && ! is_int($subjectId)) {
            throw new InvalidArgumentException('Activity subjects require scalar identities.');
        }
        $model = $this->stores->newInstance($store);

        return $model->getConnection()->transaction(fn (): ActivityLog => $this->stores->query($store)->create([
            'subject_type' => $subject instanceof Model ? $subject->getMorphClass() : $reference?->type,
            'subject_id' => $subjectId === null ? null : (string) $subjectId,
            'causer_type' => $causer?->getMorphClass(), 'causer_id' => $causerId === null ? null : (string) $causerId,
            'event' => $event, 'description' => $description ?: $event,
            'log_name' => $logName ?: 'default',
            'properties' => $properties, 'attribute_changes' => ['attributes' => $attributes, 'old' => $old], 'batch_uuid' => $batch,
        ]));
    }

    /** Validate optional descriptive text without converting caller objects; TEXT columns hold 65,535 bytes. */
    private function text(mixed $value, int $limit): string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0") || mb_strlen($value) > $limit || strlen($value) > 65535) {
            throw new InvalidArgumentException('Invalid Activity descriptive text.');
        }

        return trim($value);
    }

    /** @param class-string<BackedEnum> $enum */
    private function classification(mixed $value, string $enum): string
    {
        $value = $value instanceof BackedEnum ? $value->value : $value;
        if (! is_string($value) || $enum::tryFrom($value) === null) {
            throw new InvalidArgumentException('Invalid Activity classification.');
        }

        return $value;
    }

    /**
     * Resolve explicit or automatic change payload arrays for the activity entry.
     *
     * @param  Model|null  $subject  Mutated subject model when available
     * @param  string  $event  Normalized event key
     * @param  array<string, mixed>|null  $attributes  Explicit new values
     * @param  array<string, mixed>|null  $old  Explicit previous values
     * @param  bool  $resolveChanges  Whether automatic resolution is allowed
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function resolveChangePayload(
        ?Model $subject,
        string $event,
        ?array $attributes,
        ?array $old,
        bool $resolveChanges,
    ): array {
        if ($attributes !== null || $old !== null) {
            return [$attributes ?? [], $old ?? []];
        }

        if ($resolveChanges !== true || $subject === null || ! $this->shouldAutoResolveChanges($event)) {
            return [[], []];
        }

        $changes = [];
        foreach ($subject->getChanges() as $key => $value) {
            if (TimelineActivityRules::isNoisyChangeKey((string) $key)) {
                continue;
            }

            $changes[$key] = $value;
        }

        if ($changes === []) {
            return [[], []];
        }

        $previous = $subject->getPrevious();

        return [
            $changes,
            array_intersect_key($previous, $changes),
        ];
    }

    /**
     * Determine whether the event should automatically expose changed attributes.
     *
     * @param  string  $event  Normalized event key
     * @return bool True when automatic diff resolution is useful
     */
    private function shouldAutoResolveChanges(string $event): bool
    {
        return in_array($event, [
            ActivityEvent::Updated->value,
            ActivityEvent::DetailsUpdated->value,
            ActivityEvent::StatusChanged->value,
            ActivityEvent::StatusTransition->value,
            ActivityEvent::StatusOverride->value,
        ], true);
    }
}
