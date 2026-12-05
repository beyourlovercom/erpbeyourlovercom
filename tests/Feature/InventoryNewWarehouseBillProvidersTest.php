<?php
namespace Tests\Feature;

use Tests\TestCase;
use App\Modules\Inventory\Application\WarehouseCost\DomesticB007BillFileReader;
use App\Modules\Inventory\Application\WarehouseCost\TianyunDeBillFileReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use InvalidArgumentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseBillImportBatch;
use App\Modules\Inventory\Infrastructure\WarehouseCost\WarehouseBillImportService;
use App\Modules\Inventory\Infrastructure\WarehouseCost\WarehouseBillReconciliationService;
use App\Modules\Orders\Infrastructure\Models\Order;

final class InventoryNewWarehouseBillProvidersTest extends TestCase
{
    use RefreshDatabase;

    private function workbook(array $sheets): string
    {
        $book=new Spreadsheet();
        $book->removeSheetByIndex(0);
        foreach($sheets as $name=>$cells){
            $s=$book->createSheet();$s->setTitle($name);
            foreach($cells as $address=>$value)$s->setCellValue($address,$value);
        }
        $path=tempnam(sys_get_temp_dir(),'bill-').'.xlsx';
        (new Xlsx($book))->save($path);$book->disconnectWorksheets();
        return $path;
    }
    public function test_domestic_scope_zero_and_ambiguous_tracking():void
    {
        $header=['A1'=>'9月份账单','A2'=>'发货日期','C2'=>'订单号','E2'=>'部门','G2'=>'出货数量','H2'=>'货代名称','I2'=>'走货渠道','J2'=>'单据编号','K2'=>'追踪单号','L2'=>'计费重','M2'=>'金额'];
        $make=fn($carrier,$fee,$tracking)=>$header+['A3'=>'2026-09-05','C3'=>'C123-007','E3'=>'B站007','G3'=>2,'H3'=>$carrier,'I3'=>'小包','J3'=>'DOC-'.$carrier,'K3'=>$tracking,'L3'=>1.2,'M3'=>$fee,'M4'=>$fee];
        $path=$this->workbook(['万宇运通'=>$make('速达',12.34,'TRACK12345'),'纬狮'=>$make('纬狮',0,"TRACK1\nTRACK2"),'跨越'=>['A1'=>'纳入月份：2026-09','M3'=>999]]);
        try{
            $data=(new DomesticB007BillFileReader())->read($path);
            $this->assertSame('12.3400',$data['totals']['total']);
            $this->assertSame('CNY',$data['invoice']['currency']);
            $this->assertSame(2,$data['counts']['shipping']);
            $this->assertSame('0.0000',$data['rows'][1]['charge_amount']);
            $this->assertNull($data['rows'][1]['tracking_number']);
            $this->assertSame("TRACK1\nTRACK2",$data['rows'][1]['raw_data']['raw_tracking']);
        }finally{unlink($path);}
    }
    public function test_domestic_multiple_tracking_source_is_visible_without_claiming_a_match():void
    {
        $w=Warehouse::query()->where('code','FACTORY')->firstOrFail();
        $order=Order::query()->create(['internal_order_number'=>'C123-007','erp_order_id'=>'007-0905-c123','source_type'=>'manual','order_kind'=>'customer','order_date'=>'2026-09-05','order_status'=>'shipped','currency'=>'USD']);
        $order->shipment()->create(['warehouse_id'=>$w->id,'shipment_status'=>'shipped','tracking_number'=>'TRACK12345']);
        $header=['A1'=>'9月份账单','A2'=>'发货日期','C2'=>'订单号','E2'=>'部门','G2'=>'出货数量','H2'=>'货代名称','I2'=>'走货渠道','J2'=>'单据编号','K2'=>'追踪单号','L2'=>'计费重','M2'=>'金额'];
        $make=fn($carrier,$tracking)=>$header+['A3'=>'2026-09-05','C3'=>'C123-007','E3'=>'B站007','G3'=>1,'H3'=>$carrier,'I3'=>'小包','J3'=>'DOC-'.$carrier,'K3'=>$tracking,'L3'=>1.2,'M3'=>12.34,'M4'=>12.34];
        $raw="TRACK12345\n新单号：TRACK67890";
        $file=$this->workbook(['万宇运通'=>$make('速达',$raw),'纬狮'=>$make('纬狮','TRACK99999'),'跨越'=>['A1'=>'纳入月份：2026-09']]);
        try{
            app(WarehouseBillImportService::class)->apply($file,$w,null,'domestic-b007');
            $rows=collect(app(\App\Modules\Inventory\Infrastructure\WarehouseCost\HistoricalBillBatchReviewService::class)->queue($w)['shipment_rows']);
            $ambiguous=$rows->firstWhere('reason','tracking_missing');
            $this->assertSame($raw,$ambiguous['source_tracking_text']);
            $this->assertSame($order->id,$ambiguous['reference_order_id']);
            $this->assertNull($ambiguous['shipment_id']);
            $this->assertFalse($ambiguous['shipment_confirmed']);
            $this->assertSame('unmatched',$ambiguous['fee_state']);
            $this->assertDatabaseCount('shipment_carrier_billing',0);
            $this->assertDatabaseCount('order_cost_entries',0);
            $this->assertDatabaseCount('shipments',1);
        }finally{unlink($file);}
    }

