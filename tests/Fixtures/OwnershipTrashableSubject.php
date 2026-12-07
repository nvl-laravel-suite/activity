<?php

declare(strict_types=1);

namespace Nvl\Activity\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Nvl\Activity\Traits\HasModelActivity;
use Nvl\Support\Ownership\Contracts\Ownable;
use Nvl\Support\Ownership\Traits\HasOwnership;
use Nvl\Support\Ownership\ValueObjects\OwnershipDefinition;

/** Native owned subject whose deletion keeps a trashed row inside its ownership partition. */
final class OwnershipTrashableSubject extends Model implements Ownable
{
    use HasModelActivity;
    use HasOwnership;
    use SoftDeletes;

    protected $table = 'activity_test_trashable_subjects';

    protected $guarded = [];

    public $incrementing = false;

    public $timestamps = false;

    public static function ownershipDefinition(): OwnershipDefinition
    {
        return OwnershipDefinition::column(OwnershipCompany::class, 'company_id');
    }
}
