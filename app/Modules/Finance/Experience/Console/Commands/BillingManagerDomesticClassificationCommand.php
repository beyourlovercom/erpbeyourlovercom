<?php
namespace App\Modules\Finance\Experience\Console\Commands;
use App\Models\User;
use App\Modules\Finance\Application\DomesticBillClassificationSnapshot;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use Illuminate\Console\Command;
final class BillingManagerDomesticClassificationCommand extends Command
{
    protected $signature='billing-manager:domestic-classification {year : Settlement year} {--actor-id=} {--save : Save management observations, never financial posting}';
    protected $description='Classify approved current 007 originals; preserve unknown ownership and original source evidence';
    public function handle(DomesticBillClassificationSnapshot $snapshot):int
    {
        try{$rows=$snapshot->refresh(Warehouse::where('code','FACTORY')->sole(),(int)$this->argument('year'),User::findOrFail((int)$this->option('actor-id')),(bool)$this->option('save'));$this->line(json_encode($rows,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));return self::SUCCESS;}
        catch(\Throwable $e){$this->error('Domestic classification stopped: '.get_class($e).' '.$e->getMessage());return self::FAILURE;}
    }
}