    public function test_historical_pending_order_requires_explicit_repair_and_independent_evidence():void
    {
        $w=Warehouse::query()->where('code','DE')->firstOrFail();
        $order=Order::query()->create(['internal_order_number'=>'C123-007','erp_order_id'=>'007-0901-c123','source_type'=>'woocommerce','order_kind'=>'customer','order_date'=>'2026-09-01','order_status'=>'pending_shipment','currency'=>'USD']);
        $order->financials()->create(['currency'=>'USD','provider_order_status'=>'completed']);
        $headers=['A1'=>'组别','B1'=>'参考单号','C1'=>'费用单据号','D1'=>'OMS单据号','E1'=>'物流跟踪号','F1'=>'币种','G1'=>'基础运费','H1'=>'燃油附加费','I1'=>'出仓处理费','J1'=>'额外附加费','K1'=>'总金额','L1'=>'总产品数','M1'=>'仓库','N1'=>'退件费'];
        $file=$this->workbook([
            '汇总登记表'=>['A2'=>'20260901~0930'],
            '费用合计'=>['A2'=>'出库费','B2'=>13,'C2'=>'B站007','A3'=>'仓储费','B3'=>0,'C3'=>'B站007'],
            '出库费用'=>$headers+['A2'=>'B站007','B2'=>'C123-007','C2'=>'TR#20260901001001','D2'=>'OMS123','E2'=>'TRACK12345','F2'=>'EUR','G2'=>10,'H2'=>1,'I2'=>2,'J2'=>0,'K2'=>13,'L2'=>1,'M2'=>'德国仓(Hannover)','N2'=>0,'K3'=>13],
            '产品库存仓租明细'=>['A1'=>'Transaction No./费用单据号','B1'=>'Client/客户','C1'=>'Warehouse/仓库','O1'=>'Charge Date/计费时间','Z1'=>'Storage fee/仓租金额','AA1'=>'Currency/币种'],
        ]);
        $source=tempnam(sys_get_temp_dir(),'r8-');
        try {
            app(WarehouseBillImportService::class)->apply($file,$w,null,'tianyun-de');
            $bill=collect(app(\App\Modules\Inventory\Infrastructure\WarehouseCost\HistoricalWarehouseBillOrderPreview::class)->applied()['groups'])->first();
            $candidate=['candidate_key'=>'R8:OMS123','evidence_source'=>'verified_warehouse_outbound_and_original_bill','order'=>['id'=>$order->id,'erp_order_id'=>$order->erp_order_id,'order_kind'=>'customer','order_status'=>'pending_shipment'],'identity'=>['exact'=>true,'candidate_order_ids'=>[$order->id]],'evidence'=>['tracking_number'=>'TRACK12345','tracking_exact'=>true,'warehouse_id'=>$w->id,'warehouse_approved'=>true,'carrier'=>'DHL','service'=>'DHL PAKET DOMESTIC','carrier_service_approved'=>true,'shipped_at'=>'2026-09-01','shipped_at_source_backed'=>true,'source_checksum'=>$bill['source_checksum'],'bill_evidence_key'=>$bill['evidence_key'],'warehouse_detail'=>['status'=>3,'whCode'=>'Hannover','outboundOrderNo'=>'OMS123','referOrderNo'=>'C123-007','logisticsTrackNo'=>'TRACK12345','outboundTime'=>'2026-09-01 09:00:00','logisticsCarrier'=>'dhl','logisticsChannel'=>'DHL PAKET DOMESTIC']]];
            $write=fn($c)=>file_put_contents($source,json_encode(['source_scan_sha256'=>str_repeat('a',64),'candidates'=>[$c]],JSON_THROW_ON_ERROR));
            $write($candidate);
            $svc=app(\App\Modules\Logistics\Infrastructure\HistoricalFulfillmentShipmentBackfillService::class);
            $this->assertSame(0,$svc->preview($source)['ready_count']);
            $this->assertSame(1,$svc->preview($source,true)['ready_count']);
            $this->assertDatabaseCount('shipments',0);
            $bad=$candidate;$bad['evidence']['warehouse_detail']['logisticsTrackNo']='WRONG';
            $write($bad);$this->assertSame(1,$svc->preview($source,true)['review_count']);
            $write($candidate);
            $order->financials()->update(['provider_order_status'=>'processing']);
            $this->assertSame(1,$svc->preview($source,true)['review_count']);
            $order->financials()->update(['provider_order_status'=>'completed']);
            $plan=$svc->preview($source,true);
            $this->assertSame(1,$plan['ready_count']);
            try {$svc->apply($source,true,str_repeat('b',64));$this->fail('stale status plan accepted');}
            catch (\RuntimeException $e) {$this->assertSame('historical_status_repair_preflight_mismatch',$e->getMessage());}
            $oldEnv=$this->app['env'];$this->app['env']='production';
            try {
                putenv('ERP_LOGISTICS_HFR_STATUS_REPAIR_PRODUCTION_ENABLED');
                try {$svc->apply($source,true,$plan['plan_checksum']);$this->fail('production mode not gated');}
                catch (\RuntimeException $e) {$this->assertSame('historical_status_repair_not_enabled',$e->getMessage());}
            } finally {$this->app['env']=$oldEnv;putenv('ERP_LOGISTICS_HFR_STATUS_REPAIR_PRODUCTION_ENABLED');}
            $this->assertDatabaseCount('shipments',0);
            $this->assertSame('pending_shipment',$order->fresh()->order_status->value);
            $this->assertSame(1,$svc->apply($source,true,$plan['plan_checksum'])['shipments_created']);
            $this->assertSame('shipped',$order->fresh()->order_status->value);
            $this->assertDatabaseHas('shipments',['order_id'=>$order->id,'tracking_number'=>'TRACK12345','shipment_status'=>'shipped']);
            $this->assertDatabaseCount('shipment_attempts',0);
            $this->assertDatabaseCount('sync_outbox',0);
            $this->assertDatabaseCount('manual_syncs',0);
            $this->assertDatabaseCount('inventory_reservations',0);
            $this->assertDatabaseCount('order_cost_entries',0);
            $this->assertDatabaseHas('audit_records',['action'=>'logistics.historical_status_repair.applied','entity_id'=>(string)$order->id]);
            $this->assertSame(1,$svc->preview($source,true)['skip_count']);
            $this->assertSame('completed',$order->financials()->first()->provider_order_status);
            $matched=collect(app(\App\Modules\Inventory\Infrastructure\WarehouseCost\HistoricalWarehouseBillOrderPreview::class)->applied()['groups'])->first();
            $this->assertSame('shipment_match',$matched['match_status']);
            $this->assertSame('11.0000',$matched['shipping']);
            $this->assertSame('2.0000',$matched['handling']);

        } finally {unlink($file);unlink($source);}
    }

