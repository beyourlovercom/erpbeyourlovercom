<?php
namespace App\Modules\Logistics\Application\Restock;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/** SCM observation only. Never calls inventory activation or writes warehouse stock. */
final class WarehouseReceiptEvidence
{
    public static function tokens(string $s): array {
        return array_values(array_unique(array_filter(preg_split('/\s+/u',strtoupper(trim($s))),fn($v)=>$v!=='')));
    }
    private function canonical(string $sku): string {
        $key=strtoupper(trim($sku));
        $ids=DB::table('products')->whereRaw('UPPER(sku) = ?',[$key])->pluck('id')->all();
        $aliases=DB::table('product_sku_aliases')->where('is_active',true)->whereRaw('UPPER(alias_sku) = ?',[$key])->pluck('product_id')->all();
        $ids=array_values(array_unique([...$ids,...$aliases]));
        if(count($ids)!==1)return $key;
        $actual=DB::table('products')->where('id',$ids[0])->value('sku');
        return $actual?strtoupper(trim($actual)):$key;
    }
    private static function integer(mixed $v): ?int {
        return (is_int($v)&&$v>=0)||(is_string($v)&&preg_match('/^(0|[1-9][0-9]*)$/D',$v))?(int)$v:null;
    }
    public function shipout(array $batch,array $row,string $warehouseId,?string $linkedReference=null): array {
        $ref=(string)($row['inboundOrderNO']??'');
        if($warehouseId===''||$ref===''||($linkedReference!==null?$ref!==$linkedReference:!in_array(strtoupper($ref),self::tokens($batch['tracking']),true))
           ||(string)($row['warehouseId']??'')!==$warehouseId||empty($row['inboundingId']))
            throw new RuntimeException('SCM_INBOUND_IDENTITY_MISMATCH');
        $expected=[];$actual=[];$valid=true;
        foreach($batch['items'] as $item){
            if((int)$item['qty']===0)continue;
            $sku=trim((string)($item['skuMatch']['sku']??''));
            if($sku===''||!in_array($item['skuMatch']['status']??null,['matched','manual'],true)){$valid=false;continue;}
            $k=strtoupper($sku);$expected[$k]=($expected[$k]??0)+(int)$item['qty'];
        }
        foreach($row['inboundItemCount']??[] as $i){
            $sku=$this->canonical((string)($i['omsSku']??''));$qty=self::integer($i['quantity']??null);
            $rec=self::integer($i['receivedQuantity']??null);$ok=self::integer($i['receivedStandardQty']??null);$bad=self::integer($i['receivedBrokenQty']??null);
            if($sku===''||(string)($i['inboundingId']??'')!==(string)$row['inboundingId']||in_array(null,[$qty,$rec,$ok,$bad],true)||$ok+$bad!==$rec||$rec>$qty){$valid=false;continue;}
            $a=$actual[$sku]??['sku'=>$i['omsSku'],'expected'=>0,'received'=>0,'standard'=>0,'damaged'=>0];
            $a['expected']+=$qty;$a['received']+=$rec;$a['standard']+=$ok;$a['damaged']+=$bad;$actual[$sku]=$a;
        }
        $quantities=array_map(fn($a)=>$a['expected'],$actual);ksort($expected);ksort($quantities);
        $valid=$valid&&$expected!==[]&&$expected===$quantities&&array_sum($expected)===(int)$batch['qty']&&(int)($row['inboundingType']??0)===1;
        $receivedBoxes=0;$plannedBoxes=0;$boxValid=!empty($row['receiveCount']);
        foreach($row['receiveCount']??[] as $c){$p=self::integer($c['totalCount']??null);$r=self::integer($c['receivedCount']??null);if($p===null||$r===null||$r>$p){$boxValid=false;continue;}$plannedBoxes+=$p;$receivedBoxes+=$r;}
        $status=(string)($row['status']??'');$put=(int)($row['putStatus']??0);
        $valid=$valid&&in_array($status,['2','4','6'],true)&&in_array($put,[1,2,3],true);
        $received=$valid?array_sum(array_column($actual,'received')):null;
        $damaged=$valid?array_sum(array_column($actual,'damaged')):null;
        $putaway=null;
        if($valid&&$put===1)$putaway=0;
        if($valid&&$put===3&&in_array($status,['4','6'],true)&&$received===(int)$batch['qty']&&$damaged===0&&$boxValid&&$plannedBoxes===(int)$batch['boxes']&&$receivedBoxes===$plannedBoxes)$putaway=$received;
        $warning=!$valid?'仓库单据与 SCM SKU/数量或状态不一致，须复核':($batch['arrived']!==''&&$received===0?'Excel 已派送，但仓库接口仍实收 0 件，请核对签收与入库单':'');
        return ['kind'=>$valid?'provider_match':'conflict','provider'=>'ShipOut / MorePlus','reference'=>$ref,'providerId'=>(string)$row['inboundingId'],'warehouseId'=>$warehouseId,
            'status'=>['1'=>'草稿','2'=>'待入库','4'=>'入库接收中','5'=>'取消','6'=>'完结','7'=>'删除'][$status]??'未知',
            'putStatus'=>[1=>'未上架',2=>'部分上架',3=>'全部上架'][$put]??'未知','received'=>$received,'putaway'=>$putaway,'providerReportedReceived'=>array_sum(array_column($actual,'received')),'providerReportedExpected'=>array_sum(array_column($actual,'expected')),'damaged'=>$damaged,'lastReceiveTime'=>$row['lastReceiveTime']??null,
            'plannedBoxes'=>$boxValid?$plannedBoxes:null,'receivedBoxes'=>$boxValid?$receivedBoxes:null,'items'=>array_values($actual),'warning'=>$warning,
            'basis'=>'精确仓库 ID + 入库单号 + 逐 SKU 计划数量；上架数量仅在全部箱子上架且标品全收时按全批数量确认，不伪造上架时间。'];
    }
    public function xlwms(array $batch,array $row,string $warehouse,string $reference): array {
        if(($row['inboundOrderNo']??null)!==$reference||($row['whCode']??null)!==$warehouse)throw new RuntimeException('SCM_XLWMS_IDENTITY_MISMATCH');
        $expected=[];$actual=[];$valid=true;
        foreach($batch['items'] as $i){
            if($i['qty']<=0)continue;
            $k=strtoupper(trim((string)($i['skuMatch']['sku']??'')));
            if($k===''||!in_array($i['skuMatch']['status']??null,['matched','manual'],true))$valid=false;
            $expected[$k]=($expected[$k]??0)+(int)$i['qty'];
        }
        foreach($row['inboundSkuVOList']??[] as $i){
            $rawSku=trim((string)($i['sku']??''));$k=$this->canonical($rawSku);$qty=self::integer($i['quantity']??null);$rec=self::integer($i['receivedQuantity']??null);$good=self::integer($i['goodQuantity']??null);$bad=self::integer($i['badQuantity']??null);
            if($k===''||in_array(null,[$qty,$rec,$good,$bad],true)||$rec>$qty||$good+$bad!==$rec){$valid=false;continue;}
            $a=$actual[$k]??['sku'=>$i['sku'],'canonicalSku'=>$k,'expected'=>0,'received'=>0,'standard'=>0,'damaged'=>0];
            $a['expected']+=$qty;$a['received']+=$rec;$a['standard']+=$good;$a['damaged']+=$bad;$actual[$k]=$a;
        }
        $plan=array_map(fn($i)=>$i['expected'],$actual);ksort($plan);ksort($expected);
        $status=(int)($row['status']??0);
        $valid=$valid&&$expected!==[]&&$plan===$expected&&array_sum($expected)===$batch['qty']&&(int)($row['inboundType']??0)===1&&in_array($status,[1,2,3,4],true);
        $received=$valid?array_sum(array_column($actual,'received')):null;$damaged=$valid?array_sum(array_column($actual,'damaged')):null;
        $shelf=trim((string)($row['shelfEndTime']??''));$receiveTime=trim((string)($row['receivedEndTime']??''));
        $putaway=null;
        if($valid&&$received===0&&$shelf==='')$putaway=0;
        if($valid&&$status===4&&$shelf!==''&&$receiveTime!==''&&$received===$batch['qty']&&$damaged===0)$putaway=$received;
        $diff=[];
        foreach(array_unique([...array_keys($expected),...array_keys($plan)]) as $k)if(($expected[$k]??0)!==($plan[$k]??0))$diff[]=$k.'：SCM '.($expected[$k]??0).' / 仓库 '.($plan[$k]??0);
        $warning=!$valid?'逐 SKU / 数量或状态待复核：'.implode('；',$diff):($batch['arrived']!==''&&$received===0?'物流已派送，仓库实收 0 件':'');
        return ['kind'=>$valid?'provider_match':'conflict','provider'=>'XLWMS / '.$warehouse,'reference'=>$reference,'warehouseId'=>$warehouse,
            'status'=>'仓库状态 '.$status,'putStatus'=>$shelf!==''?'已记录上架完成时间':($received===0?'未收货':'上架数量待核验'),
            'received'=>$received,'putaway'=>$putaway,'providerReportedReceived'=>array_sum(array_column($actual,'received')),'providerReportedExpected'=>array_sum(array_column($actual,'expected')),'damaged'=>$damaged,'lastReceiveTime'=>$receiveTime?:null,'shelfEndTime'=>$shelf?:null,
            'items'=>array_values($actual),'warning'=>$warning,'basis'=>'精确仓库编码、入库单号及逐 SKU 数量；只有完整实收、无破损且返回上架完成时间才确认全批上架。'];
    }

