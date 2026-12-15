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
    /** One click: use current source evidence, never require ordinary download preapproval. */
    public function oneClick(int $id,string $kind,Authenticatable $actor):array
    {
        $warnings=[];$review=[];
        if($kind==='carton'){
            // Preserve frozen cached official bytes when present; never generate substitute labels here.
            $row=DB::table('ca_restock_inbounds')->where('order_id',$id)->first();
            if($row&&$row->status==='verified'&&$row->label_source==='official'&&$row->label_sha256){
                [$row,,$proof]=$this->inbounds->labelContext($id);
                $bytes=base64_decode((string)$row->label_pdf_base64,true);
                if(!$bytes||!hash_equals($row->label_sha256,hash('sha256',$bytes)))throw new RuntimeException('CA_LABEL_CACHE_CORRUPT');
                return ['status'=>'ready','bytes'=>$bytes,'review'=>['consignment_no'=>$proof['consignment_no'],'source'=>'official_cache'],'warnings'=>[]];
            }
            [$review,$c,$proof]=$this->inbounds->automaticDocumentContext($id);
            if(!$review['carton_ready'])throw new RuntimeException('CA_DOCUMENT_NOT_APPROVED');
            $bytes=$this->cartons->independent($c,$proof);
            if($bytes===null)return ['status'=>'pending','retry_after'=>30];
            foreach($review['differences'] as $d)$warnings[]='第'.$d['carton'].'箱装箱资料有差异，官方原件已保留';
            return ['status'=>'ready','bytes'=>$bytes,'review'=>$review,'warnings'=>$warnings];
        }
        if($kind==='all')return $this->availablePackage($id,$actor);
        [$review,$proof,$barcodes]=$this->inbounds->catalogDocumentContext($id);
        foreach((array)$review['missing'] as $sku=>$why)$warnings[]=$sku.'：'.$why;
        if(!$review['print_approved'])return ['status'=>'unavailable','reason'=>'CA_SKU_LABEL_APPROVAL_REQUIRED','warnings'=>$warnings,'review'=>$review];
        if(!$review[$kind.'_ready'])return ['status'=>'unavailable','reason'=>'CA_LABEL_WAREHOUSE_BARCODE_UNCONFIRMED','warnings'=>$warnings,'review'=>$review];
        $r=$kind==='sku'?$this->independentSku($proof,$review):$this->independentBlue($id,$barcodes,$actor);
        if($r['status']!=='ready')return $r;
        return ['status'=>'ready','bytes'=>$r['zip'],'review'=>$review,'warnings'=>$warnings,'partial'=>$kind==='sku'&&count((array)$review['missing'])>0];
    }
    private function availablePackage(int $id,Authenticatable $actor):array
    {
        $order=DB::table('independent_restock_orders')->find($id);
        abort_unless($order&&$order->status==='final',409);
        $v=DB::table('independent_restock_versions')->where('order_id',$id)->where('version',2)->first();
        abort_unless($v,409);
        $p=json_decode($v->payload,true,512,JSON_THROW_ON_ERROR);
        $p=\App\Modules\Inventory\Application\IndependentRestock\DocumentSnapshot::completeMissingAddress($p,$order);
        $p['document_date']??=substr((string)$v->created_at,0,10);
        $book=app(\App\Modules\Inventory\Application\IndependentRestock\RestockWorkbook::class)->build($p,2);
        $path=tempnam(sys_get_temp_dir(),'ca-pipl-');if(!$path)throw new RuntimeException('CA_PACKAGE_TEMP_FAILED');
        try{(new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);$pi=file_get_contents($path);if(!$pi)throw new RuntimeException('CA_PI_ARTIFACT_CORRUPT');}
        finally{$book->disconnectWorksheets();@unlink($path);}
        $files=['PI-PL.xlsx'=>$pi];$manifest=['snapshot_hash'=>hash('sha256',$v->payload),'documents'=>['pi_pl'=>['status'=>'ready']]];$warnings=[];
        foreach(['carton'=>'官方箱唛.pdf','sku'=>'仓库SKU标签.zip','blue'=>'蓝标.zip'] as $kind=>$name){
            try{$r=$this->oneClick($id,$kind,$actor);}
            catch(RuntimeException $e){if(!preg_match('/^CA_[A-Z_]+$/D',$e->getMessage()))throw $e;$r=['status'=>'unavailable','reason'=>$e->getMessage()];}
            $entry=array_diff_key($r,['bytes'=>true]);
            if($r['status']==='ready'){$files[$name]=$r['bytes'];$entry['file']=$name;}
            else {
                $label=['carton'=>'官方箱唛','sku'=>'仓库SKU标签','blue'=>'蓝标'][$kind];
                $reason=match($r['reason']??''){
                    'CA_SKU_LABEL_APPROVAL_REQUIRED'=>'尚未完成实物打印验收',
                    'CA_LABEL_WAREHOUSE_BARCODE_UNCONFIRMED'=>'缺少可核实的仓库商品条码',
                    'CA_DOCUMENT_REFERENCE_NOT_FOUND'=>'尚未找到对应仓库入库单',
                    'CA_DOCUMENT_REFERENCE_CONFLICT','CA_INBOUND_QUERY_AMBIGUOUS'=>'仓库单据对应关系待核实',
                    'CA_DOCUMENT_NOT_APPROVED'=>'仓库尚未审核入库单',
                    ''=>'正在生成',
                    default=>'暂不可用（'.$r['reason'].'）',
                };
                $warnings[]=$label.'：'.$reason;
            }
            $warnings=array_merge($warnings,$r['warnings']??[]);
            $manifest['documents'][$kind]=$entry;
        }
        $manifest['partial']=count($files)!==4||count((array)($manifest['documents']['sku']['review']['missing']??[]))>0;
        $manifest['files']=array_map(fn($b)=>hash('sha256',$b),$files);
        $files['manifest.json']=json_encode($manifest,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);
        $files['资料说明.txt']="备货资料包（仅含当前真实可用资料）\r\n".implode("\r\n",array_unique($warnings))."\r\n详情见 manifest.json；缺失或生成中资料可稍后单独下载。";
        return ['status'=>'ready','bytes'=>$this->zip($files)['zip'],'review'=>$manifest,'warnings'=>array_values(array_unique($warnings)),'partial'=>$manifest['partial']];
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
