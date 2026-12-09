<?php

declare(strict_types=1);

namespace Nvl\Activity\Tests\Stubs;

use Illuminate\Foundation\Auth\User;
use Nvl\Activity\Traits\HasModelActivity;

/**
 * Authenticatable subject model routing activity facts to the dedicated "bookings" store.
 */
final class TestDedicatedStoreActor extends User
{
    use HasModelActivity;

    public $timestamps = false;

    protected $table = 'activity_self_delete_actors';

    /** @var list<string> */
    protected $fillable = ['name'];

    public static function activityLogStore(): string
    {
        return 'bookings';
    }
}
