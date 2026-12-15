<?php

namespace Tests\Feature\Finance;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Finance\Application\ShipmentFreightEvidenceReader;
use App\Modules\Finance\Application\WarehouseBillingCenter;
use App\Modules\Finance\Application\WarehouseBillingEvidence;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

final class WarehouseBillingCenterTest extends TestCase
{
    use RefreshDatabase;

    private function userWith(array $permissions): User
    {
        $role = Role::create(['key' => 'billing-'.uniqid(), 'label' => 'Billing test']);
        foreach ($permissions as $key) {
            $role->permissions()->attach(Permission::firstOrCreate(['key' => $key], ['label' => $key]));
        }
        $u = User::factory()->create(['is_active' => true]);
        $u->roles()->attach($role);

        return $u;
    }

    private function source(string $id = '1001', string $tracking = 'TRACK001', string $outbound = 'OB-001', int $status = 4, string $shipping = '11.08', string $handling = '0.70', ?string $date = '2026-11-10 18:16:06'): array
    {
        return WarehouseBillingEvidence::projectOrder([
            'orderId' => $id, 'orderNO' => 'ORDER-'.$id, 'status' => $status, 'orderDate' => '2026-10-30 00:00:00', 'recipientName' => 'PRIVATE-NAME',
            'shipTo' => 'PRIVATE-ADDRESS', 'shipmentList' => [['shipmentId' => 'SHIP-'.$id, 'warehouseId' => '1265864414750314497', 'trackingNumber' => $tracking, 'outboundNO' => $outbound,
                'outboundStatus' => $status, 'labelStatus' => 4, 'shippedTime' => $date, 'shippingRate' => $shipping, 'feesDetail' => json_encode(['shippingCharge' => $shipping, 'fulfillCharge' => $handling]),
                'rate' => bcadd($shipping, $handling, 4), 'productList' => [['omsSku' => 'TEST-SKU', 'qty' => 1]]]],
        ]);
    }

    private function invoiceFile(): string
    {
        $book = new Spreadsheet;
        $s = $book->getActiveSheet();
        $s->setTitle('Invoice');
        $s->fromArray([['INVOICE #', 'IN-TEST'], ['BILL TO'], ['(57893)HC26-3'], ['INVOICE DATE', '2026-12-08'], ['TRANSACTION TYPE', 'TOTAL AMOUNT'], ['Shipping', '12.08'], ['Parcel Outbound', '0.70'], ['Storage', '2.50'], ['SUBTOTAL', '15.28'], ['TOTAL', '15.28']]);
        $headers = ['Outbound Order #', 'Transaction #', 'Transaction Amount', 'Amount Due', 'SKU', 'Qty', 'Charge Item Name', 'Charge Amount', 'Order #', 'Transaction Date', 'Tracking #'];
        foreach (['Parcel Outbound' => ['TR-2', '0.70', 'handling'], 'Shipping' => ['TR-1', '12.08', 'shipping']] as $name => $v) {
            $sheet = $book->createSheet()->setTitle($name);
            $sheet->fromArray($headers, null, 'A1');
            $sheet->fromArray(['出库单', '交易号', '金额', '待付', 'SKU', '数量', '名称', '费用', 'Order #', '日期', '运单'], null, 'A2');
            $sheet->fromArray(['OB-001', $v[0], $v[1], $v[1], 'TEST-SKU', 1, $v[2], $v[1], 'ORDER-1001', '2026-11-10', 'TRACK001'], null, 'A3');
        }
        $sheet = $book->createSheet(2)->setTitle('Storage');
        $sheet->fromArray(['Transaction #', 'Transaction Amount', 'Amount Due', 'Storage Date', 'Charge Item Name', 'Charge Amount', 'TR Create Time', 'Payment Status', 'Billing Status'], null, 'A1');
        $sheet->fromArray(['交易号', '金额', '待付', '日期', '名称', '费用', '创建', '支付', '结算'], null, 'A2');
        $sheet->fromArray(['TR-3', '2.50', '2.50', '2026-11-10', 'storage', '2.50', '2026-11-11', 'Unpaid', 'Billed'], null, 'A3');
        $path = sys_get_temp_dir().'/warehouse-bill-'.uniqid().'.xlsx';
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return $path;
    }