    public function erp(array $batch,array $row,array $items): array {
        $expected=[];$actual=[];$issues=[];
        foreach($batch['items'] as $i)if($i['qty']>0){$s=$i['skuMatch']['sku']??'';$k=strtoupper($s);$expected[$k]=($expected[$k]??0)+$i['qty'];}
        foreach($items as $i){$k=strtoupper((string)$i['sku']);$actual[$k]=($actual[$k]??0)+(int)$i['quantity'];if(strtoupper((string)$i['canonical_sku'])!==$k)$issues[]=$i['canonical_sku'].' → 主数据 '.$i['sku'];}
        ksort($expected);ksort($actual);
        foreach(array_unique([...array_keys($expected),...array_keys($actual)]) as $k)if(($expected[$k]??0)!==($actual[$k]??0))$issues[]=$k.'：SCM '.($expected[$k]??0).' / ERP '.($actual[$k]??0);
        return ['kind'=>$issues?'erp_conflict':'erp_reference','provider'=>'ERP1 既有入库记录（非仓库 API）','reference'=>$row['reference'],'providerId'=>(string)$row['id'],'status'=>$row['status'],'received'=>null,'putaway'=>null,'lastReceiveTime'=>$row['received_on'],'items'=>[],'warning'=>implode('；',$issues),'basis'=>'ERP 内部入库单状态及原始数量，仅作交叉核对，不能冒充供应商实际收货/上架凭证。'];
    }
    public function store(string $batchId,string $source,string $ref,array $payload,string $checkedAt): void {
        $json=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $stamp=\Illuminate\Support\Carbon::parse($checkedAt)->utc()->format('Y-m-d H:i:s');
        DB::table('scm_warehouse_read_evidence')->insertOrIgnore(['batch_id'=>$batchId,'source'=>$source,'reference'=>$ref,'fingerprint'=>hash('sha256',$json.'|'.$stamp),'payload'=>$json,'checked_at'=>$stamp]);
    }
    /** Revalidate stored proof against current SCM SKU identity after any later mapping change. */
    public function forBatch(array $batch,array $observations,?array $link=null): array {
        $expected=[];
        foreach($batch['items'] as $i){
            if((int)$i['qty']===0)continue;
            $k=strtoupper(trim((string)($i['skuMatch']['sku']??'')));
            $expected[$k]=($expected[$k]??0)+(int)$i['qty'];
        }
        ksort($expected);
        foreach($observations as &$e){
            if(($e['kind']??'')!=='provider_match')continue;
            $actual=[];
            foreach($e['items']??[] as $i){
                $k=$this->canonical((string)$i['sku']);
                $actual[$k]=($actual[$k]??0)+(int)$i['expected'];
            }
            ksort($actual);
            $sourceWarehouse=$e['linkedWarehouse']??(['1265864414750314497'=>'US-LA','Yangfan'=>'US-SM','Hannover'=>'DE','US01'=>'US-NY'][$e['warehouseId']??'']??null);
            if($actual!==$expected||isset($expected[''])||($link?($link['reference']!==$e['reference']||$sourceWarehouse!==$link['warehouse']):!in_array(strtoupper($e['reference']),self::tokens($batch['tracking']),true))){
                $e['kind']='conflict';$e['received']=null;$e['putaway']=null;
                $e['warning']='当前 SCM SKU 或运单关联已变化，原仓库凭证需重新核验。';
            }
        }
        unset($e);
        return $observations;
    }

    public function projections(): array {
        $result=[];
        foreach(DB::table('scm_warehouse_read_evidence')->orderByDesc('checked_at')->orderByDesc('id')->get() as $r){
            $key=$r->source.'|'.$r->reference;
            if(isset($result[$r->batch_id][$key]))continue;
            $result[$r->batch_id][$key]=[...json_decode($r->payload,true,512,JSON_THROW_ON_ERROR),'checkedAt'=>$r->checked_at.' UTC'];
        }
        return array_map('array_values',$result);
    }
}