    public function test_germany_scope_and_charge_categories():void
    {
        $headers=['A1'=>'组别','B1'=>'参考单号','C1'=>'费用单据号','D1'=>'OMS单据号','E1'=>'物流跟踪号','F1'=>'币种','G1'=>'基础运费','H1'=>'燃油附加费','I1'=>'出仓处理费','J1'=>'额外附加费','K1'=>'总金额','L1'=>'总产品数','M1'=>'仓库','N1'=>'退件费'];
        $row=fn($n,$group,$tx,$fee)=>['A'.$n=>$group,'B'.$n=>'C123-007','C'.$n=>$tx,'D'.$n=>'OMS123','E'.$n=>'TRACK12345','F'.$n=>'EUR','G'.$n=>$fee,'H'.$n=>1,'I'.$n=>2,'J'.$n=>3,'K'.$n=>$fee+6,'L'.$n=>1,'M'.$n=>'德国仓(Hannover)','N'.$n=>0];
        $path=$this->workbook([
            '汇总登记表'=>['A2'=>'20260901~0930'],
            '费用合计'=>['A2'=>'出库费','B2'=>16,'C2'=>'B站007','A3'=>'仓储费','B3'=>4,'C3'=>'B站007','A4'=>'到账差额','B4'=>1,'C4'=>'B站007'],
            '出库费用'=>$headers+$row(2,'B站007','TR#20260901001001',10)+$row(3,'其他组','TR#20260901001002',100)+['K4'=>122],
            '产品库存仓租明细'=>['A1'=>'Transaction No./费用单据号','B1'=>'Client/客户','C1'=>'Warehouse/仓库','O1'=>'Charge Date/计费时间','Z1'=>'Storage fee/仓租金额','AA1'=>'Currency/币种','A2'=>'TR#20260831001001','B2'=>'HECGJ(9109021)','C2'=>'德国仓(Hannover)','H2'=>'EUR','J2'=>'SKU1','N2'=>'2026-08-31','O2'=>'2026-09-01','Z2'=>4,'AA2'=>'EUR','AB2'=>'B站007'],
        ]);
        try{
            $data=(new TianyunDeBillFileReader())->read($path);
            $this->assertSame('21.0000',$data['totals']['total']);
            $this->assertSame('11.0000',$data['totals']['shipping']);
            $this->assertSame('4.0000',$data['totals']['other_invoice']);
            $this->assertSame(4,$data['counts']['total']);
            $this->assertSame('2026-09-01',$data['rows'][3]['charged_on']);
        }finally{unlink($path);}
    }

