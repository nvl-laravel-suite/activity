<?php

declare(strict_types=1);

namespace Nvl\Activity\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Nvl\Support\Config\PackageStorage;

/**
 * Defines and creates canonical activity log tables and indexes for default and dedicated stores.
 *
 * @api
 */
final class ActivitySchema
{
    private function __construct() {}

    /**
     * Create a canonical activity log table with all required columns and indexes.
     */
    public static function create(string $table, ?string $connection = null): void
    {
        self::assertSafeTableName($table);

        $resolvedConnection = $connection !== null
            ? PackageStorage::connectionName($connection)
            : PackageStorage::connection('activity');
        $schema = Schema::connection($resolvedConnection);
        $driver = $schema->getConnection()->getDriverName();

        $schema->create($table, static function (Blueprint $blueprint) use ($driver, $table): void {
            self::define($blueprint, $driver, $table);
        });
    }

    /**
     * Define canonical activity log columns and indexes on a Blueprint.
     */
    public static function define(Blueprint $blueprint, ?string $driver = null, ?string $tableName = null): void
    {
        $blueprint->uuid('id')->primary();
        $blueprint->string('log_name')->nullable()->index();
        $blueprint->text('description');
        $blueprint->string('subject_type')->nullable();
        $blueprint->string('subject_id')->nullable();
        $blueprint->string('event')->nullable();
        $blueprint->string('causer_type')->nullable();
        $blueprint->string('causer_id')->nullable();
        $blueprint->json('attribute_changes')->nullable();
        $blueprint->json('properties')->nullable();
        $blueprint->uuid('batch_uuid')->nullable();
        $blueprint->timestamps(6);

        $blueprint->index(['subject_type', 'subject_id']);
        $blueprint->index(['causer_type', 'causer_id']);
        $blueprint->index(['created_at', 'id']);
        $blueprint->index(['event', 'created_at']);

        if ($driver === 'pgsql') {
            $indexTarget = $tableName ?? $blueprint->getTable();
            $blueprint->rawIndex('created_at DESC NULLS LAST, id DESC', self::newestFirstIndexName($indexTarget));
        }
    }

    /**
     * Ensure the PostgreSQL newest-first index exists on an already-created activity table.
     */
    public static function ensureNewestFirstIndex(Builder $schema, string $table): void
    {
        if ($schema->getConnection()->getDriverName() !== 'pgsql' || ! $schema->hasTable($table)) {
            return;
        }

        $indexName = self::newestFirstIndexName($table);
        if ($schema->hasIndex($table, $indexName)) {
            return;
        }

        $schema->table($table, static function (Blueprint $blueprint) use ($indexName): void {
            $blueprint->rawIndex('created_at DESC NULLS LAST, id DESC', $indexName);
        });
    }

    /**
     * Return the canonical PostgreSQL newest-first index name for an activity table.
     */
    public static function newestFirstIndexName(string $table): string
    {
        return str_replace('.', '_', $table).'_newest_first_index';
    }

    /**
     * Validate that a table identifier uses safe SQL characters.
     */
    public static function assertSafeTableName(string $table): void
    {
        $trimmed = trim($table);
        if ($trimmed === '' || $trimmed !== $table || preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)?$/D', $table) !== 1) {
            throw new InvalidArgumentException("Activity table name [{$table}] is invalid.");
        }

        foreach (explode('.', $table) as $segment) {
            if (strlen($segment) > 63) {
                throw new InvalidArgumentException("Activity table name [{$table}] exceeds identifier length limits.");
            }
        }
    }
}
