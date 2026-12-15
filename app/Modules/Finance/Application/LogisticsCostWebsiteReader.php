<?php

namespace App\Modules\Finance\Application;

use App\Modules\Orders\Application\Contracts\WooCommerceOrderGateway;
use App\Modules\Orders\Application\Contracts\WooCommerceOrderRefundGateway;
use App\Modules\Orders\Application\WooCommerceStatus;
use Carbon\CarbonImmutable;
use RuntimeException;

/** Paid-date cohort, current refund state. No Woo or accounting mutations. */
final class LogisticsCostWebsiteReader
{
    public function __construct(private readonly WooCommerceOrderGateway $gateway,private readonly WooCommerceOrderRefundGateway $refunds,private readonly LogisticsCostErpReader $erp) {}

    private function money(mixed $v):?string
    {
        return is_scalar($v)&&preg_match('/^-?\d{1,12}(?:\.\d{1,6})?$/D',(string)$v)?(string)$v:null;
    }

    private function refundTax(int $orderId,array $expected):?string
    {
        $seen=[];$tax='0';$pages=1;$expectedTotal=null;
        for($page=1;$page<=min($pages,10);$page++){
            $r=$this->refunds->fetchRefunds($orderId,['per_page'=>100,'page'=>$page,'_fields'=>'id,amount,total_tax,line_items,shipping_lines,fee_lines']);
            if(!$this->pageVerified($r,$page,100,$expectedTotal))return null;
            if($page>1&&$pages!==(int)$r['total_pages'])return null;
            $pages=(int)$r['total_pages'];if($pages>10)return null;
            foreach($r['items'] as $x){
                $id=(int)($x['id']??0);$amount=$this->money($x['amount']??null);
                if(!$id||isset($seen[$id])||!isset($expected[$id])||$amount===null||bccomp(ltrim($amount,'-'),$expected[$id],4)!==0)return null;
                $seen[$id]=true;
                // Tax components can be signed; refund values are normalized as magnitudes.
                $t=$this->money($x['total_tax']??null);
                if($t===null){
                    $t='0';
                    foreach(['line_items','shipping_lines','fee_lines'] as $key){
                        if(!array_key_exists($key,$x)||!is_array($x[$key]))return null;
                        foreach($x[$key] as $line){
                            $v=$this->money($line['total_tax']??null);if($v===null)return null;
                            $t=bcadd($t,ltrim($v,'-'),4);
                        }
                    }
                }
                $tax=bcadd($tax,ltrim($t,'-'),4);
            }
        }
        return count($seen)===count($expected)&&count($seen)===$expectedTotal?$tax:null;
    }

    private function pageVerified(array $r,int $page,int $limit,?int &$expectedTotal):bool
    {
        $p=$r['pagination']??[];
        if(($p['verified']??false)!==true||!is_int($p['total']??null)||!is_int($p['pages']??null)||!is_array($r['items']??null)||!array_is_list($r['items']))return false;
        $total=$p['total'];$pages=$p['pages'];
        if($total<0||$pages<0||($total===0?!in_array($pages,[0,1],true):$pages!==(int)ceil($total/$limit)))return false;
        if($expectedTotal!==null&&$expectedTotal!==$total)return false;
        $expectedTotal=$total;
        return count($r['items'])===min($limit,max(0,$total-($page-1)*$limit)) && (int)($r['total_pages']??-1)===max(1,$pages);
    }

    /** The paid timestamp and gross/tax/refund facts are independent of current order state. */
    public function assess(array $raw):array
    {
        $id=(int)($raw['id']??0);$gross=$this->money($raw['total']??null);$tax=$this->money($raw['total_tax']??null);
        $currency=strtoupper((string)($raw['currency']??''));
        if(!$id||$gross===null||$tax===null||bccomp($tax,'0',4)<0||bccomp($gross,$tax,4)<0||!preg_match('/^[A-Z]{3}$/D',$currency)||!isset($raw['refunds'])||!is_array($raw['refunds']))return ['net'=>null,'reason'=>'SETTLEMENT_INCOMPLETE'];
        $refund='0';$expected=[];
        foreach($raw['refunds'] as $r){
            $rid=(int)($r['id']??0);$v=$this->money($r['total']??null);
            if(!$rid||isset($expected[$rid])||$v===null)return ['net'=>null,'reason'=>'REFUND_IDENTITY_INCOMPLETE'];
            $expected[$rid]=ltrim($v,'-');$refund=bcadd($refund,$expected[$rid],4);
        }
        $refundTax='0';
        if($expected!==[]&&bccomp($tax,'0',4)>0){
            $refundTax=$this->refundTax($id,$expected);
            if($refundTax===null||bccomp($refundTax,$tax,4)>0||bccomp($refundTax,$refund,4)>0)return ['net'=>null,'reason'=>'REFUND_TAX_INCOMPLETE'];
        }
        $net=bcadd(bcsub(bcsub($gross,$tax,4),$refund,4),$refundTax,4);
        return ['net'=>$net,'currency'=>$currency,'reason'=>in_array($raw['status']??'',WooCommerceStatus::REVENUE_STATUSES,true)?null:'PAID_STATUS_REVIEW'];
    }

