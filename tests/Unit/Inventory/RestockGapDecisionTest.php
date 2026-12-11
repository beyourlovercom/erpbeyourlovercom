<?php

namespace Tests\Unit\Inventory;

use App\Modules\Inventory\Application\RestockGapDecision;
use PHPUnit\Framework\TestCase;

final class RestockGapDecisionTest extends TestCase
{
    private function snapshot(): array
    {
        return ['data_valid'=>true,'has_gap'=>true,'timing_uncertain'=>false,
            'first_gap_on'=>'2026-12-31','shortfall_qty'=>90,
            'batches'=>['sea'=>['quantity'=>300,'expected_sellable_on'=>'2027-01-30']]];
    }

    private function accepted(): array
    {
        return $this->snapshot()+['accepted_on'=>'2026-12-11','review_on'=>'2027-01-23'];
    }

    public function test_first_warning_and_fifty_day_silence(): void
    {
        $p = new RestockGapDecision();
        self::assertSame('new_risk',$p->evaluate($this->snapshot(),null,'2026-12-11')['reason']);
        for ($i=0;$i<43;$i++) {
            $date=(new \DateTimeImmutable('2026-12-11'))->modify("+$i days")->format('Y-m-d');
            $current=$this->snapshot();
            $current['shortfall_qty']=max(0,90-max(0,$i-20)*3);
            self::assertSame('following',$p->evaluate($current,$this->accepted(),$date)['state']);
        }
    }

    public function test_cumulative_delay_against_accepted_baseline(): void
    {
        $p=new RestockGapDecision();$c=$this->snapshot();
        $c['batches']['sea']['expected_sellable_on']='2027-02-01';
        self::assertSame('following',$p->evaluate($c,$this->accepted(),'2026-12-15')['state']);
        $c['batches']['sea']['expected_sellable_on']='2027-02-02';
        self::assertSame('eta_delayed',$p->evaluate($c,$this->accepted(),'2026-12-16')['reason']);
    }

    public function test_review_once_after_reconfirmation(): void
    {
        $p=new RestockGapDecision();$a=$this->accepted();
        self::assertSame('scheduled_review',$p->evaluate($this->snapshot(),$a,'2027-01-23')['reason']);
        $a['review_completed']=true;
        self::assertSame('following',$p->evaluate($this->snapshot(),$a,'2027-01-24')['state']);
    }

    public function test_missing_supply_and_verified_partial_putaway(): void
    {
        $p=new RestockGapDecision();$c=$this->snapshot();
        $c['batches']['sea']['quantity']=200;
        $c['batches']['sea']['verified_putaway_qty']=100;
        self::assertSame('following',$p->evaluate($c,$this->accepted(),'2026-12-20')['state']);
        unset($c['batches']['sea']);
        self::assertSame('supply_missing',$p->evaluate($c,$this->accepted(),'2026-12-20')['reason']);
    }

    public function test_large_shortage_and_unknown_eta(): void
    {
        $p=new RestockGapDecision();$c=$this->snapshot();
        $c['shortfall_qty']=108;
        self::assertSame('shortfall_increased',$p->evaluate($c,$this->accepted(),'2026-12-20')['reason']);
        $c['batches']['sea']['expected_sellable_on']=null;
        self::assertSame('eta_lost',$p->evaluate($c,$this->accepted(),'2026-12-20')['reason']);
    }

    public function test_overdue_only_until_reaccepted(): void
    {
        $p=new RestockGapDecision();$a=$this->accepted();$a['review_completed']=true;
        self::assertSame('putaway_overdue',$p->evaluate($this->snapshot(),$a,'2027-01-30')['reason']);
        $a['accepted_on']='2027-01-30';
        self::assertSame('following',$p->evaluate($this->snapshot(),$a,'2027-01-31')['state']);
    }

    public function test_normal_preparation_to_split_transport_is_quiet(): void
    {
        $p=new RestockGapDecision();$a=$this->accepted();
        $a['batches']=['order:7'=>['kind'=>'preparing','order_id'=>7,'quantity'=>300,'expected_sellable_on'=>'2027-01-30']];
        $c=$this->snapshot();
        $c['batches']=[
            'scm:a'=>['kind'=>'transit','order_id'=>7,'quantity'=>120,'expected_sellable_on'=>'2027-01-30'],
            'scm:b'=>['kind'=>'transit','order_id'=>7,'quantity'=>180,'expected_sellable_on'=>'2027-01-30'],
        ];
        self::assertSame('following',$p->evaluate($c,$a,'2026-12-20')['state']);
        $c['batches']['scm:b']['quantity']=100;
        self::assertSame('supply_missing',$p->evaluate($c,$a,'2026-12-20')['reason']);
    }

    public function test_unaccepted_early_stockout_reopens(): void
    {
        $c=$this->snapshot();$c['available']=0;
        self::assertSame('unexpected_stockout',(new RestockGapDecision())->evaluate($c,$this->accepted(),'2026-12-30')['reason']);
    }

    public function test_resolution_and_invalid_data(): void
    {
        $p=new RestockGapDecision();$c=$this->snapshot();$c['has_gap']=false;
        self::assertSame('resolved',$p->evaluate($c,$this->accepted(),'2027-01-30')['state']);
        $c['data_valid']=false;
        self::assertSame('data_unverified',$p->evaluate($c,$this->accepted(),'2027-01-30')['reason']);
    }
}