    public function test_snapshot_history_conflicts_zero_and_exact_identity_are_fail_closed(): void
    {
        $svc = app(WarehouseBillingCenter::class);
        $w = $svc->warehouse();
        $a = $this->source();
        $this->assertStringNotContainsString('PRIVATE', json_encode($a));
        $svc->record($w, [$a, $this->source('1002', 'TRACK002', 'OB-002', 3, '19.67', '0', null)]);
        $first = $svc->month($w->id, '2026-11');
        $this->assertSame('11.0800', $first['shipping']);
        $this->assertSame('0.7000', $first['handling']);
        $this->assertNull($first['storage']);
        $this->assertSame('19.6700', $svc->feeForShipment($w->id, 'TRACK002', 'ORDER-1002')['shipping']);
        $this->assertNull($svc->feeForShipment($w->id, 'TRACK002', 'WRONG'));
        $this->assertNull($svc->feeForShipment($w->id, 'TRACK002', 'ORDER-1002', 'WRONG'));
        $svc->record($w, [$this->source('1002', 'TRACK002', 'OB-002', 6, '0', '0', null)]);
        $this->assertSame('11.0800', $svc->month($w->id, '2026-11')['shipping']);
        $this->assertTrue($svc->month($w->id, '2026-11')['rows'][0]['historical']);
        $this->assertNull($svc->feeForShipment($w->id, 'TRACK002', 'ORDER-1002'));
        $svc->record($w, [$a, $this->source('1003', 'TRACK001', 'OB-003')]);
        $this->assertNull($svc->month($w->id, '2026-11')['shipping']);
        $this->assertSame(2, $svc->month($w->id, '2026-11')['review_count']);
        $this->assertSame('11.0800', $svc->month($w->id, '2026-11', (int) $first['run']->id)['shipping']);
        $this->assertDatabaseCount('warehouse_api_cost_runs', 3);
        $this->assertDatabaseCount('shipment_carrier_billing', 0);
    }

