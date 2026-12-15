<?php

namespace App\Modules\Inventory\Experience\Controllers;

use App\Modules\Inventory\Application\InventoryService;
use App\Modules\Inventory\Infrastructure\WarehouseCost\WarehouseBillImportService;
use App\Modules\Inventory\Infrastructure\Models\WarehouseBillImportBatch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

final class WarehouseBillBatchImportController
{
    public function __construct(private readonly InventoryService $inventory,private readonly WarehouseBillImportService $import){}

    public function preview(Request $request,string $warehouse):JsonResponse
    {
        $w=$this->inventory->warehouse($warehouse);$provider=$this->provider($w);
        abort_if(config('billing_manager.enabled')&&!$request->user()->can('billing.review'),403);
        $request->validate(['bills'=>'required|array|min:1|max:12','bills.*'=>'required|file|mimes:xlsx|max:16384']);
        $key=$this->sessionKey($w);$old=$request->session()->get($key,[]);
        foreach($old as $item)Storage::disk('local')->deleteDirectory(dirname($item['path']));
        $request->session()->forget($key);
        $items=[];$rows=[];$identities=[];
        foreach($request->file('bills') as $file){
            $id=(string)Str::uuid();
            $name=preg_replace('/[\x00-\x1F\x7F]/u','',basename(str_replace(chr(92),'/',$file->getClientOriginalName())));
            if(!is_string($name)||$name===''||mb_strlen($name)>220||strtolower(pathinfo($name,PATHINFO_EXTENSION))!=='xlsx')$name='bill.xlsx';
            $stored=$file->storeAs('warehouse-bill-batch-preview/'.$id,$name,'local');
            try{
                $preview=$this->import->preview(Storage::disk('local')->path($stored),$w,$provider);
                $invoice=(string)$preview['invoice_number'];$hash=(string)$preview['source_checksum'];
                if($invoice==='')throw new \RuntimeException('warehouse_bill_invoice_missing');
                $identities[$invoice][$hash]=true;
                $prior=WarehouseBillImportBatch::query()->where('provider',$provider)->where('warehouse_id',$w->id)->where('invoice_number',$invoice)->pluck('source_checksum');
                foreach($prior as $oldHash)$identities[$invoice][$oldHash]=true;
                $items[$id]=['path'=>$stored,'source_checksum'=>$hash,'plan_checksum'=>$preview['plan_checksum'],'invoice'=>$invoice];
                $rows[$id]=['id'=>$id,'name'=>$name,'invoice'=>$invoice,'currency'=>$preview['currency'],'total'=>$preview['invoice_total'],
                    'shipping'=>$preview['shipping_total'],'handling'=>$preview['parcel_outbound_total'],'storage'=>$preview['storage_total'],
                    'other'=>$preview['other_invoice_total'],'other_categories'=>$preview['other_invoice_categories'],'source_checksum'=>$hash,'plan_checksum'=>$preview['plan_checksum'],
                    'counts'=>$preview['counts'],'status'=>$preview['already_applied']?'already_applied':'ready'];
            }catch(Throwable $e){
                Storage::disk('local')->deleteDirectory(dirname($stored));
                $rows[$id]=['id'=>$id,'name'=>$name,'status'=>'review','reason'=>'原件格式或金额校验失败','code'=>'warehouse_bill_source_validation_failed'];
                report($e);
            }
        }
        $seen=[];
        foreach($rows as $id=>&$row){
            if(!isset($items[$id]))continue;
            $item=$items[$id];
            if(count($identities[$item['invoice']])>1){$row['status']='review';$row['reason']='相同账单编号对应不同原件';$row['code']='warehouse_bill_invoice_source_conflict';}
            elseif(isset($seen[$item['source_checksum']])){$row['status']='duplicate';$row['reason']='本批次同一原件重复';}
            $seen[$item['source_checksum']]=true;
            if($row['status']!=='ready'){Storage::disk('local')->deleteDirectory(dirname($item['path']));unset($items[$id]);}
        }
        unset($row);
        $request->session()->put($key,$items);
        return response()->json(['rows'=>array_values($rows),'apply_enabled'=>$this->enabled($provider)]);
    }