    public function month(string $month):array
    {
        [$from,$to]=$this->erp->period($month);
        $descriptor=$this->gateway->descriptor();
        if(!$descriptor['configured'])throw new RuntimeException('网站连接未配置。');
        // A paid date cannot precede creation or follow modification in a valid Woo order.
        // Query all candidates modified since the start, created before the end; later updates
        // remain visible so refunds are assessed as of observation, not as a cash-flow month.
        $seen=[];$native=[];$missing=0;$count=0;$pages=0;$maxPages=25;$totalPages=1;$expectedPages=null;$expectedTotal=null;$unstable=false;$reviews=[];
        for($page=1;$page<=min($maxPages,$totalPages);$page++){
            $response=$this->gateway->fetchOrders(['modified_after'=>$from->subSecond()->toIso8601String(),'dates_are_gmt'=>true,'before'=>$to->subSecond()->toIso8601String(),'status'=>'any','per_page'=>100,'page'=>$page,'orderby'=>'id','order'=>'asc','_fields'=>'id,parent_id,status,currency,date_created_gmt,date_modified_gmt,date_paid_gmt,total,total_tax,refunds']);
            if(!$this->pageVerified($response,$page,100,$expectedTotal))$unstable=true;
            $totalPages=(int)$response['total_pages'];$pages++;
            $expectedPages??=$totalPages;if($totalPages!==$expectedPages)$unstable=true;
            foreach($response['items'] as $raw){
                $id=(int)($raw['id']??0);
                if(!$id||isset($seen[$id])){$unstable=true;continue;}$seen[$id]=true;
                $paid=$raw['date_paid_gmt']??null;
                if(!$paid){if(in_array($raw['status']??'',WooCommerceStatus::REVENUE_STATUSES,true)){$reviews[]=['id'=>$id,'reason'=>'PAID_DATE_MISSING'];$missing++;}continue;}
                $date=CarbonImmutable::parse($paid,'UTC');
                if($date->lt($from)||$date->gte($to))continue;
                $count++;
                $created=$raw['date_created_gmt']??null;$modified=$raw['date_modified_gmt']??null;
                if(!$created||!$modified||CarbonImmutable::parse($created,'UTC')->gt($date)||CarbonImmutable::parse($modified,'UTC')->lt($date)||($raw['parent_id']??0)!=0){$missing++;$reviews[]=['id'=>$id,'reason'=>'PAID_DATE_LINEAGE_REVIEW'];continue;}
                $a=$this->assess($raw);
                if($a['reason']!==null){$missing++;$reviews[]=['id'=>$id,'reason'=>$a['reason']];}
                if($a['net']===null)continue;
                $c=$a['currency'];$native[$c]=bcadd($native[$c]??'0',$a['net'],4);
            }
        }
        $known=0;$missingFx=[];$fxEvidence=[];
        foreach($native as $currency=>$amount){$fx=$this->erp->strictFx($currency);if($fx===null){$missingFx[]=$currency;continue;}$fxEvidence[$currency]=$fx;$known+=(int)DecimalMoney::round(bcmul(bcmul($amount,$fx['rate'],8),'100',8),0);}
        $queryComplete=!$unstable&&$pages===$totalPages&&$expectedTotal!==null&&count($seen)===$expectedTotal;
        $complete=$queryComplete&&$missing===0&&$missingFx===[];
        return ['known_sales_fen'=>$known,'native_net'=>$native,'count'=>$count,'missing'=>$missing,'missing_fx'=>$missingFx,'fx_evidence'=>$fxEvidence,'reviews'=>$reviews,'pages'=>$pages,'total_pages'=>$totalPages,'candidate_count'=>count($seen),'query_complete'=>$queryComplete,'pagination_verified'=>$queryComplete,'expected_candidates'=>$expectedTotal,'complete'=>$complete,'reason'=>$complete?'PAID_COHORT_RECONCILED':'PAID_COHORT_REVIEW','date_basis'=>'paid_at Asia/Shanghai; current refunds as observed','connection'=>$descriptor['connection_key'],'observed_at'=>now()->toIso8601String()];
    }
}
