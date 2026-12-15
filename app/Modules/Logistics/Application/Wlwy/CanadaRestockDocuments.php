<?php
namespace App\Modules\Logistics\Application\Wlwy;

use App\Modules\Inventory\Application\WarehouseRestockDocumentJobService;
use App\Modules\Inventory\Application\WarehouseRestockPackageService;
use App\Modules\Inventory\Infrastructure\Models\WarehouseRestockDocumentJob;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/** Document assembly from the same immutable V2 and provider proof. No provider writes. */
final class CanadaRestockDocuments
{
    public function __construct(private readonly CanadaInboundService $inbounds,private readonly CanadaLabelSelector $cartons,private readonly CanadaSkuLabels $skus,private readonly WarehouseRestockDocumentJobService $jobs,private readonly WarehouseRestockPackageService $packages){}
    private function job(int $id):?WarehouseRestockDocumentJob
    {
        return WarehouseRestockDocumentJob::query()->where('independent_restock_order_id',$id)->where('document_kind','blue_labels')->first();
    }
    private function publicJob(WarehouseRestockDocumentJob $job):array
    {
        return array_intersect_key($this->jobs->payload($job),array_flip(['reference','status','status_label','status_detail','progress_percent','received_artifact_files','expected_artifact_files','attempt_count']));
    }
    public function status(int $id):array
    {
        $inbound=$this->inbounds->status($id);$job=$this->job($id);
        return ['inbound'=>$inbound,'blue'=>$job?$this->publicJob($job):null];
    }
    private function exactBarcodeMap(int $id,array $proof,string $hash):array
    {
        $v=DB::table('independent_restock_versions')->where('order_id',$id)->where('version',2)->first();
        if(!$v||!hash_equals($hash,hash('sha256',$v->payload)))throw new RuntimeException('CA_BLUE_SNAPSHOT_MISMATCH');
        return CanadaLabelCompatibility::exactSnapshotBarcodes($proof,json_decode($v->payload,true,512,JSON_THROW_ON_ERROR));
    }
    public function requestBlue(int $id,Authenticatable $actor):array
    {
        // The labels depend on the final actual PL and a verified CA inbound binding.
        [$row,, $proof]=$this->inbounds->labelContext($id);
        if(app()->environment('production')&&!config('wlwy.ca_sku_label_approved'))throw new RuntimeException('CA_SKU_LABEL_APPROVAL_REQUIRED');
        $result=$this->jobs->requestIndependentBlueLabels($id,$actor,$this->exactBarcodeMap($id,$proof,$row->snapshot_hash));
        return $this->publicJob($result['job']);
    }
    private function blueFiles(int $id,array $barcodes):?array
    {
        $job=$this->job($id);
        if(!$job||$job->status!=='succeeded')return null;
        if(($job->payload['barcode_contract']??null)!=='ca02-v1')throw new RuntimeException('CA_BLUE_LEGACY_BARCODE');
        $version=DB::table('independent_restock_versions')->where('order_id',$id)->where('version',2)->first();
        if(!$version||!hash_equals($job->plan_snapshot_checksum,hash('sha256',$version->payload)))throw new RuntimeException('CA_BLUE_SNAPSHOT_MISMATCH');
        $disk=Storage::disk('local');$out=[];$size=0;
        foreach($job->result_manifest['artifacts']??[] as $a){
            if(($barcodes[$a['label_sku']]??null)!==($a['barcode_value']??null)||($a['barcode_value']??null)!==($a['warehouse_sku_id']??null)||$a['label_sku']!==$a['product_sku'])throw new RuntimeException('CA_BLUE_BARCODE_CHANGED');
            foreach(['btw','pdf'] as $kind){
                $sku=$a['label_sku'];
                $path=$this->packages->artifactPath($job,$kind,$sku);
                if(!$disk->exists($path)||($size+=$disk->size($path))>48*1024*1024)throw new RuntimeException('CA_BLUE_ARTIFACT_SIZE_OR_MISSING');
                $bytes=$disk->get($path);
                if(!is_string($bytes)||!hash_equals($a[$kind.'_sha256'],hash('sha256',$bytes)))throw new RuntimeException('CA_BLUE_ARTIFACT_CORRUPT');
                $out['蓝标/'.$sku.'.'.$kind]=$bytes;
            }
        }
        if(count($out)!==2*count($job->payload['items']))throw new RuntimeException('CA_BLUE_ARTIFACT_INCOMPLETE');
        return ['files'=>$out,'job'=>$job];
    }
    /** Generate from the independently verified V2 catalog. A complete blue job still needs every SKU. */
    public function independentBlue(int $id,array $barcodes,Authenticatable $actor):array
    {
        if(app()->environment('production')&&!config('wlwy.ca_sku_label_approved'))throw new RuntimeException('CA_SKU_LABEL_APPROVAL_REQUIRED');
        $blue=$this->blueFiles($id,$barcodes);
        if(!$blue){
            $job=$this->job($id);
            if($job?->status==='failed')throw new RuntimeException('CA_BLUE_JOB_FAILED');
            $this->jobs->requestIndependentBlueLabels($id,$actor,$barcodes);
            return ['status'=>'pending','retry_after'=>15];
        }
        $files=$blue['files'];
        $files['manifest.json']=json_encode(['source'=>'exact_sku_catalog','blue_labels'=>$blue['job']->result_manifest['artifacts'],'files'=>array_map(fn($b)=>hash('sha256',$b),$files)],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        return $this->zip($files);
    }
    public function independentSku(array $proof,array $review):array
    {
        $files=[];$manifest=['source'=>'exact_sku_catalog','partial'=>count((array)$review['missing'])>0,'review'=>$review,'sku_labels'=>[]];
        foreach($this->skus->artifacts($proof) as $r){
            $files['SKU标签/'.$r['sku'].'.pdf']=$r['pdf'];unset($r['pdf']);$manifest['sku_labels'][]=$r;
        }
        $csv="\xEF\xBB\xBFWarehouse SKU,Warehouse barcode,Print quantity\r\n";
        foreach($manifest['sku_labels'] as $r){$sku=preg_match('/^[=+\-@]/',$r['sku'])?"'".$r['sku']:$r['sku'];$csv.='"'.$sku.'","'.$r['sku_id'].'",'.$r['quantity']."\r\n";}
        $files['打印数量.csv']=$csv;
        $manifest['files']=array_map(fn($bytes)=>hash('sha256',$bytes),$files);
        $files['manifest.json']=json_encode($manifest,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);
        return $this->zip($files);
    }
    public function download(int $id,string $kind,?Authenticatable $actor=null):array
    {
        [$row,,$proof]=$this->inbounds->labelContext($id);
        if(!in_array($proof['status'],['A','IH','C'],true)){
            $this->inbounds->refresh($id);
            [$row,,$proof]=$this->inbounds->labelContext($id);
            if(!in_array($proof['status'],['A','IH','C'],true))return ['status'=>'pending','retry_after'=>30];
        }
        if(app()->environment('production')&&!config('wlwy.ca_sku_label_approved'))throw new RuntimeException('CA_SKU_LABEL_APPROVAL_REQUIRED');
        $barcodes=$this->exactBarcodeMap($id,$proof,$row->snapshot_hash);
        $files=[];$manifest=['warehouse'=>'CA02','consignment_no'=>$proof['consignment_no'],'reference'=>$proof['reference'],'snapshot_hash'=>$row->snapshot_hash,'sku_labels'=>[]];
        if(in_array($kind,['all','blue'],true)){
            $blue=$this->blueFiles($id,$barcodes);
            if(!$blue){
                $job=$this->job($id);
                if($job?->status==='failed')throw new RuntimeException('CA_BLUE_JOB_FAILED');
                if(!$job&&$actor)$this->requestBlue($id,$actor);
                return ['status'=>'pending','retry_after'=>15];
            }
            $files+=$blue['files'];
            $manifest['blue_labels']=array_map(fn($a)=>array_intersect_key($a,array_flip(['product_sku','label_sku','warehouse_sku_id','barcode_value','restock_qty','btw_sha256','pdf_sha256'])),$blue['job']->result_manifest['artifacts']);
        }
        if($kind==='all'){
            $carton=$this->cartons->resolve($id);
            if($carton['status']!=='ready')return $carton;
        }
        if(in_array($kind,['all','sku'],true)){
            foreach($this->skus->artifacts($proof) as $r){
                $files['SKU标签/'.$r['sku'].'.pdf']=$r['pdf'];
                unset($r['pdf']);$manifest['sku_labels'][]=$r;
            }
        }
        if($kind==='all'){
            $files['箱唛.pdf']=$carton['pdf'];
            $manifest['carton_label_source']=$carton['source'];
            $pi=Storage::disk('local')->get($this->packages->piPath($blue['job']));
            if(!is_string($pi)||!hash_equals((string)($blue['job']->result_manifest['erp_package']['pi_sha256']??''),hash('sha256',$pi)))throw new RuntimeException('CA_PI_ARTIFACT_CORRUPT');
            $files['PI-PL.xlsx']=$pi;
        }
        if($manifest['sku_labels']){
            $csv="\xEF\xBB\xBFWarehouse SKU,Warehouse barcode,Print quantity\r\n";
            foreach($manifest['sku_labels'] as $r){
                // Prefix identifier with spreadsheet text marker only if the SKU could be interpreted as a formula.
                $sku=preg_match('/^[=+\-@]/',$r['sku'])?"'".$r['sku']:$r['sku'];
                $csv.='"'.$sku.'","'.$r['sku_id'].'",'.$r['quantity']."\r\n";
            }
            $files['打印数量.csv']=$csv;
        }
        $manifest['files']=array_map(fn($bytes)=>hash('sha256',$bytes),$files);
        $files['manifest.json']=json_encode($manifest,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);
        return $this->zip($files);
    }
    private function zip(array $files):array
    {
        $path=tempnam(sys_get_temp_dir(),'ca-docs-');
        if(!$path)throw new RuntimeException('CA_PACKAGE_TEMP_FAILED');
        try{
            $z=new ZipArchive();
            if($z->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true)throw new RuntimeException('CA_PACKAGE_ZIP_FAILED');
            $size=0;
            try{foreach($files as $name=>$bytes){
                $size+=strlen($bytes);
                if($size>100*1024*1024||!$z->addFromString($name,$bytes))throw new RuntimeException('CA_PACKAGE_SIZE_OR_WRITE_FAILED');
            }}finally{$ok=$z->close();}
            if(!$ok||!($bytes=file_get_contents($path)))throw new RuntimeException('CA_PACKAGE_ZIP_FAILED');
            return ['status'=>'ready','zip'=>$bytes];
        }finally{@unlink($path);}
    }
}