    public function test_domestic_exact_shipment_bridge_reuses_canonical_evidence_and_is_idempotent():void
    {
        $w=Warehouse::query()->where('code','FACTORY')->firstOrFail();
        $header=['A1'=>'9月份账单','A2'=>'发货日期','C2'=>'订单号','E2'=>'部门','G2'=>'出货数量','H2'=>'货代名称','I2'=>'走货渠道','J2'=>'单据编号','K2'=>'追踪单号','L2'=>'计费重','M2'=>'金额'];
        $make=fn($carrier,$fee,$tracking,$ref)=>$header+['A3'=>'2026-09-05','C3'=>$ref,'E3'=>'B站007','G3'=>1,'H3'=>$carrier,'I3'=>'小包','J3'=>'DOC-'.$carrier,'K3'=>$tracking,'L3'=>1.2,'M3'=>$fee,'M4'=>$fee];
        $file=$this->workbook(['万宇运通'=>$make('速达',12.34,'TRACK12345','C123-007'),'纬狮'=>$make('纬狮',6,'TRACK67890','KOL26090501-007'),'跨越'=>['A1'=>'纳入月份：2026-09']]);
        $order=Order::query()->create(['internal_order_number'=>'C123-007','erp_order_id'=>'007-0905-c123','source_type'=>'manual','order_kind'=>'customer','order_date'=>'2026-09-05','order_status'=>'shipped','currency'=>'USD']);
        $shipment=$order->shipment()->create(['warehouse_id'=>$w->id,'shipment_status'=>'shipped','tracking_number'=>'TRACK12345']);
        config(['erp_accounting.multi_shipment.enabled'=>true]);
        $order->financials()->create(['currency'=>'USD']);
        $order->items()->create(['product_summary'=>'Fixture','sku'=>'R6-FIXTURE','quantity'=>1,'unit_price'=>'10.00','line_revenue'=>'10.00']);
        $actor=\App\Modules\Identity\Infrastructure\Models\User::query()->create(['name'=>'Monthly Finance Fixture','email'=>'monthly-finance@local.test','password'=>bcrypt('local-test-only'),'is_active'=>true]);
        app(\App\Modules\Finance\Application\FxReferenceSettingsService::class)->save(['USD'=>7.5],['USD'=>false],$actor->id);
        $review=app(\App\Modules\Inventory\Infrastructure\WarehouseCost\HistoricalBillBatchReviewService::class);

        $kol=Order::query()->create(['internal_order_number'=>'KOL26090501-007','erp_order_id'=>'KOL26090501-007','source_type'=>'manual','order_kind'=>'kol_fulfillment','order_date'=>'2026-09-05','order_status'=>'shipped','currency'=>'USD']);
        $kol->shipment()->create(['warehouse_id'=>$w->id,'shipment_status'=>'shipped','tracking_number'=>'TRACK67890']);
        try{
            $a=app(WarehouseBillImportService::class)->apply($file,$w,null,'domestic-b007');
            $batch=WarehouseBillImportBatch::query()->findOrFail($a['batch_id']);
            $bridge=app(WarehouseBillReconciliationService::class);
            $monthly=$bridge->domesticMonthlyHistory($w);
            $this->assertSame('2026-09',$monthly[0]['month']);
            $this->assertSame(2,$monthly[0]['row_count']);
            $this->assertSame(0,bccomp('18.3400',$monthly[0]['amount'],4));
            $carriers=collect($monthly[0]['carriers'])->keyBy('carrier');
            $this->assertSame('12.3400',$carriers['速达']['amount']);
            $this->assertSame('6.0000',$carriers['纬狮']['amount']);
            $this->assertSame(1,$carriers['速达']['row_count']);
            $p=$bridge->preview($w,$batch);
            $this->assertSame(1,$p['shipping']['ready']);$this->assertSame(1,$p['shipping']['excluded']);
            $this->assertSame(0,$p['parcel_outbound']['ready']);
            try{$bridge->applyExact($w,$batch,$p['source_checksum'],str_repeat('b',64));$this->fail('stale plan accepted');}
            catch(\RuntimeException $e){$this->assertSame('warehouse_bill_reconciliation_preflight_mismatch',$e->getMessage());}
            $this->assertDatabaseCount('shipment_carrier_billing',0);
            $row=collect($review->queue($w)['rows'])->firstWhere('order_id',$order->id);
            $this->assertFalse($row['eligible_for_preview']);
            $selection=['order_id'=>$order->id,'evidence_key'=>$row['evidence_key']];
            $before=$review->preview($w,[$selection])['rows'][0];
            $this->assertFalse($before['can_apply']);
            $applied=$bridge->applyExact($w,$batch,$p['source_checksum'],$p['plan_checksum']);
            $this->assertSame(1,$applied['shipping_created']);$this->assertSame('historical_r6_review_required',$applied['accounting_delta']['gate']);
            $this->assertDatabaseHas('shipment_carrier_billing',['shipment_id'=>$shipment->id,'actual_cost'=>12.34,'currency'=>'CNY','data_source'=>'warehouse_bill_bridge:domestic-b007']);
            $this->assertDatabaseCount('shipment_overseas_handling_billing',0);
            $this->assertDatabaseCount('order_cost_entries',0);
            $this->assertDatabaseCount('shipments',2);
            $again=$bridge->preview($w,$batch);$this->assertSame(1,$again['shipping']['skip']);
            $this->assertSame(0,$bridge->applyExact($w,$batch,$again['source_checksum'],$again['plan_checksum'])['shipping_created']);
            $row=collect($review->queue($w)['rows'])->firstWhere('order_id',$order->id);
            $this->assertTrue($row['eligible_for_preview']);
            $plan=$review->preview($w,[$selection])['rows'][0];
            $this->assertTrue($plan['can_apply']);
            $this->assertSame('12.3400',$plan['candidates'][0]['source_amount']);
            $this->assertSame('1.65',$plan['candidates'][0]['amount']);
            $stale=$review->apply($w,[$selection+['plan_checksum'=>str_repeat('a',64)]],$actor);
            $this->assertSame('review',$stale['rows'][0]['status']);
            $this->assertDatabaseCount('order_cost_entries',0);
            $result=$review->apply($w,[$selection+['plan_checksum'=>$plan['plan_checksum']]],$actor);
            $this->assertSame('applied',$result['rows'][0]['status']);
            $this->assertDatabaseHas('order_cost_entries',['order_id'=>$order->id,'cost_type'=>'last_mile_cost','amount'=>1.65,'currency'=>'USD','provenance'=>'provider_import','status'=>'confirmed']);
            $this->assertDatabaseCount('order_cost_entries',1);
            $this->assertDatabaseHas('audit_records',['action'=>'finance.actual_last_mile_materialization.applied','actor_id'=>$actor->id]);
            $this->assertFalse($review->preview($w,[$selection])['rows'][0]['can_apply']);
            $this->assertSame('review',$review->apply($w,[$selection+['plan_checksum'=>$plan['plan_checksum']]],$actor)['rows'][0]['status']);
            $this->assertDatabaseCount('order_cost_entries',1);
            $this->assertSame('shipped',$order->fresh()->order_status->value);
            $this->assertSame('shipped',$shipment->fresh()->shipment_status);
            // A later manually confirmed accounting fact must not be overwritten.
            $order->costEntries()->where('cost_type','last_mile_cost')->firstOrFail()->update([
                'provenance'=>'confirmed_manual','source_reference'=>'manual-confirmation','amount'=>'9.99',
            ]);
            $protected=$review->preview($w,[$selection])['rows'][0];
            $this->assertFalse($protected['can_apply']);
            $this->assertSame('stronger_or_different_existing_fact',$protected['candidates'][0]['blocker']);
            $this->assertDatabaseHas('order_cost_entries',['order_id'=>$order->id,'cost_type'=>'last_mile_cost','amount'=>9.99,'provenance'=>'confirmed_manual']);
            $this->assertDatabaseCount('order_cost_entries',1);


        }finally{unlink($file);}
    }

