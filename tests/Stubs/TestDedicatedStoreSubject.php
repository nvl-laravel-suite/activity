<?php

declare(strict_types=1);

namespace Nvl\Activity\Tests\Stubs;

use Illuminate\Database\Eloquent\Model;
use Nvl\Activity\Traits\HasModelActivity;

/**
 * Test subject model that routes its activity facts to the dedicated "bookings" store.
 */
final class TestDedicatedStoreSubject extends Model
{
    use HasModelActivity;

    public $timestamps = false;

    protected $table = 'activity_dedicated_store_subjects';

    /** @var list<string> */
    protected $fillable = ['name', 'status'];

    public static string $configuredStore = 'bookings';

    public static function activityLogStore(): string
    {
        return self::$configuredStore;
    }
}
