<?php

namespace App\Console\Commands;

use App\Services\AudienceAlignFeedSyncService;
use Illuminate\Console\Command;

class SyncAudienceAlignFeedCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'aa-feed:sync
                            {--supplier_id= : Project ID for Audience-Align (defaults to AAA/AA)}
                            {--per_page=15 : Surveys per page to request from the feed}
                            {--max_pages= : Optional max pages to process}
                            {--refresh-token : Refresh Bearer token via /login before syncing}
                            {--skip-sub-resources : Skip fetching qualifications and quotas}';

    /**
     * The console command description.
     */
    protected $description = 'Refresh Audience-Align Feed token (optional) and sync surveys, qualifications, and quotas';

    public function handle(AudienceAlignFeedSyncService $feedSync): int
    {
        $supplierId = $this->option('supplier_id') ? (int) $this->option('supplier_id') : null;
        $supplier = $feedSync->resolveSupplier($supplierId);

        if (! $supplier) {
            $this->error('Audience-Align (AAA/AA) project not found.');

            return self::FAILURE;
        }

        if ($this->option('refresh-token')) {
            $feedSync->refreshTokenFromLogin($supplier);
            $this->info("Token refreshed and saved for project [{$supplier->code}].");
        }

        $perPage = max(1, min((int) ($this->option('per_page') ?: 15), 100));
        $maxPages = $this->option('max_pages') ? max(1, (int) $this->option('max_pages')) : null;
        $fetchSubResources = ! (bool) $this->option('skip-sub-resources');

        $page = 1;
        $totalSynced = 0;

        do {
            $result = $feedSync->syncSurveysPage(
                $supplier,
                $page,
                $perPage,
                [],
                $fetchSubResources
            );

            $totalSynced += (int) ($result['synced_on_page'] ?? 0);
            $lastPage = (int) ($result['last_page'] ?? 1);
            $this->info("Synced page {$page}/{$lastPage} ({$result['synced_on_page']} surveys).");

            $page++;
        } while ($page <= $lastPage && ($maxPages === null || $page <= $maxPages));

        $this->info("Done. Total surveys synced: {$totalSynced}.");

        return self::SUCCESS;
    }
}