    public function test_selected_real_child_shipments_own_fee_evidence_and_parent_sums_once():void
    {
        $w=Warehouse::query()->where('code','FACTORY')->firstOrFail();
        $de=Warehouse::query()->where('code','DE')->firstOrFail();
        $root=Order::query()->create(['internal_order_number'=>'C456-007','erp_order_id'=>'007-0905-c456','source_type'=>'manual','order_kind'=>'customer','order_date'=>'2026-09-05','order_status'=>'shipped','currency'=>'USD']);
        $child=function($suffix,$role,$warehouse,$tracking)use($root){
            $o=Order::query()->create(['internal_order_number'=>'FULF-FIXTURE-'.$suffix,'erp_order_id'=>$root->erp_order_id.$suffix,
                'fulfillment_parent_id'=>$root->id,'fulfillment_suffix'=>$suffix,'fulfillment_role'=>$role,
                'source_type'=>'manual','order_kind'=>'fulfillment_derived','order_date'=>'2026-09-05','order_status'=>'shipped','currency'=>'USD']);
            $o->shipment()->create(['warehouse_id'=>$warehouse->id,'shipment_status'=>'shipped','tracking_number'=>$tracking]);
            return $o;
        };
        $a=$child('A','original',$w,'TRACKCHILDA');
        $b=$child('B','original',$w,'TRACKCHILDB');
        $replacement=$child('R1','replacement',$de,'TRACKREPLACE');
        $direct=$root->shipment()->create(['warehouse_id'=>$w->id,'shipment_status'=>'shipped','tracking_number'=>'TRACKROOT']);
        $direct->billingEvidence()->create(['actual_cost'=>'7.0000','currency'=>'CNY','data_source'=>'manual','billing_document_number'=>'ROOT-REAL']);
        $replacement->shipment->billingEvidence()->create(['actual_cost'=>'4.0000','currency'=>'EUR','data_source'=>'manual','billing_document_number'=>'REPL-REAL']);
        $replacement->shipment->overseasHandlingEvidence()->create(['actual_cost'=>'1.0000','currency'=>'EUR','data_source'=>'manual','billing_document_number'=>'REPL-REAL']);
        $header=['A1'=>'9月份账单','A2'=>'发货日期','C2'=>'订单号','E2'=>'部门','G2'=>'出货数量','H2'=>'货代名称','I2'=>'走货渠道','J2'=>'单据编号','K2'=>'追踪单号','L2'=>'计费重','M2'=>'金额'];
        $make=fn($carrier,$fee,$tracking)=>$header+['A3'=>'2026-09-05','C3'=>'C456-007','E3'=>'B站007','G3'=>1,'H3'=>$carrier,'I3'=>'小包','J3'=>'DOC-'.$carrier,'K3'=>$tracking,'L3'=>1.2,'M3'=>$fee,'M4'=>$fee];
        $file=$this->workbook(['万宇运通'=>$make('速达',12.34,'TRACKCHILDA'),'纬狮'=>$make('纬狮',6,'TRACKCHILDB'),'跨越'=>['A1'=>'纳入月份：2026-09']]);
        $actor=\App\Modules\Identity\Infrastructure\Models\User::query()->create(['name'=>'Monthly Child Fixture','email'=>'monthly-child@local.test','password'=>bcrypt('local-test-only'),'is_active'=>true]);
        $root->financials()->create(['currency'=>'USD']);
        app(\App\Modules\Finance\Application\FxReferenceSettingsService::class)->save(['USD'=>7.5],['USD'=>false],$actor->id);
        try{
            app(WarehouseBillImportService::class)->apply($file,$w,null,'domestic-b007');
            $review=app(\App\Modules\Inventory\Infrastructure\WarehouseCost\HistoricalBillBatchReviewService::class);
            $rows=collect($review->queue($w)['shipment_rows'])->keyBy('tracking');
            $this->assertSame($a->id,$rows['TRACKCHILDA']['order_id']);
            $this->assertSame($root->id,$rows['TRACKCHILDA']['parent_order_id']);
            $this->assertSame($b->id,$rows['TRACKCHILDB']['order_id']);
            $summary=app(\App\Modules\Finance\Application\ActualShipmentCostSummary::class);
            $before=$summary->forOrder($root);
            $this->assertSame(4,$before['shipment_count']);
            $this->assertSame(2,$before['missing_freight_count']);
            $selected=[['shipment_id'=>$rows['TRACKCHILDA']['shipment_id'],'evidence_key'=>$rows['TRACKCHILDA']['id']]];
            $plan=$review->previewShipments($w,$selected)['plans'][0];
            $this->assertSame(1,$plan['ready']);
            $this->assertSame('review',$review->applyShipments($w,[$selected[0]+['plan_checksum'=>str_repeat('a',64)]],$actor)['rows'][0]['status']);
            $this->assertNull($a->shipment->billingEvidence()->first());
            $this->assertSame('applied',$review->applyShipments($w,[$selected[0]+['plan_checksum'=>$plan['plan_checksum']]],$actor)['rows'][0]['status']);
            $this->assertSame('12.3400',$a->shipment->billingEvidence()->firstOrFail()->actual_cost);
            $this->assertNull($b->shipment->billingEvidence()->first());
            $this->assertSame('19.3400',$summary->forOrder($root)['native_totals']['CNY']['shipping']);
            $this->assertSame('12.3400',$summary->forOrder($a)['native_totals']['CNY']['shipping']);
            $financeSelection=['order_id'=>$a->id,'evidence_key'=>$rows['TRACKCHILDA']['id']];
            $incomplete=$review->preview($w,[$financeSelection])['rows'][0];
            $this->assertSame($root->id,$incomplete['finance_root_id']);
            $this->assertFalse($incomplete['can_apply']);
            $this->assertDatabaseCount('order_cost_entries',0);
            $again=$review->previewShipments($w,$selected)['plans'][0];
            $this->assertSame(1,$again['skip']);
            $this->assertSame('noop',$review->applyShipments($w,[$selected[0]+['plan_checksum'=>$again['plan_checksum']]],$actor)['rows'][0]['status']);
            $second=[['shipment_id'=>$rows['TRACKCHILDB']['shipment_id'],'evidence_key'=>$rows['TRACKCHILDB']['id']]];
            $planB=$review->previewShipments($w,$second)['plans'][0];
            $review->applyShipments($w,[$second[0]+['plan_checksum'=>$planB['plan_checksum']]],$actor);
            $final=$summary->forOrder($root);
            $this->assertSame('25.3400',$final['native_totals']['CNY']['shipping']);
            $this->assertSame('5.0000',$final['native_totals']['EUR']['total']);
            $this->assertTrue($final['complete_freight']);
            $this->assertDatabaseCount('shipment_carrier_billing',4);
            $this->assertDatabaseCount('order_cost_entries',0);
            $this->assertDatabaseCount('shipments',4);
            $this->assertSame('shipped',$root->fresh()->order_status->value);
            $this->assertDatabaseHas('audit_records',['action'=>'inventory.exact_shipment_bill_bridge.applied','actor_id'=>$actor->id]);
            $financeSelectionB=['order_id'=>$b->id,'evidence_key'=>$rows['TRACKCHILDB']['id']];
            $financePlans=$review->preview($w,[$financeSelection,$financeSelectionB])['rows'];
            $this->assertTrue($financePlans[0]['can_apply'],json_encode($financePlans[0]));
            $this->assertSame('3.38',$financePlans[0]['candidates'][0]['amount']);
            $this->assertSame($financePlans[0]['plan_checksum'],$financePlans[1]['plan_checksum']);
            $res=$review->apply($w,[$financeSelection+['plan_checksum'=>$financePlans[0]['plan_checksum']],$financeSelectionB+['plan_checksum'=>$financePlans[1]['plan_checksum']]],$actor);
            $this->assertSame('applied',$res['rows'][0]['status']);
            $this->assertSame('noop',$res['rows'][1]['status']);
            $this->assertDatabaseHas('order_cost_entries',['order_id'=>$root->id,'cost_type'=>'last_mile_cost','amount'=>3.38,'currency'=>'USD','provenance'=>'provider_import']);
            $this->assertDatabaseCount('order_cost_entries',1);
            $this->assertDatabaseHas('audit_records',['action'=>'finance.monthly_shipment_actual.applied','actor_id'=>$actor->id]);
            $this->assertFalse($review->preview($w,[$financeSelection])['rows'][0]['can_apply']);

        }finally{unlink($file);}
    }

