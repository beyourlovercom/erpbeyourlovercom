<?php
namespace App\Modules\Finance\Application;

use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\WarehouseCost\WarehouseBillProviderRegistry;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** Read-only parser views, never apply. Unknown/archive-only formats stay unverified. */
final class BillingManagerFeePreview
{
    public function __construct(private readonly BillingManagerArchive $archive,private readonly LogisticsCostBillReader $domestic,private readonly WarehouseBillProviderRegistry $providers,private readonly WarehouseBillingCenter $morePlus,private readonly BillingOriginalValidator $validator){}
    public function read(Warehouse $w,object $version,string $month):array
    {
        $this->archive->verify($version);
        $base=['sha256'=>$version->sha256,'version_id'=>$version->id,'month'=>$month];
        if($version->format!=='xlsx')return $base+['status'=>'manual','reason'=>'FORMAT_REQUIRES_MANUAL_REVIEW'];
        $path=Storage::disk('billing_originals')->path($version->storage_path);
        try{
            $this->validator->inspect(new UploadedFile($path,'archived.xlsx',null,null,true),$w->code==='US-LA');
        }catch(ValidationException){
            return $base+['status'=>'manual','reason'=>'WORKBOOK_REQUIRES_MANUAL_REVIEW'];
        }
        if($w->code==='FACTORY'){
            $data=$this->domestic->read($path);
            $issues=$data['issues'];
            foreach($data['declared_months'] as $m)if($m!==$month)$issues[]=['code'=>'SETTLEMENT_MONTH_CONFLICT'];
            foreach($data['declared_month_numbers'] as $m)if($m!==(int)substr($month,5,2))$issues[]=['code'=>'SETTLEMENT_MONTH_CONFLICT'];
            $rows=array_values(array_filter($data['rows'],fn($r)=>$r['in_scope']));
            return $base+['status'=>'parsed','provider'=>'domestic-multisheet','currency'=>'CNY','rows'=>$rows,'issues'=>$issues,'warnings'=>$data['warnings'],'total_native'=>bcdiv((string)array_sum(array_column($rows,'amount_fen')),'100',4),'sheets'=>$data['sheets']];
        }
        $provider=['US-LA'=>'moreplus','US-NY'=>'speeda-us-ny','DE'=>'tianyun-de'][$w->code]??null;
        if(!$provider)return $base+['status'=>'manual','reason'=>'WAREHOUSE_REQUIRES_MANUAL_REVIEW'];
        $adapter=$this->providers->get($provider);$adapter->assertWarehouse($w);$data=$adapter->read($path);
        // Keep only normalized provenance and amount; do not emit raw cells/customer information.
        $rows=array_map(fn($r)=>array_intersect_key($r,array_flip(['category','source_sheet','source_row_number','transaction_number','outbound_order_number','source_order_reference','tracking_number','charged_on','quantity','charge_item_name','charge_amount'])),$data['rows']);
        if(count($rows)>20000)throw new \InvalidArgumentException('账单行数超限。');
        $comparison=$provider==='moreplus'?$this->morePlus->reconcileOriginal($w->id,$month,$data,['id'=>$version->id,'number'=>$data['invoice']['invoice_number'],'date'=>$data['invoice']['invoice_date'],'hash'=>$version->sha256,'conflicting_versions'=>null]):null;
        $issues=[];if($provider==='tianyun-de'&&!str_ends_with((string)$data['invoice']['invoice_number'],':'.$month))$issues[]=['code'=>'SETTLEMENT_MONTH_CONFLICT'];
        return $base+['status'=>'parsed','provider'=>$provider,'parser_version'=>$adapter->parserVersion(),'currency'=>$data['invoice']['currency'],'invoice'=>$data['invoice']['invoice_number'],'total_native'=>$data['totals']['total'],'totals'=>$data['totals'],'periods'=>$data['periods'],'rows'=>$rows,'issues'=>$issues,'warnings'=>[],'api_comparison'=>$comparison];
    }
}
