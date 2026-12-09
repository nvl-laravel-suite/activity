<?php

declare(strict_types=1);

namespace Nvl\Activity\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Nvl\Activity\Models\ActivityLog;
use Nvl\Activity\Services\ActivityModelRegistry;

/**
 * Builds ActivityLog fixture rows and their declared package parents.
 *
 * @extends Factory<ActivityLog>
 *
 * @api
 */
final class ActivityLogFactory extends Factory
{
    protected $model = ActivityLog::class;

    /** Resolve the configured native fixture model. */
    public function modelName(): string
    {
        return ActivityModelRegistry::modelClass();
    }

    /**
     * Define the fixture's persisted attributes.
     *
     * @return array<model-property<ActivityLog>, mixed>
     */
    public function definition(): array
    {
        return [
            'log_name' => 'factory',
            'event' => 'created',
            'description' => $this->faker->sentence(),
            'properties' => [],
        ];
    }

    /**
     * Associate a persisted host owner using its native morph identity.
     *
     * @api
     */
    public function forOwner(Model $owner): static
    {
        $key = $owner->getKey();
        if (! $owner->exists || (! is_string($key) && ! is_int($key)) || $key === ''
            || $owner->getRawOriginal($owner->getKeyName()) !== $key
            || $owner->getConnection() !== ActivityModelRegistry::newInstance()->getConnection()) {
            throw new InvalidArgumentException('Factory subjects require unchanged persisted identities on the fixture connection.');
        }

        return $this->state([
            'subject_type' => $owner->getMorphClass(),
            'subject_id' => (string) $key,
        ]);
    }
}
