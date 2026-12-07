<?php

declare(strict_types=1);

namespace Nvl\Activity\Tests\Fixtures;

use Nvl\Ownership\Contracts\OwnershipAdoptionAdapter;
use Nvl\Ownership\Services\OwnershipSchema;
use Nvl\Ownership\ValueObjects\OwnershipAdoptionPlan;
use Nvl\Ownership\ValueObjects\OwnershipBackfillResult;
use Nvl\Ownership\ValueObjects\OwnershipVerification;

/** Activates empty host-owned subject storage, hard- and soft-deleting, through actual partition constraints. */
final readonly class OwnershipSubjectAdapter implements OwnershipAdoptionAdapter
{
    public function __construct(private OwnershipSchema $schema) {}

    public function resources(): array
    {
        return ['fixture.subjects', 'fixture.trashable_subjects'];
    }

    public function prepare(OwnershipAdoptionPlan $plan): void
    {
        foreach ($this->resources() as $resource) {
            $this->schema->prepare($resource);
        }
    }

    public function backfill(OwnershipAdoptionPlan $plan, ?string $cursor, int $limit): OwnershipBackfillResult
    {
        return new OwnershipBackfillResult(null, 0);
    }

    public function verify(OwnershipAdoptionPlan $plan): OwnershipVerification
    {
        foreach ($this->resources() as $resource) {
            $this->schema->verify($resource);
        }

        return new OwnershipVerification([]);
    }

    public function activate(OwnershipAdoptionPlan $plan): void
    {
        foreach ($this->resources() as $resource) {
            $this->schema->constrain($resource);
        }
    }
}
