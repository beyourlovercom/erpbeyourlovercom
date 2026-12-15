<?php

namespace App\Modules\Finance\Experience\Console\Commands;

use App\Models\User;
use App\Modules\Finance\Application\BillingManagerApprovedOrderSync;
use Illuminate\Console\Command;

/** Operator-controlled, approved-current-only physical fee evidence sync. No historical importer writes. */
final class BillingManagerApprovedOrderSyncCommand extends Command
{
    protected $signature='billing-manager:sync-approved-orders {warehouse : US-NY or US-LA} {month : 2026-MM} {--actor-id= : Authorized finance reviewer} {--apply : Write only the exact reviewed plan} {--bill-version= : Current approved version ID} {--plan= : Exact fresh plan SHA-256}';
    protected $description='Preview or synchronize exact existing historical shipment fees from an approved current warehouse original.';

    public function handle(BillingManagerApprovedOrderSync $sync):int
    {
        try{
            $actor=User::findOrFail((int)$this->option('actor-id'));$code=(string)$this->argument('warehouse');$month=(string)$this->argument('month');
            $report=$sync->run($code,$month,$actor,(bool)$this->option('apply'),$this->option('bill-version')!==null?(int)$this->option('bill-version'):null,$this->option('plan'));
            $this->line(json_encode($report,JSON_THROW_ON_ERROR));return self::SUCCESS;
        }catch(\Throwable $e){$this->error('Approved sync stopped: '.get_class($e).' '.$e->getMessage());return self::FAILURE;}
    }
}
