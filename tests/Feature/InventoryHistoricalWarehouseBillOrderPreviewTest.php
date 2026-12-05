<?php

namespace Tests\Feature;

use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\WarehouseCost\HistoricalWarehouseBillOrderPreview;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Logistics\Infrastructure\Models\Shipment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class InventoryHistoricalWarehouseBillOrderPreviewTest extends TestCase
{
    use RefreshDatabase;

    private function order(string $ref, string $kind='customer'): Order
    {
        return Order::query()->create(['internal_order_number'=>$ref,'erp_order_id'=>$ref,'source_type'=>'manual','order_kind'=>$kind,'order_date'=>'2026-09-01','order_status'=>'shipped','currency'=>'USD']);
    }

    private function bill(array $lines,string $checksum='a',string $invoice='BL#TEST'): array
    {
        $rows=[];
        foreach($lines as $i=>[$ref,$tracking,$category,$amount]){
            $rows[]=['source_order_reference'=>$ref,'tracking_number'=>$tracking,'category'=>$category,'charge_amount'=>$amount,'transaction_number'=>'TR#'.$i,'source_sheet'=>'Original','source_row_number'=>$i+2,'charged_on'=>'2026-09-02','row_hash'=>hash('sha256',$checksum.':'.$i)];
        }
        return ['provider'=>'speeda-us-ny','warehouse_id'=>Warehouse::query()->where('code','US-NY')->firstOrFail()->id,'source_checksum'=>str_repeat($checksum,64),'invoice_number'=>$invoice,'currency'=>'USD','rows'=>$rows];
    }

    public function test_unique_order_reference_without_shipment_is_evidence_only(): void
    {
        $order=$this->order('007-0901-c12345');
        $bill=$this->bill([['C12345-007','T12345','shipping','8.2500'],['C12345-007','T12345','parcel_outbound','1.2500']]);
        $service=app(HistoricalWarehouseBillOrderPreview::class);
        $result=$service->preview([$bill]);$g=$result['groups'][0];
        $this->assertSame('order_only',$g['match_status']);
        $this->assertSame($order->id,$g['order_id']);
        $this->assertNull($g['shipment_id']);
        $this->assertSame('9.5000',$g['known_charge_total']);
        $this->assertFalse($g['eligible_for_posting']);
        $this->assertSame($result['plan_checksum'],$service->preview([$bill])['plan_checksum']);
        $this->assertDatabaseCount('shipments',0);
        $this->assertDatabaseCount('order_cost_entries',0);
        $this->assertDatabaseCount('warehouse_bill_import_batches',0);
    }

    public function test_suffix_does_not_fall_back_to_root_and_conflicts_are_reviewed(): void
    {
        $order=$this->order('007-0901-c12345');
        $other=$this->order('007-0901-c23456');
        $other->shipment()->save(new Shipment(['shipment_status'=>'shipped','warehouse_id'=>Warehouse::query()->where('code','US-NY')->firstOrFail()->id,'tracking_number'=>'T23456','shipped_at'=>'2026-09-02']));
        $bill=$this->bill([['C12345-007A','T99999','shipping','8.2500'],['C12345-007','T23456','shipping','8.2500']]);
        $result=collect(app(HistoricalWarehouseBillOrderPreview::class)->preview([$bill])['groups'])->keyBy('tracking');
        $this->assertSame('unmatched',$result['T99999']['match_status']);
        $this->assertSame('reference_tracking_conflict',$result['T23456']['reason']);
        $this->assertFalse($result['T23456']['eligible_for_posting']);
        $this->assertDatabaseCount('order_cost_entries',0);
    }

    public function test_exact_tracking_resolves_child_when_bill_names_parent_but_not_sibling(): void
    {
        $root=$this->order('007-0901-c34567');
        $a=$this->order('007-0901-c34567A','fulfillment_derived');
        $b=$this->order('007-0901-c34567B','fulfillment_derived');
        $a->update(['fulfillment_parent_id'=>$root->id,'fulfillment_suffix'=>'A','fulfillment_role'=>'original']);
        $b->update(['fulfillment_parent_id'=>$root->id,'fulfillment_suffix'=>'B','fulfillment_role'=>'original']);
        $warehouse=Warehouse::query()->where('code','US-NY')->firstOrFail();
        $sa=$a->shipment()->save(new Shipment(['shipment_status'=>'shipped','warehouse_id'=>$warehouse->id,'tracking_number'=>'TRACK-A','shipped_at'=>'2026-09-02']));
        $b->shipment()->save(new Shipment(['shipment_status'=>'shipped','warehouse_id'=>$warehouse->id,'tracking_number'=>'TRACK-B','shipped_at'=>'2026-09-02']));
        $bill=$this->bill([['C34567-007','TRACK-A','shipping','8.2500'],['C34567-007A','TRACK-B','shipping','7.0000']]);
        $groups=collect(app(HistoricalWarehouseBillOrderPreview::class)->preview([$bill])['groups'])->keyBy('tracking');
        $this->assertSame('shipment_match',$groups['TRACK-A']['match_status']);
        $this->assertSame('customer_accounting',$groups['TRACK-A']['accounting_scope']);
        $this->assertSame($a->id,$groups['TRACK-A']['order_id']);
        $this->assertSame($sa->id,$groups['TRACK-A']['shipment_id']);
        $this->assertSame('reference_tracking_conflict',$groups['TRACK-B']['reason']);
        $rows=collect(app(\App\Modules\Inventory\Infrastructure\WarehouseCost\HistoricalBillBatchReviewService::class)
            ->shipmentRows($warehouse,$groups->values()->all()))->keyBy('tracking');
        $this->assertSame($a->id,$rows['TRACK-A']['order_id']);
        $this->assertSame($root->id,$rows['TRACK-A']['parent_order_id']);
        $this->assertSame('8.2500',$rows['TRACK-A']['shipping']);
        $this->assertNull($rows['TRACK-A']['handling']);
        $this->assertSame(['2026-09'],$rows['TRACK-A']['months']);
        $this->assertTrue($rows['TRACK-A']['shipment_confirmed']);
        $this->assertNull($rows['TRACK-B']['order_id']);
        $this->assertFalse($rows['TRACK-B']['shipment_confirmed']);
        $this->assertDatabaseCount('order_cost_entries',0);
    }

    public function test_distinct_fee_rows_sum_per_tracking_and_fee_conflict_does_not_hide_matched_shipment(): void
    {
        $order=$this->order('007-0901-c45678');
        $warehouse=Warehouse::query()->where('code','US-NY')->firstOrFail();
        $order->shipment()->create(['warehouse_id'=>$warehouse->id,'shipment_status'=>'shipped','tracking_number'=>'T-FEE-GROUP']);
        $service=app(HistoricalWarehouseBillOrderPreview::class);
        $bill=$this->bill([['C45678-007','T-FEE-GROUP','shipping','8.2500'],['C45678-007','T-FEE-GROUP','shipping','1.7500']]);
        $g=$service->preview([$bill])['groups'][0];
        $this->assertSame('shipment_match',$g['match_status']);
        $this->assertSame('10.0000',$g['shipping']);
        $this->assertTrue($g['identity_match']);
        $bill['rows'][1]['transaction_number']=$bill['rows'][0]['transaction_number'];
        $g=$service->preview([$bill])['groups'][0];
        $this->assertSame('review',$g['match_status']);
        $this->assertTrue($g['identity_match']);
        $r=app(\App\Modules\Inventory\Infrastructure\WarehouseCost\HistoricalBillBatchReviewService::class)->shipmentRows($warehouse,[$g])[0];
        $this->assertSame($order->id,$r['order_id']);
        $this->assertTrue($r['shipment_confirmed']);
        $this->assertSame('review',$r['fee_state']);
    }

    public function test_same_invoice_different_source_and_duplicate_tracking_are_review_only(): void
    {
        $this->order('007-0901-c12345');
        $a=$this->bill([['C12345-007','T11111','shipping','8.2500']]);
        $b=$this->bill([['C12345-007','T11111','shipping','8.2500'],['C12345-007','T22222','shipping','8.2500']],'b');
        $result=app(HistoricalWarehouseBillOrderPreview::class)->preview([$a,$b]);
        $this->assertCount(3,$result['groups']);
        foreach($result['groups'] as $g){$this->assertSame('review',$g['match_status']);$this->assertFalse($g['eligible_for_posting']);}
        $this->assertDatabaseCount('order_cost_entries',0);
    }
}