    public function test_germany_bridge_fixture_and_existing_fee_conflict():void
    {
        // CI uses a small generated fixture with the same original format.
        $headers=['A1'=>'组别','B1'=>'参考单号','C1'=>'费用单据号','D1'=>'OMS单据号','E1'=>'物流跟踪号','F1'=>'币种','G1'=>'基础运费','H1'=>'燃油附加费','I1'=>'出仓处理费','J1'=>'额外附加费','K1'=>'总金额','L1'=>'总产品数','M1'=>'仓库','N1'=>'退件费'];
        $row=fn($n,$ref,$tracking,$other)=>['A'.$n=>'B站007','B'.$n=>$ref,'C'.$n=>'TR#2026090100100'.$n,'D'.$n=>'OMS'.$n,'E'.$n=>$tracking,'F'.$n=>'EUR','G'.$n=>10,'H'.$n=>1,'I'.$n=>2,'J'.$n=>$other,'K'.$n=>13+$other,'L'.$n=>1,'M'.$n=>'德国仓(Hannover)','N'.$n=>0];
        $file=$this->workbook(['汇总登记表'=>['A2'=>'20260901~0930'],'费用合计'=>['A2'=>'出库费','B2'=>42,'C2'=>'B站007','A3'=>'仓储费','B3'=>0,'C3'=>'B站007'],'出库费用'=>$headers+$row(2,'C321-007','TRACKDE321',0)+$row(3,'C322-007','TRACKDE322',0)+$row(4,'C323-007','TRACKDE323',3)+['K5'=>42],
            '产品库存仓租明细'=>['A1'=>'Transaction No./费用单据号','B1'=>'Client/客户','C1'=>'Warehouse/仓库','O1'=>'Charge Date/计费时间','Z1'=>'Storage fee/仓租金额','AA1'=>'Currency/币种']]);
        $w=Warehouse::query()->where('code','DE')->firstOrFail();
        foreach([321,322,323] as $n){
            $o=Order::query()->create(['internal_order_number'=>'C'.$n.'-007','erp_order_id'=>'007-0901-c'.$n,'source_type'=>'manual','order_kind'=>'customer','order_date'=>'2026-09-01','order_status'=>'shipped','currency'=>'USD']);
            $s=$o->shipment()->create(['warehouse_id'=>$w->id,'shipment_status'=>'shipped','tracking_number'=>'TRACKDE'.$n]);
            if($n===322)$s->billingEvidence()->create(['actual_cost'=>99,'currency'=>'EUR','data_source'=>'manual','billing_document_number'=>'MANUAL']);
        }
        try{
            $a=app(WarehouseBillImportService::class)->apply($file,$w,null,'tianyun-de');
            $batch=WarehouseBillImportBatch::query()->findOrFail($a['batch_id']);$bridge=app(WarehouseBillReconciliationService::class);
            $p=$bridge->preview($w,$batch);$this->assertSame(1,$p['shipping']['ready']);$this->assertSame(2,$p['shipping']['review']);$this->assertSame(1,$p['parcel_outbound']['ready']);$this->assertSame(2,$p['parcel_outbound']['review']);$this->assertSame(1,$p['other']['review']);
            $r=$bridge->applyExact($w,$batch,$p['source_checksum'],$p['plan_checksum']);$this->assertSame(1,$r['shipping_created']);$this->assertSame(1,$r['handling_created']);
            $this->assertDatabaseHas('shipment_carrier_billing',['actual_cost'=>99,'data_source'=>'manual']);
            $this->assertDatabaseHas('shipment_carrier_billing',['actual_cost'=>11,'currency'=>'EUR','data_source'=>'warehouse_bill_bridge:tianyun-de']);
            $this->assertDatabaseHas('shipment_overseas_handling_billing',['actual_cost'=>2,'currency'=>'EUR','data_source'=>'warehouse_bill_bridge:tianyun-de']);
            $this->assertDatabaseCount('order_cost_entries',0);
        }finally{unlink($file);}
    }
}