    public function test_archive_independent_reconciliation_export_and_permissions(): void
    {
        $this->withoutVite();
        Storage::fake('local');
        $staff = $this->userWith(['analysis.view', 'accounting.view']);
        $read = $this->userWith(['analysis.view']);
        $outside = $this->userWith(['orders.view']);
        $svc = app(WarehouseBillingCenter::class);
        $w = $svc->warehouse();
        $svc->record($w, [$this->source(), $this->source('1002', 'TRACK002', 'OB-002')]);
        $path = $this->invoiceFile();
        try {
            $base = '/accounting/warehouse-billing';
            $this->actingAs($outside)->get($base)->assertForbidden();
            $upload = fn () => new UploadedFile($path, 'bill.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
            $this->actingAs($read)->postJson($base.'/upload', ['bill' => $upload()])->assertForbidden();
            $id = $this->actingAs($staff)->postJson($base.'/upload', ['bill' => $upload()])->assertCreated()->json('id');
            $this->postJson($base.'/upload', ['bill' => $upload()])->assertCreated()->assertJsonPath('id', $id);
            $this->assertDatabaseCount('warehouse_billing_comparison_files', 1);
            $c = $svc->reconcile($w->id, '2026-11', $id);
            $this->assertSame(1, $c['counts']['difference']);
            $this->assertSame(1, $c['counts']['matched']);
            $this->assertSame(1, $c['counts']['storage_api_unavailable']);
            $this->assertSame(2, $c['counts']['api_only_period_unverified']);
            $this->assertSame('1.0000', collect($c['rows'])->firstWhere('status', 'difference')['difference']);
            $this->actingAs($read)->get($base.'?month=2026-11&invoice_month=2026-12&invoice='.$id)->assertOk()->assertInertia(fn (Assert $p) => $p->component('Finance/WarehouseBilling')->where('report.shipping', '22.1600')->where('comparison.invoice.id', $id)->where('canWrite', false));
            $this->get($base.'/original/'.$id)->assertOk()->assertDownload('bill.xlsx');
            $res = $this->get($base.'/export?month=2026-11&invoice='.$id)->assertOk();
            $tmp = tempnam(sys_get_temp_dir(), 'billing-export');
            try {
                file_put_contents($tmp, $res->streamedContent());
                $book = IOFactory::createReader('Xlsx')->load($tmp);
                $this->assertSame(['Invoice', 'Parcel Outbound', 'Storage', 'Shipping', 'Coverage', 'Reconciliation'], $book->getSheetNames());
                $this->assertEquals(11.08, $book->getSheetByName('Shipping')->getCell('H2')->getValue());
                $this->assertNull($book->getSheetByName('Storage')->getCell('F2')->getValue());
                $this->assertSame('TRACK001', $book->getSheetByName('Shipping')->getCell('K2')->getValue());
            } finally {
                @unlink($tmp);
            }
            $this->assertDatabaseCount('shipment_carrier_billing', 0);
            $this->assertDatabaseCount('warehouse_bill_import_batches', 0);
            $this->actingAs($outside)->get($base.'/original/'.$id)->assertForbidden();
            $this->actingAs($staff)->postJson($base.'/sync')->assertStatus(409);
        } finally {
            @unlink($path);
        }
    }

    public function test_finance_reader_prefers_billed_cost_without_posting(): void
    {
        $svc = app(WarehouseBillingCenter::class);
        $w = $svc->warehouse();
        $o = Order::query()->create(['internal_order_number' => 'SYN-BILLING', 'erp_order_id' => 'ORDER-1001', 'source_type' => 'manual', 'order_kind' => 'customer', 'order_date' => '2026-11-10', 'order_status' => 'shipped', 'currency' => 'USD']);
        $s = $o->shipment()->create(['warehouse_id' => $w->id, 'shipment_status' => 'shipped', 'tracking_number' => 'TRACK001']);
        $s->billingEvidence()->create(['actual_cost' => '12.34', 'currency' => 'USD', 'data_source' => 'warehouse_bill_bridge:moreplus']);
        $svc->record($w, [$this->source()]);
        $reader = app(ShipmentFreightEvidenceReader::class);
        $r = $reader->forOrder($o);
        $this->assertSame('12.3400', $r[0]['shipping']);
        $this->assertTrue($r[0]['final_invoice']);
        $this->assertSame('confirmed_bill', $r[0]['source']);
        $this->assertDatabaseCount('order_cost_entries', 0);
    }
    public function test_billing_manager_reuses_original_and_api_comparison_without_posting():void
    {
        $this->withoutVite();Storage::fake('billing_originals');
        config(['billing_manager.enabled'=>true,'billing_manager.finance_enabled'=>true]);
        $svc=app(WarehouseBillingCenter::class);$w=$svc->warehouse();
        $operator=$this->userWith(['billing.overseas']);$finance=$this->userWith(['billing.review','accounting.view','analysis.view']);
        $o=Order::query()->create(['internal_order_number'=>'SYN-BILLING','erp_order_id'=>'ORDER-1001','source_type'=>'manual','order_kind'=>'customer','order_date'=>'2026-11-10','order_status'=>'shipped','currency'=>'USD']);
        $o->items()->create(['product_summary'=>'Synthetic','sku'=>'TEST-SKU','quantity'=>1,'unit_price'=>1,'line_revenue'=>1]);
        $o->shipment()->create(['warehouse_id'=>$w->id,'shipment_status'=>'shipped','tracking_number'=>'TRACK001','shipped_at'=>'2026-11-10 18:16:06']);
        $svc->record($w,[$this->source()]);
        $path=$this->invoiceFile();$base='/accounting/billing-manager/'.$w->id.'/2026-11';
        try{
            $id=$this->actingAs($operator)->postJson($base.'/upload',['bill'=>new UploadedFile($path,'moreplus.xlsx','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',null,true),'generation'=>0,'request_id'=>(string)\Illuminate\Support\Str::uuid(),'currency'=>'USD'])->assertOk()->json('id');
            $this->actingAs($finance)->getJson($base.'/fee-preview')->assertOk()->assertJsonPath('preview.provider','moreplus')->assertJsonPath('preview.version_id',$id)->assertJsonPath('bridge.complete',true)->assertJsonPath('bridge.customer_units',1)->assertJsonPath('preview.api_comparison.counts.difference',1);
            // Quantity drift cannot be converted into a new allocation from current mutable order items.
            $o->items()->update(['quantity'=>2]);
            $this->getJson($base.'/fee-preview')->assertOk()->assertJsonPath('bridge.complete',false)->assertJsonPath('bridge.reason','ORIGINAL_AND_ERP_QUANTITY_CONFLICT');
            $this->assertDatabaseCount('warehouse_billing_comparison_files',0);
            $this->assertDatabaseCount('warehouse_bill_import_batches',0);
            $this->assertDatabaseCount('order_cost_entries',0);
        }finally{if(is_file($path))unlink($path);}
    }
    public function test_history_archive_replay_keeps_legacy_amounts_and_pending_version():void
    {
        Storage::fake('billing_originals');
        config(['billing_manager.enabled'=>false]);
        $w=app(WarehouseBillingCenter::class)->warehouse();
        $reader=app(\App\Modules\Inventory\Infrastructure\WarehouseCost\WarehouseBillImportService::class);
        $path=$this->invoiceFile();$dir=null;
        try{
            $result=$reader->apply($path,$w,null,'moreplus');
            $b=\App\Modules\Inventory\Infrastructure\Models\WarehouseBillImportBatch::sole();
            $dir=storage_path('app/private/warehouse-bill-originals/moreplus/'.$b->source_checksum);
            if(!is_dir($dir))mkdir($dir,0700,true);
            copy($path,$dir.'/'.$b->original_filename);
            $tables=['warehouse_bill_import_batches','warehouse_bill_import_rows','warehouse_cost_entries','shipment_carrier_billing','order_cost_entries','logistics_cost_snapshots'];
            $snapshot=fn()=>array_map(fn($t)=>hash('sha256',json_encode(\Illuminate\Support\Facades\DB::table($t)->orderBy('id')->get()->all(),JSON_THROW_ON_ERROR)),$tables);
            $before=$snapshot();
            config(['billing_manager.enabled'=>true,'billing_manager.finance_enabled'=>true]);
            $svc=app(\App\Modules\Finance\Application\BillingManagerHistoryMigration::class);
            $finance=$this->userWith(['billing.review','analysis.view','accounting.view']);
            $operator=$this->userWith(['billing.overseas']);
            $plan=$svc->plan()[0];
            self::assertSame('REVIEW_REQUIRED',$plan['state']);self::assertTrue($plan['row_hashes_match']);self::assertTrue($plan['plan_hash_matches']);self::assertSame('2026-11',$plan['suggested_month']);
            $this->artisan('billing-manager:history')->assertExitCode(0);
            $this->assertDatabaseCount('warehouse_monthly_bills',0);
            $manifest=[['batch_id'=>$b->id,'sha256'=>$b->source_checksum,'month'=>'2026-11','reason'=>'Synthetic settlement reviewed']];
            try{$svc->archiveApproved($manifest,$operator);self::fail('Unauthorized history write');}catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){self::assertSame(403,$e->getStatusCode());}
            try{$svc->archiveApproved([array_replace($manifest[0],['month'=>'2026-12'])],$finance);self::fail('Wrong settlement accepted');}catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){self::assertSame(409,$e->getStatusCode());}
            self::assertSame('ARCHIVED_PENDING',$svc->archiveApproved($manifest,$finance)[0]['state']);
            self::assertSame('UNCHANGED',$svc->archiveApproved($manifest,$finance)[0]['state']);
            $this->assertDatabaseCount('warehouse_monthly_bills',1);
            $this->assertDatabaseCount('warehouse_monthly_bill_versions',1);
            $this->assertDatabaseHas('warehouse_monthly_bill_versions',['sha256'=>$b->source_checksum,'approved_at'=>null]);
            $this->assertDatabaseCount('warehouse_bill_fee_evidence',0);
            self::assertSame($before,$snapshot());
            $this->assertDatabaseHas('audit_records',['action'=>'billing.version.uploaded']);
            $month=app(\App\Modules\Finance\Application\BillingManagerTrends::class)->year($w->id,2026,'actual')['rows'][10];
            self::assertNull($month['fee_fen']);
            self::assertSame('pending',$month['state']);
            $archive=app(\App\Modules\Finance\Application\BillingManagerArchive::class);
            $original=$archive->slot($w->id,'2026-11');
            $new=$archive->upload($w,'2026-11',UploadedFile::fake()->createWithContent('corrected.csv','fee,amount'.PHP_EOL.'shipping,19'),['generation'=>1,'request_id'=>(string)\Illuminate\Support\Str::uuid(),'currency'=>'USD'],$operator);
            self::assertSame('UNCHANGED',$svc->archiveApproved($manifest,$finance)[0]['state']);
            self::assertSame((int)$new['id'],(int)$archive->slot($w->id,'2026-11')->current_version_id);
            $this->assertDatabaseCount('warehouse_monthly_bill_versions',2);
            self::assertSame($before,$snapshot());
            unlink($dir.'/'.$b->original_filename);
            self::assertSame('ORIGINAL_MISSING',$svc->plan()[0]['state']);
        }finally{
            if($dir&&is_dir($dir)){foreach(glob($dir.'/*') as $f)if(is_file($f))unlink($f);rmdir($dir);}
            if(is_file($path))unlink($path);
        }
    }
    public function test_approved_current_sync_is_exact_guarded_and_idempotent():void
    {
        $this->withoutVite();Storage::fake('billing_originals');
        config(['billing_manager.enabled'=>false]);
        $w=app(WarehouseBillingCenter::class)->warehouse();
        $operator=$this->userWith(['billing.overseas']);$finance=$this->userWith(['billing.review','analysis.view','accounting.view']);
        $o=Order::query()->create(['internal_order_number'=>'SYN-SYNC','erp_order_id'=>'ORDER-1001','source_type'=>'manual','order_kind'=>'customer','order_date'=>'2026-11-10','order_status'=>'shipped','currency'=>'USD']);
        $shipment=$o->shipment()->create(['warehouse_id'=>$w->id,'shipment_status'=>'shipped','tracking_number'=>'TRACK001','shipped_at'=>'2026-11-10 18:16:06']);
        $path=$this->invoiceFile();
        try{
            app(\App\Modules\Inventory\Infrastructure\WarehouseCost\WarehouseBillImportService::class)->apply($path,$w,null,'moreplus');
            $b=\App\Modules\Inventory\Infrastructure\Models\WarehouseBillImportBatch::sole();
            config(['billing_manager.enabled'=>true,'billing_manager.finance_enabled'=>true]);
            $archive=app(\App\Modules\Finance\Application\BillingManagerArchive::class);
            $v=$archive->upload($w,'2026-11',new UploadedFile($path,'moreplus.xlsx','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',null,true),['generation'=>0,'request_id'=>(string)\Illuminate\Support\Str::uuid(),'currency'=>'USD'],$operator);
            $bridge=app(\App\Modules\Inventory\Infrastructure\WarehouseCost\ExactShipmentBillBridgeService::class);
            $p=$bridge->preview($b->id,[$shipment->id]);
            self::assertSame(1,$p['shipping']['ready']);self::assertSame(1,$p['parcel_outbound']['ready']);
            $sync=fn($user,$plan)=>$bridge->applyApprovedCurrent($w->id,'2026-11',$v['id'],$b->id,$b->source_checksum,$plan,$user,[$shipment->id]);
            try{$sync($finance,$p['plan_checksum']);self::fail('Pending original allowed');}catch(\RuntimeException $e){self::assertSame('approved_bill_sync_requires_current_approval',$e->getMessage());}
            $archive->approve($w,'2026-11',$v['id'],1,$finance);
            try{$sync($operator,$p['plan_checksum']);self::fail('Unauthorized operator allowed');}catch(\RuntimeException $e){self::assertSame('approved_bill_sync_scope_denied',$e->getMessage());}
            try{$bridge->applyExact($b->id,$b->source_checksum,$p['plan_checksum'],$finance,[$shipment->id]);self::fail('Legacy guard bypass');}catch(\RuntimeException $e){self::assertSame('billing_manager_legacy_write_disabled',$e->getMessage());}
            try{$sync($finance,str_repeat('f',64));self::fail('Stale plan allowed');}catch(\RuntimeException $e){self::assertSame('warehouse_bill_reconciliation_preflight_mismatch',$e->getMessage());}
            $this->artisan('billing-manager:sync-approved-orders',['warehouse'=>'US-LA','month'=>'2026-11','--actor-id'=>$finance->id])->assertExitCode(0);
            $base='/accounting/billing-manager/'.$w->id.'/2026-11';
            $this->actingAs($operator)->getJson($base.'/order-sync-preview')->assertForbidden();
            $this->actingAs($finance)->getJson($base.'/order-sync-preview')->assertOk()->assertJsonPath('selected_shipments',1)->assertJsonPath('matched_native','12.7800');
            $this->postJson($base.'/order-sync',['version_id'=>$v['id'],'plan_checksum'=>str_repeat('f',64)])->assertConflict();

            $this->assertDatabaseCount('shipment_carrier_billing',0);
            $this->postJson($base.'/order-sync',['version_id'=>$v['id'],'plan_checksum'=>$p['plan_checksum']])->assertOk()->assertJsonPath('shipping_created',1)->assertJsonPath('handling_created',1);
            $s=$shipment->fresh()->billingEvidence;self::assertSame($v['id'],$s->raw_evidence['billing_manager_version_id']);
            $trend=app(\App\Modules\Finance\Application\BillingManagerTrends::class)->year($w->id,2026,'actual')['rows'][10];
            self::assertSame('fee_pending',$trend['ratio_reason']);self::assertNull($trend['fee_fen']);self::assertNull($trend['ratio_percent']);self::assertSame(1,$trend['sync_receipt']['selected_shipments']);self::assertSame('12.7800',$trend['sync_receipt']['matched_native']);self::assertSame('0.0000',$trend['sync_receipt']['remaining_native']);

            $again=$bridge->preview($b->id,[$shipment->id]);$r=$sync($finance,$again['plan_checksum']);self::assertSame(0,$r['shipping_created']);self::assertSame(0,$r['handling_created']);
            $archive->upload($w,'2026-11',UploadedFile::fake()->createWithContent('replacement.csv','fee,amount'.PHP_EOL.'shipping,19'),['generation'=>1,'request_id'=>(string)\Illuminate\Support\Str::uuid(),'currency'=>'USD'],$operator);
            try{$sync($finance,$again['plan_checksum']);self::fail('Replaced version allowed');}catch(\RuntimeException $e){self::assertSame('approved_bill_sync_stale_version',$e->getMessage());}
            $replacement=app(\App\Modules\Finance\Application\BillingManagerTrends::class)->year($w->id,2026,'actual')['rows'][10];
            self::assertNull($replacement['sync_receipt']);self::assertSame('bill_pending',$replacement['ratio_reason']);
            $this->assertDatabaseCount('shipment_carrier_billing',1);$this->assertDatabaseCount('warehouse_bill_import_batches',1);$this->assertDatabaseCount('order_cost_entries',0);$this->assertDatabaseCount('warehouse_bill_fee_evidence',0);
        }finally{if(is_file($path))unlink($path);}
    }
    public function test_staged_us_archive_stays_pending_and_never_replaces():void
    {
        Storage::fake('billing_originals');config(['billing_manager.enabled'=>true,'billing_manager.finance_enabled'=>true]);
        $w=app(WarehouseBillingCenter::class)->warehouse();$finance=$this->userWith(['billing.review','analysis.view','accounting.view']);$operator=$this->userWith(['billing.overseas']);
        $path=$this->invoiceFile();$root=storage_path('app/private/billing-import-staging/2026-us-ny-us-la-20261215');
        self::assertFalse(is_dir($root));mkdir($root,0700,true);
        $sha=hash_file('sha256',$path);copy($path,$root.'/'.$sha.'.xlsx');
        $manifest=$root.'/reviewed-test.json';file_put_contents($manifest,json_encode([['warehouse'=>'US-LA','month'=>'2026-11','sha256'=>$sha,'filename'=>'美西-11月.xlsx']],JSON_THROW_ON_ERROR));
        try{
            $args=['--actor-id'=>$finance->id,'--manifest'=>$manifest];
            $this->artisan('billing-manager:archive-staged-us',['--actor-id'=>$operator->id,'--manifest'=>$manifest,'--apply'=>true])->assertExitCode(1);
            $this->artisan('billing-manager:archive-staged-us',$args)->assertExitCode(0);$this->assertDatabaseCount('warehouse_monthly_bills',0);
            $this->artisan('billing-manager:archive-staged-us',$args+['--apply'=>true])->assertExitCode(0);
            $archive=app(\App\Modules\Finance\Application\BillingManagerArchive::class);
            $v=$archive->current($w->id,'2026-11');self::assertNotNull($v);self::assertNull($v->approved_at);self::assertSame($sha,$v->sha256);$archive->verify($v);
            $this->artisan('billing-manager:archive-staged-us',$args+['--apply'=>true])->assertExitCode(0);$this->assertDatabaseCount('warehouse_monthly_bill_versions',1);
            $new=$archive->upload($w,'2026-11',UploadedFile::fake()->createWithContent('replacement.csv','fee,amount'.PHP_EOL.'shipping,19'),['generation'=>1,'request_id'=>(string)\Illuminate\Support\Str::uuid(),'currency'=>'USD'],$operator);
            $this->artisan('billing-manager:archive-staged-us',$args+['--apply'=>true])->assertExitCode(0);self::assertSame($new['id'],$archive->current($w->id,'2026-11')->id);
            $this->assertDatabaseCount('warehouse_monthly_bill_versions',2);$this->assertDatabaseCount('warehouse_bill_import_batches',0);$this->assertDatabaseCount('warehouse_bill_fee_evidence',0);$this->assertDatabaseCount('order_cost_entries',0);
        }finally{unlink($manifest);unlink($root.'/'.$sha.'.xlsx');rmdir($root);unlink($path);}
    }
}
