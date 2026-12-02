<?php

namespace App\Modules\Inventory\Experience\Console;

use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\WarehouseCost\HistoricalWarehouseBillOrderPreview;
use App\Modules\Inventory\Infrastructure\WarehouseCost\WarehouseBillImportService;
use Illuminate\Console\Command;
use InvalidArgumentException;

final class PreviewHistoricalWarehouseBillOrdersCommand extends Command
{
    protected $signature = 'inventory:preview-historical-bill-orders {--bill=* : provider:/absolute/path.xlsx} {--applied : Read previously imported canonical batches} {--order= : Show only matched evidence for this ERP order ID}';
    protected $description = 'Read-only original bill preview, including order-only historical matches. No ledger or shipment writes.';

    public function handle(WarehouseBillImportService $import, HistoricalWarehouseBillOrderPreview $matcher): int
    {
        $files=$this->option('bill');
        if ((bool)$this->option('applied') === (bool)$files) throw new InvalidArgumentException('Specify either --applied or one or more --bill options.');
        $bills=[];
        foreach ($files as $file) {
            [$provider,$path]=array_pad(explode(':',(string)$file,2),2,'');
            $code=match($provider){'moreplus'=>'US-LA','speeda-us-ny'=>'US-NY','tianyun-de'=>'DE','domestic-b007'=>'FACTORY',default=>throw new InvalidArgumentException('Unsupported provider.')};
            $warehouse=Warehouse::query()->where('code',$code)->firstOrFail();
            $bills[]=$import->preview($path,$warehouse,$provider);
        }
        $result=$this->option('applied')?$matcher->applied():$matcher->preview($bills);
        $summary=['mode'=>$result['mode'],'summary'=>$result['summary'],'plan_checksum'=>$result['plan_checksum'],'groups'=>count($result['groups'])];
        if ($this->option('order')!==null) {
            $summary['order_evidence']=collect($result['groups'])->where('order_id',(int)$this->option('order'))->map(fn($g)=>array_intersect_key($g,array_flip(['evidence_key','provider','invoice','source_checksum','order_id','match_status','reason','accounting_scope','currency','shipping','handling','fee_categories','known_charge_total'])))->values()->all();
        }
        $this->line(json_encode($summary,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        return self::SUCCESS;
    }
}
