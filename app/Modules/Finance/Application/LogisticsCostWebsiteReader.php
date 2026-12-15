<?php

namespace App\Modules\Finance\Application;

use App\Modules\Orders\Application\Contracts\WooCommerceOrderGateway;
use App\Modules\Orders\Application\Inbound\WooCommerceOrderNormalizer;
use App\Modules\Orders\Application\WooCommerceStatus;
use Carbon\CarbonImmutable;
use RuntimeException;

/** Bounded direct read. Never writes to Woo or pretends a truncated creation-date scan covers paid dates. */
final class LogisticsCostWebsiteReader
{
    public function __construct(private readonly WooCommerceOrderGateway $gateway,private readonly WooCommerceOrderNormalizer $normalizer,private readonly LogisticsCostErpReader $erp) {}

    public function month(string $month): array
    {
        [$from,$to]=$this->erp->period($month);
        $descriptor=$this->gateway->descriptor();
        if (!$descriptor['configured']) throw new RuntimeException('网站连接未配置。');
        // Use modified_after (already supported by ERP inbound) so older-created orders paid in this month are candidates.
        // Bounded scan is provisional until the exact live provider contract and pagination stability are verified.
        $seen=[];$known=0;$missing=0;$count=0;$pages=0;$maxPages=12;$totalPages=1;$expectedPages=null;$unstable=false;
        for($page=1;$page<=min($maxPages,$totalPages);$page++){
            $response=$this->gateway->fetchOrders(['modified_after'=>$from->subSecond()->toIso8601String(),'dates_are_gmt'=>true,'before'=>$to->subSecond()->toIso8601String(),'status'=>'any','per_page'=>100,'page'=>$page,'orderby'=>'id','order'=>'asc']);
            $totalPages=(int)$response['total_pages']; $pages++;
            $expectedPages??=$totalPages; if($totalPages!==$expectedPages)$unstable=true;
            foreach($response['items'] as $raw){
                $id=(int)($raw['id']??0);
                if(!$id||isset($seen[$id])){$missing++;continue;} $seen[$id]=true;
                $paid=$raw['date_paid_gmt']??null;
                if(!$paid){if(in_array($raw['status']??'',WooCommerceStatus::REVENUE_STATUSES,true))$missing++;continue;}
                $date=CarbonImmutable::parse($paid,'UTC');
                if($date->lt($from)||$date->gte($to))continue;
                $count++;
                try{
                    $f=$this->normalizer->normalize($raw,$descriptor['connection_key'])->settlementEvidence;
                    if(!in_array($f['provider_order_status'],WooCommerceStatus::REVENUE_STATUSES,true)||$f['reconciliation_status']!=='matched'||$f['refund_amount']===null||(bccomp($f['refund_amount'],'0',2)>0&&$f['refund_tax']===null)){$missing++;continue;}
                    $net=bcadd(bcsub(bcsub($f['provider_order_total'],$f['tax_collected'],4),$f['refund_amount'],4),$f['refund_tax']??'0',4);
                    $fen=$this->erp->fen($net,$f['currency']);
                    if($fen===null){$missing++;continue;}$known+=$fen;
                }catch(\InvalidArgumentException $e){$missing++;}
            }
        }
        return ['known_sales_fen'=>$known,'count'=>$count,'missing'=>$missing,'pages'=>$pages,'total_pages'=>$totalPages,'query_complete'=>!$unstable&&$pages===$totalPages&&$missing===0,'complete'=>false,'reason'=>'PAID_DATE_PROVIDER_COVERAGE_UNVERIFIED','connection'=>$descriptor['connection_key'],'observed_at'=>now()->toIso8601String()];
    }
}
