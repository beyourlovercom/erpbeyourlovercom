<?php
namespace Tests\Unit\Finance;

use App\Modules\Finance\Application\LogisticsCostChargeReconciliation;
use PHPUnit\Framework\TestCase;

final class LogisticsCostChargeReconciliationTest extends TestCase
{
    private function row(array $overrides=[]):array{
        return $overrides+['identity_verified'=>true,'tracking'=>['4PXTEST01'],'order'=>'C123-007','type'=>'customer','fee_type'=>'shipping','amount_fen'=>10000,'date'=>'2026-11-12','source'=>'confirmed_bill'];
    }
    public function test_matched_fee_difference_is_not_a_monthly_total():void{
        $s=new LogisticsCostChargeReconciliation;
        $out=$s->compare([$this->row()],[$this->row(['amount_fen'=>10500,'date'=>'2026-11-15','source'=>'uploaded_bill'])]);
        self::assertSame(1,$out['matched']);
        self::assertSame(500,$out['rows'][0]['difference_fen']);
        self::assertSame('2026-11-12',$out['rows'][0]['erp_date']);
        self::assertSame('2026-11-15',$out['rows'][0]['bill_date']);
    }
    public function test_conflicts_and_multiple_fee_lines_never_confirm():void{
        $s=new LogisticsCostChargeReconciliation;
        $out=$s->compare([$this->row()],[$this->row(['order'=>'C999-007'])]);
        self::assertSame(0,$out['matched']);self::assertSame(1,$out['conflicts']);
        $out=$s->compare([$this->row()],[$this->row(),$this->row(['identity_verified'=>false,'amount_fen'=>null])]);
        self::assertSame(0,$out['matched']);self::assertSame(1,$out['ambiguous']);
        $out=$s->compare([$this->row()],[$this->row(['fee_type'=>'handling'])]);
        self::assertSame(0,$out['matched']);
    }
    public function test_bill_can_cover_a_complete_physical_cohort_independently_of_erp_fee():void{
        $s=new LogisticsCostChargeReconciliation;
        $a=$this->row(['amount_fen'=>null]);$b=$this->row(['source'=>'uploaded_bill']);
        self::assertTrue($s->coverage([$a],[$b],'2026-11',true,true,[])['complete']);
        self::assertFalse($s->coverage([$a],[],'2026-11',true,true,[])['complete']);
        self::assertFalse($s->coverage([$a],[$b],'2026-11',false,true,[])['complete']);
        self::assertFalse($s->coverage([$a],[$b],'2026-11',true,false,[])['complete']);
        self::assertFalse($s->coverage([$a],[$this->row(['source'=>'uploaded_bill','date'=>'2026-11-13'])],'2026-11',true,true,[])['complete']);
        self::assertFalse($s->coverage([$a],[$b,$b],'2026-11',true,true,[])['complete']);
    }
}
