<?php
namespace Tests\Unit\Finance;
use App\Modules\Finance\Application\{DomesticBillClassification,BillingManagerArchive,BillingManagerFeePreview};
use PHPUnit\Framework\TestCase;
final class DomesticBillClassificationTest extends TestCase
{
    public function test_classifies_source_codes_without_creating_order_and_preserves_conflicts():void
    {
        $svc=(new \ReflectionClass(DomesticBillClassification::class))->newInstanceWithoutConstructor();
        $row=fn($id,$ref,$track,$amount,$kind='fulfillment')=>['id'=>$id,'order'=>$ref,'tracking'=>[$track],'amount_fen'=>$amount,'kind'=>$kind,'channel'=>'4PX','date'=>'2026-11-01','fee_type'=>'shipping','original_amount'=>(string)($amount/100)];
        $o=(object)['id'=>1,'order_kind'=>'customer','deleted_at'=>null,'fulfillment_parent_id'=>null];
        $refs=['exact:C1-007'=>[1=>true],'exact:KOL3-007'=>[1=>true]];
        $p=['rows'=>[$row('1','C1-007','4PX1',1000),$row('2','KOL2-007','4PX2',2000),$row('3','KOL3-007','4PX3',3000),$row('4','12345','4PX4',4000),$row('5','','T5',5000,'sea')],'issues'=>[],'warnings'=>[]];
        $r=$svc->classify($p,$refs,[1=>$o],[],5);
        self::assertSame(15000,$r['total_fen']);self::assertSame(1000,$r['customer_fen']);self::assertSame(2000,$r['kol_fen']);self::assertSame(7000,$r['unassigned_fen']);self::assertSame(5000,$r['independent_fen']);self::assertSame(2000,$r['source_kol_fen']);self::assertFalse($r['complete']);
    }
}
