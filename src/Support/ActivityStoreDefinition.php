<?php

declare(strict_types=1);

namespace Nvl\Activity\Support;

use InvalidArgumentException;
use Nvl\Support\Config\PackageStorage;

/**
 * Immutable storage definition for a named activity log table.
 *
 * @api
 */
final readonly class ActivityStoreDefinition
{
    public string $name;

    public string $table;

    public ?string $connection;

    public ?int $retentionDays;

    public function __construct(
        string $name,
        string $table,
        ?string $connection = null,
        ?int $retentionDays = null,
    ) {
        if (preg_match('/^[a-z][a-z0-9_-]{0,62}$/D', $name) !== 1) {
            throw new InvalidArgumentException("Activity store name [{$name}] must be lowercase alphanumeric with underscores or hyphens.");
        }

        ActivitySchema::assertSafeTableName($table);

        $normalizedConnection = $connection === null ? null : PackageStorage::connectionName($connection);
        if ($retentionDays !== null && $retentionDays < 1) {
            throw new InvalidArgumentException("Activity store [{$name}] retention_days must be null or a positive integer.");
        }

        $this->name = $name;
        $this->table = $table;
        $this->connection = $normalizedConnection;
        $this->retentionDays = $retentionDays;
    }
}
