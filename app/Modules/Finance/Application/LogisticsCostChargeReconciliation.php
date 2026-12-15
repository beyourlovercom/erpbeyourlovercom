<?php
namespace App\Modules\Finance\Application;

/** Matched fee evidence is useful even when monthly totals are not comparable.
 * Multiple lines for the same tracking/category remain review-only. */
final class LogisticsCostChargeReconciliation
{
    private function key(array $row):?string
    {
        if(($row['source']??null)==='excluded_department')return null;
        $type=$row['fee_type']??null;
        if(!in_array($type,['shipping','handling'],true))return null;
        $tracking=array_values(array_unique(array_filter(array_map(fn($t)=>strtoupper(trim((string)$t)),$row['tracking']??[]))));
        if(count($tracking)!==1||!preg_match('/^[A-Z0-9._-]{5,100}$/D',$tracking[0]))return null;
        return $tracking[0].':'.$type;
    }

    public function compare(array $erp,array $bill):array
    {
        $index=function(array $rows):array{
            $result=[];
            foreach($rows as $row){$key=$this->key($row);if($key!==null)$result[$key][]=$row;}
            return $result;
        };
        $a=$index($erp);$b=$index($bill);$out=[];$ambiguous=0;$conflicts=0;
        foreach(array_intersect(array_keys($a),array_keys($b)) as $key){
            if(count($a[$key])!==1||count($b[$key])!==1){$ambiguous++;continue;}
            $x=$a[$key][0];$y=$b[$key][0];
            // A charge match is not a license to resolve ownership conflicts or combine months.
            if(($x['identity_verified']??false)!==true||($y['identity_verified']??false)!==true||!in_array($x['type']??null,['customer','kol'],true)||!is_int($x['amount_fen']??null)||!is_int($y['amount_fen']??null)||in_array($y['source']??null,['duplicate_review','identity_review'],true)||$x['type']!==$y['type']||empty($x['order'])||empty($y['order'])||strcasecmp(trim($x['order']),trim($y['order']))!==0){$conflicts++;continue;}
            $out[]=['tracking'=>$x['tracking'][0],'fee_type'=>$x['fee_type'],'order'=>$x['order'],'erp_date'=>$x['date']??null,'bill_date'=>$y['date']??null,
                'erp_fen'=>$x['amount_fen'],'bill_fen'=>$y['amount_fen'],'difference_fen'=>$y['amount_fen']-$x['amount_fen'],'bill_source'=>$y['source']??null];
        }
        return ['rows'=>$out,'matched'=>count($out),'ambiguous'=>$ambiguous,'conflicts'=>$conflicts];
    }
    /**
     * Source B is independently priced, but its physical coverage must reconcile
     * against the ERP shipment cohort before a monthly total can be certified.
     * A missing ERP fee does not invalidate a unique B charge. An extra or
     * missing charge, unknown owner, multi-tracking line, or period ambiguity does.
     */
    public function coverage(array $erp,array $bill,string $month,bool $physicalCoverage,bool $declaredMonth,array $issues):array
    {
        $reason=[];
        if(!$physicalCoverage)$reason[]='PHYSICAL_COHORT_INCOMPLETE';
        if(!$declaredMonth)$reason[]='DOMESTIC_BILL_PERIOD_UNVERIFIED';
        if($issues!==[])$reason[]='UNRESOLVED_BILL_EXCEPTIONS';
        $build=function(array $rows,bool $isBill)use($month,&$reason):array{
            $result=[];
            foreach($rows as $row){
                if(($row['source']??null)==='excluded_department')continue;
                $type=$row['type']??null;
                if($type==='other')continue;
                $key=$this->key($row);
                if(!$key||($row['identity_verified']??false)!==true||!in_array($type,['customer','kol'],true)||empty($row['order'])||substr((string)($row['date']??''),0,7)!==$month
                    ||($isBill&&(!is_int($row['amount_fen']??null)||in_array($row['source']??null,['duplicate_review','identity_review'],true)))){
                    $reason[]='CHARGE_IDENTITY_OR_PERIOD_UNVERIFIED';continue;
                }
                if(isset($result[$key])){$reason[]='AMBIGUOUS_CHARGE';continue;}
                $result[$key]=$row;
            }
            return $result;
        };
        $a=$build($erp,false);$b=$build($bill,true);
        if($a===[]||array_diff_key($a,$b)!==[]||array_diff_key($b,$a)!==[])$reason[]='CHARGE_COVERAGE_DIFFERENCE';
        foreach(array_intersect_key($a,$b) as $key=>$row){
            $other=$b[$key];
            if($row['type']!==$other['type']||strcasecmp(trim($row['order']),trim($other['order']))!==0)$reason[]='CHARGE_OWNER_CONFLICT';
            if(($other['source']??null)==='warehouse_applied_bill'&&($row['warehouse']??null)!==($other['warehouse']??null))$reason[]='WAREHOUSE_CONFLICT';
            if(($other['source']??null)==='uploaded_bill'&&($row['date']??null)!==($other['date']??null))$reason[]='SHIPPED_DATE_CONFLICT';
        }
        return ['complete'=>$reason===[],'reasons'=>array_values(array_unique($reason)),'erp_charge_count'=>count($a),'bill_charge_count'=>count($b)];
    }
}
