<?php

declare(strict_types=1);

namespace Nvl\Activity\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use Nvl\Activity\Services\ActivityStoreRegistry;
use Nvl\Activity\Support\ActivitySchema;
use Nvl\Support\Config\PackageStorage;

/**
 * Generates a migration for a dedicated high-volume activity log table.
 */
final class MakeActivityLogCommand extends Command
{
    /**
     * @var string Console command signature
     */
    protected $signature = 'nvl:activity:make-log
        {name : Logical store name (e.g. bookings)}
        {--table= : Explicit database table name (defaults to nvl_activity_<name>)}
        {--connection= : Optional database connection name}
        {--path= : Custom directory where the migration file should be created}';

    /**
     * @var string Console command description
     */
    protected $description = 'Create a migration for a dedicated NVL Activity log table';

    public function handle(): int
    {
        $name = strtolower(trim($this->argument('name')));
        if ($name === ActivityStoreRegistry::DEFAULT_STORE) {
            $this->error('The [default] store is already owned by the base activity log migration.');

            return self::FAILURE;
        }
        if (preg_match('/^[a-z][a-z0-9_-]{0,40}$/D', $name) !== 1) {
            $this->error('Activity store name must start with a letter and contain only lowercase letters, numbers, underscores, or hyphens.');

            return self::FAILURE;
        }

        $tableOption = $this->option('table');
        $table = is_string($tableOption) && trim($tableOption) !== ''
            ? trim($tableOption)
            : 'nvl_activity_'.str_replace('-', '_', $name);

        try {
            ActivitySchema::assertSafeTableName($table);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $connectionOption = $this->option('connection');
        $connection = null;
        if (is_string($connectionOption) && trim($connectionOption) !== '') {
            try {
                $connection = PackageStorage::connectionName($connectionOption);
            } catch (InvalidArgumentException $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }
            if (preg_match('/^[A-Za-z0-9_.-]+$/D', (string) $connection) !== 1) {
                $this->error('Activity connection name contains unsupported characters.');

                return self::FAILURE;
            }
        }

        $pathOption = $this->option('path');
        $directory = is_string($pathOption) && trim($pathOption) !== ''
            ? rtrim(trim($pathOption), '/\\')
            : database_path('migrations');

        File::ensureDirectoryExists($directory);

        $suffix = 'create_'.str_replace('.', '_', $table).'_table.php';
        $existing = glob($directory.'/*_'.$suffix) ?: [];
        if ($existing !== []) {
            $this->error(sprintf('A migration for [%s] already exists: %s', $table, basename($existing[0])));

            return self::FAILURE;
        }

        $filename = now()->format('Y_m_d_His').'_'.$suffix;
        $fullPath = $directory.DIRECTORY_SEPARATOR.$filename;

        File::put($fullPath, $this->renderMigration($table, $connection));

        $this->info("Created activity log migration: {$fullPath}");
        $this->newLine();
        $this->line('1. Register the store in config/nvl-activity.php:');
        $this->line("   'stores' => [");
        $this->line("       '{$name}' => [");
        $this->line("           'table' => '{$table}',");
        $this->line('           \'connection\' => '.($connection === null ? 'null' : "'{$connection}'").',');
        $this->line('       ],');
        $this->line('   ],');
        $this->newLine();
        $this->line('2. Route your model to this store via HasModelActivity:');
        $this->line('   public static function activityLogStore(): string');
        $this->line('   {');
        $this->line("       return '{$name}';");
        $this->line('   }');

        return self::SUCCESS;
    }

    private function renderMigration(string $table, ?string $connection): string
    {
        $usesPackageStorage = $connection === null;
        $packageStorageImport = $usesPackageStorage
            ? "\nuse Nvl\\Support\\Config\\PackageStorage;"
            : '';
        $connectionExpr = $usesPackageStorage
            ? "PackageStorage::connection('activity')"
            : var_export($connection, true);
        $tableLiteral = var_export($table, true);

        return <<<PHP
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Nvl\Activity\Support\ActivitySchema;{$packageStorageImport}

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return {$connectionExpr};
    }

    public function up(): void
    {
        \$connection = \$this->getConnection();

        if (Schema::connection(\$connection)->hasTable({$tableLiteral})) {
            return;
        }

        ActivitySchema::create({$tableLiteral}, \$connection);
    }

    /**
     * Preserve recorded audit evidence during rollback.
     */
    public function down(): void {}
};

PHP;
    }
}
