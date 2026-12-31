<?php
namespace App\Modules\Finance\Experience\Console\Commands;
use App\Models\User;
use App\Modules\Finance\Application\BillingManagerApprovedFreightSync;
use Illuminate\Console\Command;
final class BillingManagerApprovedFreightSyncCommand extends Command
{
 protected $signature='billing-manager:sync-approved-freight {warehouse} {month} {--actor-id=} {--bill-version=} {--plan=} {--apply}';
 protected $description='Preview or apply exact current approved invoice freight; no shipment state mutation.';
 public function handle(BillingManagerApprovedFreightSync $service):int
 {
  $actor=User::findOrFail((int)$this->option('actor-id'));
  if($this->option('apply'))$result=$service->apply($actor,(string)$this->argument('warehouse'),(string)$this->argument('month'),(int)$this->option('bill-version'),(string)$this->option('plan'));
  else $result=$service->preview($actor,(string)$this->argument('warehouse'),(string)$this->argument('month'),(int)$this->option('bill-version'));
  unset($result['rows']);$this->line(json_encode($result,JSON_THROW_ON_ERROR));return self::SUCCESS;
 }
}
