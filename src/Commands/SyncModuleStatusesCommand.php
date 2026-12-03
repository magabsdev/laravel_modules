<?php

declare(strict_types=1);

namespace absdev\Modules\Commands;

use absdev\Modules\Contracts\RepositoryInterface;
use absdev\Modules\DevelopmentSupport\Entities\ModuleStatus;
use absdev\Modules\Support\DatabaseModuleRegistry;
use Illuminate\Console\Command;

class SyncModuleStatusesCommand extends Command
{
    protected $signature = 'module:sync-statuses
        {--update-metadata : Refresh description, version, and order from module manifests}';

    protected $description = 'Add discovered modules to the module_statuses table';

    public function handle(RepositoryInterface $modules, DatabaseModuleRegistry $registry): int
    {
        $status = new ModuleStatus;

        if (! $status->getConnection()->getSchemaBuilder()->hasTable($status->getTable())) {
            $this->error('The module_statuses table does not exist. Run php artisan migrate first.');

            return self::FAILURE;
        }

        $discovered = $modules->scan();
        if ($discovered === []) {
            $this->info('No module manifests were found in the configured scan paths.');

            return self::SUCCESS;
        }

        $counts = $registry->syncStatuses($discovered, (bool) $this->option('update-metadata'));

        $this->info(sprintf(
            'Module sync complete. %d added, %d updated, %d unchanged.',
            $counts['added'],
            $counts['updated'],
            $counts['unchanged'],
        ));

        return self::SUCCESS;
    }
}