    public function apply(Request $request,string $warehouse):JsonResponse
    {
        $w=$this->inventory->warehouse($warehouse);$provider=$this->provider($w);
        abort_if(config('billing_manager.enabled'),409,'请使用统一账单管理中心。');
        if(!$this->enabled($provider))return response()->json(['message'=>'正式批量导入授权尚未开启，可继续预览。','code'=>'warehouse_bill_batch_apply_disabled'],409);
        $data=$request->validate(['selected'=>'required|array|min:1|max:12','selected.*.id'=>'required|string|uuid|distinct','selected.*.source_checksum'=>'required|string|regex:/^[a-f0-9]{64}$/D','selected.*.plan_checksum'=>'required|string|regex:/^[a-f0-9]{64}$/D','confirm'=>'required|accepted']);
        $key=$this->sessionKey($w);$items=$request->session()->get($key,[]);$result=[];
        foreach($data['selected'] as $row){
            $id=$row['id'];$item=$items[$id]??null;
            try{
                if(!$item||!Storage::disk('local')->exists($item['path'])||!hash_equals($item['source_checksum'],$row['source_checksum'])||!hash_equals($item['plan_checksum'],$row['plan_checksum']))throw new \RuntimeException('warehouse_bill_preflight_mismatch');
                $path=Storage::disk('local')->path($item['path']);
                $fresh=$this->import->preview($path,$w,$provider);
                if(!hash_equals($item['source_checksum'],$fresh['source_checksum'])||!hash_equals($item['plan_checksum'],$fresh['plan_checksum']))throw new \RuntimeException('warehouse_bill_preflight_mismatch');
                // Archive the actual bytes before applying any financial evidence.
                $archive='warehouse-bill-originals/'.$provider.'/'.$item['source_checksum'].'/'.basename($item['path']);
                if(!Storage::disk('local')->exists($archive)&&!Storage::disk('local')->copy($item['path'],$archive))throw new \RuntimeException('warehouse_bill_archive_failed');
                if(!hash_equals($item['source_checksum'],hash_file('sha256',Storage::disk('local')->path($archive))))throw new \RuntimeException('warehouse_bill_archive_failed');
                $applied=$this->import->apply(Storage::disk('local')->path($archive),$w,$request->user(),$provider,strictInvoice:true);
                $result[]=['id'=>$id,'status'=>$applied['already_applied']?'noop':'applied','batch_id'=>$applied['batch_id']];
                Storage::disk('local')->deleteDirectory(dirname($item['path']));unset($items[$id]);
            }catch(Throwable $e){
                $code=$e->getMessage();
                $result[]=['id'=>$id,'status'=>'review','code'=>preg_match('/^warehouse_bill_[a-z_]+$/D',$code)?$code:'warehouse_bill_apply_failed'];
                report($e);
            }
        }
        $request->session()->put($key,$items);
        return response()->json(['rows'=>$result]);
    }

    private function provider($w):string
    {
        $provider=match(strtoupper((string)$w->code)){'US-LA'=>'moreplus','US-NY'=>'speeda-us-ny','DE'=>'tianyun-de','FACTORY'=>'domestic-b007',default=>null};
        abort_if($provider===null,404);
        return $provider;
    }
    private function sessionKey($w):string{return 'inventory.warehouse_bill_batch_preview.'.$w->id;}
    private function enabled(string $provider):bool
    {
        if(config('billing_manager.enabled'))return false;
        if(app()->environment(['local','testing']))return true;
        if(!app()->environment('production')||!filter_var(getenv('ERP_WAREHOUSE_BILL_RECONCILIATION_WEB_APPLY_ENABLED')?:'false',FILTER_VALIDATE_BOOL))return false;
        return match($provider){
            'speeda-us-ny'=>filter_var(getenv('ERP_US_NY_WAREHOUSE_BILL_IMPORT_PRODUCTION_APPLY_ENABLED')?:'false',FILTER_VALIDATE_BOOL),
            'tianyun-de'=>filter_var(getenv('ERP_TIANYUN_DE_WAREHOUSE_BILL_IMPORT_PRODUCTION_APPLY_ENABLED')?:'false',FILTER_VALIDATE_BOOL),
            'domestic-b007'=>filter_var(getenv('ERP_DOMESTIC_B007_BILL_IMPORT_PRODUCTION_APPLY_ENABLED')?:'false',FILTER_VALIDATE_BOOL),
            default=>true,
        };
    }
}
