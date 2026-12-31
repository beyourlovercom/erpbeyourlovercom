<?php

namespace Tests\Feature\Logistics;

use App\Models\Role;
use App\Models\User;
use App\Modules\Audit\Infrastructure\Models\AuditRecord;
use App\Modules\Finance\Application\FxReferenceSettingsService;
use App\Modules\Inventory\Infrastructure\Models\PackagingMeasurementRecord;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Application\FulfillmentAllocationDecisionService;
use App\Modules\Logistics\Application\FulfillmentPlanPreviewService;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductPackagingProfile;
use App\Modules\Products\Infrastructure\Models\ProductWeightEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class AllocationRatePreviewTest extends TestCase
{
    use RefreshDatabase;

    private function actor(array $permissions): User
    {
        $role = Role::query()->create(['key' => 'rate-preview-'.uniqid(), 'label' => 'Preview Test']);
        foreach ($permissions as $p) {
            $role->permissions()->firstOrCreate(['key' => $p], ['label' => $p]);
        }
        $u = User::factory()->create(['is_active' => true]);
        $u->roles()->attach($role);

        return $u;
    }

    private function order(User $u, string $country = 'US', bool $measure = true): Order
    {
        $o = Order::query()->create(['internal_order_number' => 'RATE-'.uniqid(), 'erp_order_id' => 'RATE-'.uniqid(),
            'source_type' => 'manual', 'order_kind' => 'customer', 'order_date' => now()->toDateString(), 'order_status' => 'pending_shipment', 'currency' => 'USD', 'owner_id' => $u->id]);
        $o->address()->create(['country' => $country, 'postal_code' => $country === 'US' ? '10001' : '10115', 'recipient_name' => 'Synthetic', 'phone' => '10000000000', 'city' => 'Test', 'address_line_1' => 'Test Road']);
        foreach ([[0.5, 20, 15, 5, 2], [0.75, 30, 10, 6, 1]] as $i => [$kg,$l,$w,$h,$q]) {
            $p = Product::query()->create(['name' => 'Synthetic package '.$i, 'sku' => 'RATE-P-'.uniqid(), 'source_type' => 'manual', 'product_type' => 'simple', 'is_active' => true]);
            $o->items()->create(['product_id' => $p->id, 'sku' => $p->sku, 'product_summary' => $p->name, 'quantity' => $q, 'unit_price' => 10, 'line_revenue' => 10 * $q]);
            if ($measure) {
                $r = PackagingMeasurementRecord::query()->create(['product_id' => $p->id, 'status' => 'approved', 'packaging_method_key' => 'bubble_wrap_cut', 'packaged_weight_kg' => $kg,
                    'packaging_length_cm' => $l, 'packaging_width_cm' => $w, 'packaging_height_cm' => $h, 'measured_at' => now(), 'created_by' => $u->id, 'reviewed_by' => $u->id, 'reviewed_at' => now()]);
                ProductPackagingProfile::query()->create(['product_id' => $p->id, 'preset_key' => 'bubble_wrap_cut', 'is_active' => true, 'current_measurement_record_id' => $r->id]);
            }
        }

        return $o;
    }

    private function version(User $u, string $bookKey, string $status = 'draft', int $number = 1): int
    {
        $book = DB::table('logistics_rate_books')->where('key', $bookKey)->value('id') ?? DB::table('logistics_rate_books')->insertGetId(['key' => $bookKey, 'supplier_name' => 'Synthetic', 'display_name' => 'Test']);
        $source = DB::table('logistics_rate_source_files')->insertGetId(['sha256' => hash('sha256', uniqid()), 'original_filename' => 'synthetic.xlsx',
            'private_storage_path' => 'synthetic.xlsx', 'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'byte_size' => 1]);

        return DB::table('logistics_rate_versions')->insertGetId(['book_id' => $book, 'source_file_id' => $source, 'version_number' => $number, 'status' => $status, 'effective_from' => '2025-01-01',
            'approved_by' => $status === 'approved' ? $u->id : null, 'approved_at' => $status === 'approved' ? now() : null]);
    }

    private function rateComponent(int $v, string $warehouse, string $country, string $carrier, string $service, string $type, float $fixed, ?float $linear = null, bool $approved = false, ?string $zone = null): void
    {
        $id = DB::table('logistics_rate_components')->insertGetId(['version_id' => $v, 'component_key' => strtolower($warehouse.'.'.$service.'.'.$type.'.'.($zone ?? 'all')), 'warehouse_code' => $warehouse,
            'destination_country' => $country, 'carrier' => $carrier, 'service' => $service, 'destination_zone' => $zone,
            'component_type' => $type, 'currency' => $warehouse === 'FACTORY' ? 'CNY' : ($country === 'DE' ? 'EUR' : 'USD'),
            'weight_unit' => 'kg', 'pricing_mode' => $linear === null ? 'fixed_band' : 'linear_band', 'rule_spec' => json_encode(['basis' => 'max', 'dim_divisor' => 6000, 'volume_unit' => 'cm3_kg', 'coverage_complete' => $approved, 'handling_included' => $warehouse === 'FACTORY']),
            'source_sheet' => 'Synthetic', 'source_cells' => 'A1:D1', 'review_status' => $approved ? 'verified' : 'needs_review']);
        DB::table('logistics_rate_bands')->insert(['component_id' => $id, 'sequence' => 1, 'min_weight' => 0, 'max_weight' => 100, 'min_inclusive' => false, 'max_inclusive' => true, 'fixed_amount' => $fixed,
            'per_weight_amount' => $linear, 'per_extra_item_amount' => $type === 'handling' ? 0.8 : null, 'source_cells' => 'A1:D1']);
    }

    public function test_cost_review_automatic_complete_low_cost_uses_provider_inventory_without_reservation(): void
    {
        $u=$this->actor(['logistics.view','logistics.operate']);
        $admin=User::factory()->create(['is_active'=>true]);
        $admin->roles()->attach(Role::query()->firstOrCreate(['key'=>'role_preset_administrator'],['label'=>'管理员']));
        config(['allocation_cost_review.integration_ready'=>true,'inventory_auto_allocation.enabled'=>true,'inventory_auto_allocation.dry_run'=>false,
            'warehouse_routing.countries.DE'=>['automatic'=>true,'strategy'=>'fixed','warehouses'=>[['code'=>'DE','priority'=>1,'role'=>'primary']]],
            'xlwms.de_authoritative_auto_apply_enabled'=>false]);
        app(FxReferenceSettingsService::class)->save(['USD'=>7.5,'EUR'=>8],['USD'=>false,'EUR'=>false],null);
        $o=$this->order($u,'DE');
        $o->forceFill(['source_type' => 'website', 'workflow_status' => 'pending_allocation'])->save();
        $de=Warehouse::where('code','DE')->firstOrFail();
        $de->serviceRegions()->firstOrCreate(['country_code'=>'DE'],['priority'=>1]);
        \App\Modules\Inventory\Infrastructure\Models\InventorySyncBatch::create(['warehouse_id'=>$de->id,'source_type'=>'xlsx','sync_mode'=>'full','status'=>'confirmed','confirmed_at'=>now()]);
        foreach($o->items as $item){
            $p=Product::findOrFail($item->product_id);
            $e=ProductWeightEvidence::create(['product_id'=>$p->id,'weight_kind'=>'shipping_reference_weight','observed_weight_kg'=>0.5,'raw_sku'=>$p->sku,'source_type'=>'manual_entry','source_reference'=>'auto-cost-review-test','status'=>'adopted','reviewed_at'=>now()]);
            $p->forceFill(['shipping_weight_kg'=>0.5,'shipping_weight_evidence_id'=>$e->id,'standard_packaging_cost'=>1,'cost_currency'=>'CNY'])->save();
            \App\Modules\Inventory\Infrastructure\Models\WarehouseInventory::create(['warehouse_id'=>$de->id,'product_id'=>$item->product_id,'quantity_on_hand'=>10,'quantity_reserved'=>0,'provider_available_quantity'=>10,'provider_stock_synced_at'=>now()]);
        }
        $v=$this->version($u,'auto-cost-review-verified','approved');
        $this->rateComponent($v,'DE','DE','DHL','domestic','transport',4,null,true);
        $this->rateComponent($v,'DE','DE','DHL','domestic','handling',1,null,true);
        $this->actingAs($admin)->patchJson('/logistics/allocation-cost-review/settings',['enabled'=>true,'threshold_usd'=>20,'expected_revision'=>0])->assertOk();
        $service=app(\App\Modules\Logistics\Application\AutomaticAllocationService::class);
        $result=$service->allocate($o);
        $this->assertSame('ALREADY_RESERVED',$result['state'],json_encode($result,JSON_UNESCAPED_UNICODE));
        $this->assertSame('DE',$o->fresh()->shipment->warehouse->code);
        $this->assertDatabaseCount('inventory_reservations',0);
        $this->assertDatabaseCount('fulfillment_allocations',0);
        $this->assertDatabaseHas('audit_records',['action'=>'order.automatic_allocation_cost_checked','actor_id'=>null]);
        $this->assertFalse($service->allocate($o->fresh())['mutated']);
    }

    public function test_cost_review_complete_verified_rate_comparison_only_reports_eligible_savings(): void
    {
        $u=$this->actor(['logistics.view','logistics.operate']);
        $admin=User::factory()->create(['is_active'=>true]);
        $admin->roles()->attach(Role::query()->firstOrCreate(['key'=>'role_preset_administrator'],['label'=>'管理员']));
        config(['allocation_cost_review.integration_ready'=>true,'inventory_sku_gate.enabled'=>true,'xlwms.de_authoritative_auto_apply_enabled'=>false]);
        app(FxReferenceSettingsService::class)->save(['USD'=>7.5,'EUR'=>8],['USD'=>false,'EUR'=>false],null);
        $o=$this->order($u,'DE');
        $o->forceFill(['source_type' => 'website', 'order_kind' => 'customer', 'workflow_status' => 'pending_allocation'])->save();
        $de=Warehouse::where('code','DE')->firstOrFail();
        foreach($o->items as $item){
            $p=Product::findOrFail($item->product_id);
            $e=ProductWeightEvidence::create(['product_id'=>$p->id,'weight_kind'=>'shipping_reference_weight','observed_weight_kg'=>0.5,'raw_sku'=>$p->sku,'source_type'=>'manual_entry','source_reference'=>'cost-review-test','status'=>'adopted','reviewed_at'=>now()]);
            $p->forceFill(['shipping_weight_kg'=>0.5,'shipping_weight_evidence_id'=>$e->id,'standard_packaging_cost'=>1,'cost_currency'=>'CNY'])->save();
            \App\Modules\Inventory\Infrastructure\Models\WarehouseInventory::create(['warehouse_id'=>$de->id,'product_id'=>$item->product_id,'quantity_on_hand'=>10,'quantity_reserved'=>0,'provider_available_quantity'=>10,'provider_stock_synced_at'=>now()]);
        }
        $v=$this->version($u,'cost-review-verified','approved');
        $this->rateComponent($v,'FACTORY','DE','SPEEDA','sd_economy_battery','transport',210,null,true);
        $this->rateComponent($v,'DE','DE','DHL','domestic','transport',4,null,true);
        $this->rateComponent($v,'DE','DE','DHL','domestic','handling',1,null,true);
        $this->actingAs($admin)->patchJson('/logistics/allocation-cost-review/settings',['enabled'=>true,'threshold_usd'=>20,'expected_revision'=>0])->assertOk();
        $assignments=$o->items->map(fn($item)=>['order_item_id'=>$item->id,'source_code'=>'FACTORY'])->all();
        $url='/logistics/orders/'.$o->id.'/fulfillment-allocation';
        $q=$this->actingAs($u)->postJson($url.'/cost-preview',['mode'=>'manual','assignments'=>$assignments])->assertOk()->json();
        $this->assertEquals(210,$q['total_cny']);
        $this->postJson($url.'/manual',['assignments'=>$assignments,'cost_confirmation'=>$q['confirmation_token']])->assertOk()->assertJsonPath('status','cost_review_pending');
        $review=$o->fresh()->fulfillmentAllocation->plan_snapshot['cost_review'];
        $this->assertSame(['above_threshold'],$review['reasons']);
        $alt='/logistics/allocation-cost-review/'.$o->id.'/alternatives?fingerprint='.$review['fingerprint'];
        $result=$this->actingAs($admin)->getJson($alt)->assertOk()->json();
        $this->assertEquals(28,$result['selected_estimated_usd']);
        $cheaper=collect($result['alternatives'])->first(fn($row)=>$row['estimated_savings_usd']>0);
        $this->assertNotNull($cheaper,json_encode($result,JSON_UNESCAPED_UNICODE));
        $this->assertEquals(7.33,$cheaper['estimated_usd']);
        $this->assertEquals(20.67,$cheaper['estimated_savings_usd']);
        $this->assertDatabaseMissing('shipments',['order_id'=>$o->id]);
        // A changed quote is advisory; the administrator can approve the exact submitted route.
        DB::table('logistics_rate_bands')->whereIn('component_id', DB::table('logistics_rate_components')->where('version_id',$v)->where('warehouse_code','FACTORY')->pluck('id'))->update(['fixed_amount'=>220]);
        $decide='/logistics/allocation-cost-review/'.$o->id.'/decide';
        $submitted=$o->fresh()->fulfillmentAllocation->plan_snapshot['cost_confirmation'];
        $this->postJson($decide,['decision'=>'approve','fingerprint'=>$review['fingerprint']])->assertOk()->assertJsonPath('status','submitted');
        $snapshot=$o->fresh()->fulfillmentAllocation->plan_snapshot;
        $this->assertEquals($submitted,$snapshot['cost_confirmation']);
        $this->assertContains('total_cny',$snapshot['cost_review']['approval_price_evidence']['changed_fields']);
        $this->assertEquals(220,$snapshot['cost_review']['approval_price_evidence']['current_estimate']['total_cny']);
        $this->assertSame('FACTORY',$o->fresh()->shipment->warehouse->code);
        $this->assertDatabaseHas('audit_records',['action'=>'order.allocation_cost_review_approved','entity_id'=>(string)$o->id]);
        $this->postJson($decide,['decision'=>'approve','fingerprint'=>$review['fingerprint']])->assertStatus(409);
    }

    public function test_reviewer_can_preview_and_approve_a_changed_warehouse_without_redispatching(): void
    {
        $u=$this->actor(['logistics.view','logistics.operate']);
        $admin=User::factory()->create(['is_active'=>true]);
        $admin->roles()->attach(Role::query()->firstOrCreate(['key'=>'role_preset_administrator'],['label'=>'管理员']));
        config(['allocation_cost_review.integration_ready'=>true,'inventory_sku_gate.enabled'=>true,'xlwms.de_authoritative_auto_apply_enabled'=>false]);
        app(FxReferenceSettingsService::class)->save(['USD'=>7.5,'EUR'=>8],['USD'=>false,'EUR'=>false],null);
        $o=$this->order($u,'DE');
        $o->forceFill(['source_type' => 'website', 'order_kind' => 'customer', 'workflow_status' => 'pending_allocation'])->save();
        $de=Warehouse::where('code','DE')->firstOrFail();
        foreach($o->items as $item){
            $p=Product::findOrFail($item->product_id);
            $e=ProductWeightEvidence::create(['product_id'=>$p->id,'weight_kind'=>'shipping_reference_weight','observed_weight_kg'=>0.5,'raw_sku'=>$p->sku,'source_type'=>'manual_entry','source_reference'=>'cost-review-test','status'=>'adopted','reviewed_at'=>now()]);
            $p->forceFill(['shipping_weight_kg'=>0.5,'shipping_weight_evidence_id'=>$e->id,'standard_packaging_cost'=>1,'cost_currency'=>'CNY'])->save();
            \App\Modules\Inventory\Infrastructure\Models\WarehouseInventory::create(['warehouse_id'=>$de->id,'product_id'=>$item->product_id,'quantity_on_hand'=>10,'quantity_reserved'=>0,'provider_available_quantity'=>10,'provider_stock_synced_at'=>now()]);
        }
        $v=$this->version($u,'cost-review-verified','approved');
        $this->rateComponent($v,'FACTORY','DE','SPEEDA','sd_economy_battery','transport',210,null,true);
        $this->rateComponent($v,'DE','DE','DHL','domestic','transport',4,null,true);
        $this->rateComponent($v,'DE','DE','DHL','domestic','handling',1,null,true);
        $this->actingAs($admin)->patchJson('/logistics/allocation-cost-review/settings',['enabled'=>true,'threshold_usd'=>20,'expected_revision'=>0])->assertOk();
        $assignments=$o->items->map(fn($item)=>['order_item_id'=>$item->id,'source_code'=>'FACTORY'])->all();
        $url='/logistics/orders/'.$o->id.'/fulfillment-allocation';
        $q=$this->actingAs($u)->postJson($url.'/cost-preview',['mode'=>'manual','assignments'=>$assignments])->assertOk()->json();
        $this->assertEquals(210,$q['total_cny']);
        $this->postJson($url.'/manual',['assignments'=>$assignments,'cost_confirmation'=>$q['confirmation_token']])->assertOk()->assertJsonPath('status','cost_review_pending');
        $review=$o->fresh()->fulfillmentAllocation->plan_snapshot['cost_review'];
        $this->assertSame(['above_threshold'],$review['reasons']);

        $decide='/logistics/allocation-cost-review/'.$o->id.'/decide';
        $changes=$o->items->map(fn($item)=>['order_item_id'=>$item->id,'source_code'=>'DE'])->all();
        $submitted=$o->fresh()->fulfillmentAllocation->plan_snapshot;
        $payload=['decision'=>'preview','fingerprint'=>$review['fingerprint'],'warehouse_changes'=>$changes];
        $this->actingAs($u)->postJson($decide,$payload)->assertForbidden();
        $this->actingAs($admin)->postJson($decide,[...$payload,'fingerprint'=>str_repeat('0',64)])->assertStatus(409);
        $this->postJson($decide,$payload)->assertOk()->assertJsonPath('segments.0.source_code','DE');
        $this->assertSame($submitted,$o->fresh()->fulfillmentAllocation->plan_snapshot);
        $this->assertDatabaseMissing('shipments',['order_id'=>$o->id]);
        $this->postJson($decide,[...$payload,'decision'=>'approve','warehouse_changes'=>[['order_item_id'=>999999,'source_code'=>'DE']]])->assertStatus(422);
        $this->postJson($decide,[...$payload,'decision'=>'approve'])->assertOk()->assertJsonPath('status','submitted');
        $snapshot=$o->fresh()->fulfillmentAllocation->plan_snapshot;
        $this->assertSame('DE',$o->fresh()->shipment->warehouse->code);
        $this->assertSame('FACTORY',$snapshot['cost_review']['warehouse_edit']['submitted_segments'][0]['source_code']);
        $this->assertSame('DE',$snapshot['cost_review']['warehouse_edit']['approved_segments'][0]['source_code']);
        $this->assertSame('reviewer_approved_warehouse_edit',$snapshot['cost_confirmation']['confirmation_status']);
        $this->assertSame('manual',$o->fresh()->fulfillmentAllocation->decision_source);
        $this->assertDatabaseHas('audit_records',['action'=>'order.allocation_cost_review_warehouse_edited','entity_id'=>(string)$o->id]);
        $this->postJson($decide,[...$payload,'decision'=>'approve'])->assertStatus(409);
    }

    public function test_draft_estimates_sum_measured_items_without_reusing_moreplus_price_or_mutating_order(): void
    {
        $u = $this->actor(['logistics.view']);
        $order = $this->order($u);
        $v = $this->version($u, 'synthetic-us');
        $this->rateComponent($v, 'US-NY', 'US', 'USPS', 'ground_advantage', 'transport', 5);
        $this->rateComponent($v, 'SPEEDA-US-LA', 'US', 'USPS', 'ground_advantage', 'transport', 1);
        $this->rateComponent($v, 'FACTORY', 'US', 'SPEEDA', 'sd_economy_battery', 'transport', 10, 20);
        app(FxReferenceSettingsService::class)->save(['USD' => 7.5], ['USD' => false], null);
        $before = $order->fresh()->getAttributes();
        $url = '/logistics/orders/'.$order->id.'/fulfillment-allocation/rate-preview';
        $this->actingAs($this->actor([]))->getJson($url)->assertForbidden();
        $r = $this->actingAs($u)->getJson($url)->assertOk()->assertJsonPath('eligible_for_ranking', false)
            ->assertJsonPath('measurement.item_count', 3)->assertJsonPath('measurement.weight_kg', 1.75)->json();
        $this->assertEquals([30, 15, 16], $r['measurement']['dimensions_cm']);
        $rows = collect($r['rows'])->keyBy('warehouse_code');
        $this->assertFalse($rows->has('DE'));
        $this->assertFalse(collect($r['warehouse_rows'])->contains('warehouse_code','DE'));
        $this->assertSame('draft_reference', $rows['US-NY']['status']);
        $this->assertEquals(37.5, $rows['US-NY']['amount_cny']);
        $this->assertSame(2, $rows['US-NY']['extra_item_usd']);
        $this->assertSame('rate_scope_missing', $rows['US-LA']['reason']);
        $this->assertNull($rows['US-LA']['amount_cny']);
        $this->assertEquals(45, $rows['FACTORY']['amount_cny']);
        $this->assertSame($before, $order->fresh()->getAttributes());
        $this->assertDatabaseCount('fulfillment_allocations', 0);
        // A deleted draft route must not resurrect an older rate.
        $this->version($u, 'synthetic-us', 'draft', 2);
        $result = $this->actingAs($u)->getJson($url)->assertOk()->json();
        $this->assertSame('rate_scope_missing', collect($result['rows'])->firstWhere('warehouse_code', 'US-NY')['reason']);
    }

    public function test_approved_rate_requires_exact_version_confirmation_and_missing_measurements_block(): void
    {
        $u = $this->actor(['logistics.view']);
        $o = $this->order($u, 'DE');
        $v = $this->version($u, 'synthetic-de', 'approved');
        $this->rateComponent($v, 'DE', 'DE', 'DHL', 'domestic', 'transport', 4, null, true);
        $this->rateComponent($v, 'DE', 'DE', 'DHL', 'domestic', 'handling', 1, null, true);
        app(FxReferenceSettingsService::class)->save(['USD' => 7.5, 'EUR' => 8], ['USD' => false, 'EUR' => false], null);
        $url = '/logistics/orders/'.$o->id.'/fulfillment-allocation/rate-preview';
        $this->actingAs($u)->getJson($url)->assertOk()->assertJsonPath('rows.0.reason', 'eligibility_unconfirmed');
        $this->actingAs($u)->getJson($url.'?confirmed_scope='.urlencode('DE|DHL|domestic|999'))->assertOk()->assertJsonPath('rows.0.reason', 'eligibility_unconfirmed');
        $r = $this->actingAs($u)->getJson($url.'?confirmed_scope='.urlencode('DE|DHL|domestic|'.$v))->assertOk()->assertJsonPath('rows.0.status', 'approved_reference')->assertJsonPath('eligible_for_ranking', false)->json();
        $this->assertEquals(55, $r['rows'][0]['amount_cny']); // EUR 5 + USD 2; no double charge
        $missing = $this->order($u, 'DE', false);
        $this->actingAs($u)->getJson('/logistics/orders/'.$missing->id.'/fulfillment-allocation/rate-preview')->assertOk()->assertJsonPath('reason', 'missing_packaging_standard')->assertJsonCount(0, 'rows');
        $o->items()->first()->update(['sku' => 'gift', 'source_sku' => 'gift']);
        $this->actingAs($u)->getJson($url)->assertOk()->assertJsonPath('reason', 'unresolved_product')->assertJsonCount(0, 'rows');
        $this->assertDatabaseCount('fulfillment_allocations', 0);
    }

    public function test_product_weight_fallback_and_missing_dimensions_are_partial_not_official_totals(): void
    {
        $u = $this->actor(['logistics.view']);
        $o = $this->order($u, 'US', false);
        $items = $o->items()->get();
        Product::whereKey($items[0]->product_id)->update(['weight_kg' => 0.5, 'length_cm' => 20, 'width_cm' => 15, 'height_cm' => 5]);
        Product::whereKey($items[1]->product_id)->update(['weight_kg' => 0.75]);
        $v = $this->version($u, 'synthetic-factory');
        $this->rateComponent($v, 'FACTORY', 'US', 'SPEEDA', 'sd_economy_battery', 'transport', 10, 20);
        $url = '/logistics/orders/'.$o->id.'/fulfillment-allocation/rate-preview';
        $r = $this->actingAs($u)->getJson($url)->assertOk()->assertJsonPath('measurement.basis', 'weight_only_reference')->assertJsonPath('measurement.dimensions_cm', null)->json();
        $this->assertEqualsWithDelta(2.1, $r['measurement']['weight_kg'], 0.000001);
        $row = collect($r['rows'])->firstWhere('warehouse_code', 'FACTORY');
        $this->assertSame('weight_only_reference', $row['status']);
        $this->assertEqualsWithDelta(52, $row['amount_cny'], 0.000001);
        $this->assertEqualsCanonicalizing($items->pluck('product_id')->all(), $r['missing_product_ids']);
        $this->assertSame('product_weight_plus_20_percent', $r['measurement_evidence'][0]['weight_source']);
        Product::whereKey($items[1]->product_id)->update(['length_cm' => 30, 'width_cm' => 10, 'height_cm' => 6]);
        $r = $this->actingAs($u)->getJson($url)->assertOk()->assertJsonPath('measurement.basis', 'weight_only_reference')->assertJsonPath('measurement.dimensions_cm', null)->json();
        $this->assertSame('missing', $r['measurement_evidence'][0]['dimension_source']);
        $this->assertEqualsWithDelta(2.1, $r['measurement']['weight_kg'], 0.000001);
        $this->assertEqualsCanonicalizing($items->pluck('product_id')->all(), $r['missing_product_ids']);
        $this->assertDatabaseCount('fulfillment_allocations', 0);
    }

    private function publicUspsRates(User $u): array
    {
        $v = $this->version($u, 'usps_public_20261004');
        DB::table('logistics_rate_versions')->where('id', $v)->update([
            'effective_from' => '2026-10-04', 'effective_until' => '2027-01-16',
            'notes' => json_encode(['usps_zone_chart_sync' => ['valid_until' => '2026-12-30']]),
        ]);

        $origins = [
            ['US-LA', 'us-la', '90703', '907', '8'],
            ['US-NY', 'us-ny', '07624', '076', '2'],
            ['US-SM', 'us-sm', '91767', '917', '8'],
            ['US-AMZ', 'us-amz', '90703', '907', '8'],
        ];
        foreach ($origins as [$code, $slug, $zip, $prefix, $zone]) {
            Warehouse::query()->updateOrCreate(['code' => $code], [
                'slug' => $slug, 'name' => $code, 'country_code' => 'US',
                'postal_code' => $zip, 'is_active' => true,
            ]);
            DB::table('logistics_rate_zones')->insert([
                'version_id' => $v, 'zone_key' => 'usps.'.strtolower($code).'.*.range.100-212',
                'warehouse_code' => $code, 'carrier' => 'USPS', 'service' => '*', 'destination_country' => 'US',
                'postal_match_type' => 'range', 'postal_start' => '100', 'postal_end' => '212',
                'zone_label' => $zone, 'review_status' => 'verified', 'source_sheet' => 'USPS Zone Chart 2026-11-01',
                'source_cells' => 'GetZoneChart/'.$prefix.'/Column0:0',
            ]);
        }
        $this->rateComponent($v, 'USPS-PUBLIC', 'US', 'USPS', 'priority', 'transport', 10, null, false, '2');
        $this->rateComponent($v, 'USPS-PUBLIC', 'US', 'USPS', 'priority', 'transport', 16, null, false, '8');
        app(FxReferenceSettingsService::class)->save(['USD' => 7.5], ['USD' => false], null);

        return $origins;
    }

    public function test_cost_scope_rejects_unclassified_and_derived_identity(): void
    {
        $policy = app(\App\Modules\Logistics\Application\AllocationCostReviewPolicy::class);
        foreach (['unknown', null, 'manual_other', 'manual', 'collaboration'] as $source) {
            $order = (new Order)->setRawAttributes(['source_type' => $source, 'order_kind' => 'customer']);
            $this->assertFalse($policy->includesRoot($order));
        }
        $derived = (new Order)->setRawAttributes(['source_type' => 'woocommerce', 'order_kind' => 'customer', 'fulfillment_parent_id' => 1]);
        $this->assertFalse($policy->includesRoot($derived));
        $legacy = $this->order($this->actor(['logistics.view']));
        $this->assertFalse($policy->includesRoot($legacy));
        $legacy->externalReferences()->create(['provider' => 'woocommerce', 'reference' => '1234567']);
        $this->assertTrue($policy->includesRoot($legacy));
    }

    public function test_cost_review_usps_reference_is_advisory_only_on_verified_weight_and_price(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 10));
        $u = $this->actor(['logistics.view', 'logistics.operate']);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->roles()->attach(Role::query()->firstOrCreate(['key' => 'role_preset_administrator'], ['label' => '管理员']));
        config(['allocation_cost_review.integration_ready' => true]);
        $this->publicUspsRates($u);
        $this->actingAs($admin)->patchJson('/logistics/allocation-cost-review/settings', [
            'enabled' => true, 'threshold_usd' => 20, 'expected_revision' => 0,
        ])->assertOk();
        foreach ([
            ['woocommerce', 20, true, 'submitted'],
            ['kol', 19.99, true, 'submitted'],
            ['website', 10, true, 'submitted'],
            ['kol', 20.01, true, 'cost_review_pending'],
            ['website', 10, false, 'cost_review_pending'],
            ['manual', 21, true, 'cost_review_pending'],
            ['collaboration', 10, true, 'submitted'],
            ['collaboration', 25, false, 'submitted'],
            ['manual_other', 25, false, 'submitted'],
        ] as [$source, $price, $verified, $expected]) {
            $o = $this->order($u, 'US', false);
            $o->forceFill(['source_type' => $source, 'order_kind' => in_array($source, ['kol', 'manual'], true) ? 'kol_fulfillment' : 'customer',
                'collaboration_partner_id' => $source === 'collaboration'
                    ? \App\Modules\Orders\Infrastructure\Models\OrderCollaborationPartner::where('code', 'CHUNYI')->firstOrFail()->id : null,
                'workflow_status' => 'pending_allocation'])->save();
            if ($source === 'woocommerce') {
                $o->financials()->create(['currency' => 'USD', 'provider_order_total' => '20.00', 'paid_at' => now(), 'provider_order_status' => 'processing']);
            }
            foreach ($o->items as $item) {
                $product = Product::findOrFail($item->product_id);
                $product->forceFill(['weight_kg' => 0.5])->save();
                if ($verified) {
                    $e = ProductWeightEvidence::create(['product_id' => $product->id, 'weight_kind' => 'shipping_reference_weight',
                        'observed_weight_kg' => 0.5, 'raw_sku' => $product->sku, 'source_type' => 'manual_entry',
                        'source_reference' => 'synthetic', 'status' => 'adopted', 'reviewed_at' => now()]);
                    $product->forceFill(['shipping_weight_kg' => 0.5, 'shipping_weight_evidence_id' => $e->id])->save();
                }
            }
            DB::table('logistics_rate_bands')->whereIn('component_id', DB::table('logistics_rate_components')
                ->where('warehouse_code', 'USPS-PUBLIC')->pluck('id'))->update(['fixed_amount' => $price]);
            $url = '/logistics/orders/'.$o->id.'/fulfillment-allocation';
            $assignments = $o->items->map(fn ($item) => ['order_item_id' => $item->id, 'source_code' => 'US-NY',
                'carrier' => 'USPS', 'service' => 'Priority Mail'])->all();
            $quote = $this->actingAs($u)->postJson($url.'/cost-preview', ['mode' => 'manual', 'assignments' => $assignments])
                ->assertOk()->assertJsonPath('groups.0.reason', 'public_usps_weight_only_reference')->json();
            $this->assertEquals($price, $quote['groups'][0]['native_totals']['USD']);
            if ($source === 'woocommerce') {
                $policy = app(\App\Modules\Logistics\Application\AllocationCostReviewPolicy::class);
                $result = $policy->assessSubmission($o, 20, $quote, 7.5);
                $this->assertSame(['public_usps_weight_only_reference'], $result['warnings']);
                $this->assertNull($result['estimated_total_usd']);
                $this->assertTrue($policy->assessSubmission($o, 19.99, $quote, 7.5)['requires_review']);
                $this->assertTrue($policy->assessSubmission($o, 20, $quote, null)['requires_review']);
                foreach (['rate.carrier' => 'GOFO', 'native_totals.USD' => null, 'native_totals.EUR' => 1,
                    'measurement.weight_kg' => null, 'measurement_evidence.0.weight_source' => 'missing',
                    'amount_cny' => null, 'fx.stale' => true, 'rate.reason' => 'dimensions_unavailable'] as $key => $value) {
                    $bad = $quote;
                    data_set($bad, 'groups.0.'.$key, $value);
                    $this->assertTrue($policy->assessSubmission($o, 20, $bad, 7.5)['requires_review'], $key);
                }
                foreach ([0, -1, INF, NAN, '20 USD'] as $invalid) {
                    $bad = $quote;
                    $bad['groups'][0]['native_totals']['USD'] = $bad['groups'][0]['rate']['native_totals']['USD'] = $invalid;
                    $this->assertTrue($policy->assessSubmission($o, 20, $bad, 7.5)['requires_review']);
                }
                $multi = $quote;
                $multi['groups'][] = [...$quote['groups'][0], 'warehouse_code' => 'US-LA'];
                $this->assertContains('multiple_warehouses', $policy->assessSubmission($o, 20, $multi, 7.5)['reasons']);
            }
            $this->postJson($url.'/manual', ['assignments' => $assignments, 'cost_confirmation' => $quote['confirmation_token']])
                ->assertOk()->assertJsonPath('status', $expected);
            $saved = $o->fresh()->fulfillmentAllocation->plan_snapshot;
            $this->assertSame('partial_reference', $saved['cost_confirmation']['groups'][0]['status']);
            $this->assertNull($saved['cost_confirmation']['total_cny']);
            if ($expected === 'cost_review_pending') {
                $this->assertSame(['incomplete_cost'], $saved['cost_review']['reasons']);
                if ($price > 20) {
                    $this->assertTrue(app(\App\Modules\Logistics\Application\AllocationCostReviewPolicy::class)
                        ->assessSubmission($o, 30, $quote, 7.5)['requires_review']);
                }
            }
        }
        $this->assertDatabaseCount('order_cost_entries', 0);
    }

    public function test_public_usps_postage_is_reused_for_each_warehouse_in_allocation_preview_without_extra_item_markup(): void
    {
        // The immutable fixture's zone chart ends 2026-12-30; test inside that actual window.
        // Production stays fail-closed after expiry.
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-15 12:00:00'));
        $u = $this->actor(['logistics.view', 'logistics.operate']);
        $o = $this->order($u);
        $origins = $this->publicUspsRates($u);

        $url = '/logistics/orders/'.$o->id.'/fulfillment-allocation/rate-preview';
        $result = $this->actingAs($u)->getJson($url)->assertOk()
            ->assertJsonPath('eligible_for_ranking', false)->json();
        $rows = collect($result['rows']);
        $la = $rows->firstWhere('warehouse_code', 'US-LA');
        $ny = $rows->firstWhere('warehouse_code', 'US-NY');
        $sm = $rows->firstWhere('warehouse_code', 'US-SM');
        $amazon = $rows->firstWhere('warehouse_code', 'US-AMZ');
        foreach ([$la, $ny, $sm, $amazon] as $row) {
            $this->assertSame('draft_reference', $row['status'], json_encode($row, JSON_UNESCAPED_UNICODE));
            $this->assertSame('usps_public_20261004', $row['book_key']);
            $this->assertNull($row['extra_item_usd']);
            $this->assertSame('10001', $o->address->postal_code);
        }
        $this->assertSame('8', $la['zone']);
        $this->assertSame('90703', $la['origin_zip']);
        $this->assertEquals(120, $la['amount_cny']);
        $this->assertSame('2', $ny['zone']);
        $this->assertSame('07624', $ny['origin_zip']);
        $this->assertEquals(75, $ny['amount_cny']);
        $this->assertSame('8', $sm['zone']);
        $this->assertSame('8', $amazon['zone']);

        $items = $o->items()->get()->map(fn ($i) => ['order_item_id' => $i->id,
            'resolved_product_id' => $i->product_id, 'resolved_fulfillment_sku' => $i->sku,
            'quantity' => $i->quantity])->all();
        $plan = ['segments' => [['source_code' => 'US-LA', 'carrier' => 'USPS', 'service' => 'Priority Mail', 'items' => $items]]];
        $confirmation = app(\App\Modules\Logistics\Application\AllocationPlanCostConfirmation::class)->quote($o, $plan, $u);
        $group = $confirmation['groups'][0];
        $this->assertSame('partial_reference', $group['status']);
        $this->assertEquals(16, $group['native_totals']['USD']); // No per-extra-item markup on public USPS postage.
        $this->assertNull($confirmation['total_cny']);
        $this->assertTrue($confirmation['estimate_only']);
        $this->assertDatabaseCount('order_cost_entries', 0);
        $this->assertDatabaseCount('fulfillment_allocations', 0);

        // The same warehouse-specific public zone chart must also support a weight-only advisory quote.
        foreach ($o->items as $item) {
            ProductPackagingProfile::where('product_id', $item->product_id)->delete();
            Product::whereKey($item->product_id)->update(['weight_kg' => 0.561]);
        }
        $reference = $this->actingAs($u)->getJson($url)->assertOk()
            ->assertJsonPath('measurement.basis', 'weight_only_reference')
            ->assertJsonPath('eligible_for_ranking', false)->json();
        foreach ($origins as [$code, $slug, $zip, $zonePrefix, $zone]) {
            $row = collect($reference['rows'])->firstWhere('warehouse_code', $code);
            $this->assertSame('weight_only_reference', $row['status']);
            $this->assertSame('public_usps_weight_only_reference', $row['reason']);
            $this->assertSame($zone, $row['zone']);
            $this->assertEquals($zone === '2' ? 75 : 120, $row['amount_cny']);
            $this->assertNull($row['extra_item_usd']);
            $this->assertNull($row['components'][0]['dimensional_weight']);
        }
        $partial = app(\App\Modules\Logistics\Application\AllocationPlanCostConfirmation::class)->quote($o->fresh(), $plan, $u);
        $this->assertSame('partial_reference', $partial['groups'][0]['status']);
        $this->assertEquals(120, $partial['groups'][0]['amount_cny']);
        $this->assertNull($partial['total_cny']);
        $this->assertDatabaseCount('order_cost_entries', 0);
        $this->assertDatabaseCount('fulfillment_allocations', 0);
    }

    public function test_priority_draft_is_selected_exactly_and_remains_partial_snapshot_not_actual_cost(): void
    {
        $u = $this->actor(['logistics.view', 'logistics.operate']);
        $o = $this->order($u);
        $v = $this->version($u, 'synthetic-usps-reference');
        $this->rateComponent($v, 'US-LA', 'US', 'USPS', 'priority', 'transport', 11);
        $this->rateComponent($v, 'US-LA', 'US', 'USPS', 'ground_advantage', 'transport', 5);
        app(FxReferenceSettingsService::class)->save(['USD' => 7.5], ['USD' => false], null);
        $items = $o->items()->get()->map(fn ($i) => ['order_item_id' => $i->id,
            'resolved_product_id' => $i->product_id, 'resolved_fulfillment_sku' => $i->sku,
            'quantity' => $i->quantity])->all();
        $plan = ['segments' => [['source_code' => 'US-LA', 'carrier' => 'USPS', 'service' => 'Priority Mail', 'items' => $items]]];
        $service = app(\App\Modules\Logistics\Application\AllocationPlanCostConfirmation::class);
        $quote = $service->quote($o, $plan, $u);
        $this->assertSame('priority', $quote['groups'][0]['rate']['service']);
        $this->assertSame('partial_reference', $quote['groups'][0]['status']);
        $this->assertEquals(13, $quote['groups'][0]['native_totals']['USD']); // transport plus existing extra-item rule
        $this->assertNull($quote['total_cny']);
        $this->assertTrue($quote['estimate_only']);
        $snapshot = $service->confirm($o, $plan, $u, $quote['confirmation_token']);
        $this->assertSame('priority', $snapshot['groups'][0]['rate']['service']);
        $this->assertSame('confirmed', $snapshot['confirmation_status']);
        $this->assertDatabaseCount('order_cost_entries', 0);
        $plan['segments'][0]['service'] = 'Ground Advantage';
        $other = $service->quote($o, $plan, $u);
        $this->assertSame('ground_advantage', $other['groups'][0]['rate']['service']);
        $this->assertEquals(7, $other['groups'][0]['native_totals']['USD']);
        $plan['segments'][0]['service'] = 'unknown';
        $this->assertNull($service->quote($o, $plan, $u)['groups'][0]['rate']);
    }

    public function test_split_cost_confirmation_is_actor_and_plan_bound_and_unknown_cost_is_not_zero(): void
    {
        $u = $this->actor(['logistics.view', 'logistics.operate']);
        $o = $this->order($u);
        $items = $o->items()->orderBy('id')->get();
        $v = $this->version($u, 'synthetic-factory');
        $this->rateComponent($v, 'FACTORY', 'US', 'SPEEDA', 'sd_economy_battery', 'transport', 10, 20);
        $assignments = [['order_item_id' => $items[0]->id, 'source_code' => 'FACTORY'], ['order_item_id' => $items[1]->id, 'source_code' => 'US-LA']];
        $url = '/logistics/orders/'.$o->id.'/fulfillment-allocation';
        $viewer = $this->actor(['logistics.view']);
        $this->actingAs($viewer)->postJson($url.'/cost-preview', ['mode' => 'manual', 'assignments' => $assignments])->assertForbidden();
        $quote = $this->actingAs($u)->postJson($url.'/cost-preview', ['mode' => 'manual', 'assignments' => $assignments])->assertOk()
            ->assertJsonPath('requires_confirmation', true)->assertJsonPath('total_cny', null)->assertJsonPath('unknown_group_count', 1)->json();
        $this->assertEqualsWithDelta(30, $quote['known_subtotal_cny'], 0.001);
        $this->assertEqualsWithDelta(45, $quote['factory_default_reference']['amount_cny'], 0.001);
        $this->assertSame(2, $quote['groups'][0]['items'][0]['quantity']);
        $this->assertNull($quote['groups'][1]['amount_cny']);
        $this->assertDatabaseCount('fulfillment_allocations', 0);
        $this->actingAs($u)->postJson($url.'/manual', ['assignments' => $assignments])->assertUnprocessable()->assertJsonValidationErrors('cost_confirmation');
        $other = $this->actor(['logistics.view', 'logistics.operate']);
        $this->actingAs($other)->postJson($url.'/manual', ['assignments' => $assignments, 'cost_confirmation' => $quote['confirmation_token']])->assertUnprocessable()->assertJsonValidationErrors('cost_confirmation');
        $this->actingAs($u)->postJson($url.'/manual', ['assignments' => [['order_item_id' => $items[0]->id, 'source_code' => 'US-LA'], ['order_item_id' => $items[1]->id, 'source_code' => 'FACTORY']], 'cost_confirmation' => $quote['confirmation_token']])->assertUnprocessable()->assertJsonValidationErrors('cost_confirmation');
        DB::table('logistics_rate_bands')->whereIn('component_id', DB::table('logistics_rate_components')->where('version_id', $v)->pluck('id'))->update(['fixed_amount' => 11]);
        $this->actingAs($u)->postJson($url.'/manual', ['assignments' => $assignments, 'cost_confirmation' => $quote['confirmation_token']])->assertUnprocessable()->assertJsonValidationErrors('cost_confirmation');
        $this->assertDatabaseCount('fulfillment_allocations', 0);
        $quote = $this->actingAs($u)->postJson($url.'/cost-preview', ['mode' => 'manual', 'assignments' => $assignments])->assertOk()->json();
        $this->actingAs($u)->postJson($url.'/manual', ['assignments' => $assignments, 'cost_confirmation' => $quote['confirmation_token']])->assertOk();
        $snapshot = $o->fresh()->fulfillmentAllocation->plan_snapshot['cost_confirmation'];
        $this->assertSame('confirmed', $snapshot['confirmation_status']);
        $this->assertSame($u->id, $snapshot['confirmed_by']);
        $this->assertEqualsWithDelta(31, $snapshot['known_subtotal_cny'], 0.001);
        $this->assertNull($snapshot['total_cny']);
        $this->assertStringContainsString('+08:00', $snapshot['confirmed_at']);
        $this->assertArrayNotHasKey('confirmation_token', $snapshot);
        $this->assertCount(2, $o->fresh()->fulfillmentChildren);
        $audit = AuditRecord::query()
            ->where('entity_id', (string) $o->id)->where('action', 'order.allocation_cost_confirmed')->sole();
        $this->assertSame((int) $u->id, (int) $audit->actor_id);
        $this->assertSame('confirmed', $audit->after['confirmation_status']);
        $this->assertEquals($snapshot, $audit->after);

    }

    public function test_quick_and_batch_share_confirmation_gate_but_missing_weights_allow_submission(): void
    {
        $u = $this->actor(['logistics.view', 'logistics.operate']);
        $o = $this->order($u);
        $unknown = $this->order($u, 'US', false);
        $v = $this->version($u, 'synthetic-factory');
        $this->rateComponent($v, 'FACTORY', 'US', 'SPEEDA', 'sd_economy_battery', 'transport', 10, 20);
        $factory = DB::table('warehouses')->where('code', 'FACTORY')->value('id');
        $assignments = $o->items()->get()->map(fn ($i) => ['order_item_id' => $i->id, 'warehouse_id' => $factory])->all();
        $url = '/logistics/orders/'.$o->id.'/fulfillment-allocation';
        $quote = $this->actingAs($u)->postJson($url.'/cost-preview', ['mode' => 'quick', 'assignments' => $assignments])->assertOk()->json();
        $this->assertTrue($quote['requires_confirmation']);
        $this->actingAs($u)->postJson($url.'/quick', ['assignments' => $assignments])->assertUnprocessable()->assertJsonValidationErrors('cost_confirmation');
        $body = ['order_ids' => [$o->id, $unknown->id], 'action' => 'warehouse', 'warehouse_code' => 'FACTORY', 'confirmed' => true];
        $r = $this->actingAs($u)->postJson('/logistics/wait-stock/batch-allocation/cost-preview', $body)->assertOk()->json('results');
        $this->assertTrue($r[0]['quote']['requires_confirmation']);
        $this->assertFalse($r[1]['quote']['requires_confirmation']);
        $this->actingAs($u)->postJson('/logistics/wait-stock/batch-allocation', $body)->assertOk()->assertJsonPath('succeeded', 1)->assertJsonPath('failed', 1);
        $this->assertNull($o->fresh()->fulfillmentAllocation);
        $this->assertSame('skipped_unavailable', $unknown->fresh()->fulfillmentAllocation->plan_snapshot['cost_confirmation']['confirmation_status']);
        $this->actingAs($u)->postJson($url.'/quick', ['assignments' => $assignments, 'cost_confirmation' => $quote['confirmation_token']])->assertRedirect();
        $this->assertSame('confirmed', $o->fresh()->fulfillmentAllocation->plan_snapshot['cost_confirmation']['confirmation_status']);
    }

    public function test_recommended_and_batch_recommended_use_same_resolved_snapshot(): void
    {
        $u = $this->actor(['logistics.view', 'logistics.operate']);
        $orders = [$this->order($u, 'DE'), $this->order($u, 'DE')];
        $v = $this->version($u, 'synthetic-factory');
        $this->rateComponent($v, 'FACTORY', 'DE', 'SPEEDA', 'sd_economy_battery', 'transport', 10, 20);
        app(FxReferenceSettingsService::class)->save(['USD' => 7.5, 'EUR' => 8], ['USD' => false, 'EUR' => false], null);
        $keys = [];
        foreach ($orders as $o) {
            foreach ($o->items()->get() as $item) {
                $p = Product::findOrFail($item->product_id);
                $e = ProductWeightEvidence::create([
                    'product_id' => $p->id, 'weight_kind' => 'shipping_reference_weight', 'observed_weight_kg' => 0.5,
                    'raw_sku' => $p->sku, 'source_type' => 'manual_entry', 'source_reference' => 'cost-recommended-fixture',
                    'status' => 'adopted', 'reviewed_at' => now(),
                ]);
                $p->forceFill(['shipping_weight_kg' => 0.5, 'shipping_weight_evidence_id' => $e->id,
                    'standard_packaging_cost' => 1, 'cost_currency' => 'CNY'])->save();
            }
            $order = $o->fresh(['items', 'address']);
            $items = $order->items->map(fn ($i) => ['product_id' => $i->product_id, 'quantity' => $i->quantity, 'sku' => $i->sku])->all();
            $preview = app(FulfillmentPlanPreviewService::class)->preview('DE', $items);
            $decision = app(FulfillmentAllocationDecisionService::class)->present($order, $preview);
            $this->assertTrue($decision['can_use_recommendation'], json_encode($decision['manual_reasons']));
            $keys[$o->id] = $decision['recommended_plan_key'];
        }
        [$o,$b] = $orders;
        $url = '/logistics/orders/'.$o->id.'/fulfillment-allocation';
        $body = ['mode' => 'recommended', 'plan_key' => $keys[$o->id]];
        $quote = $this->actingAs($u)->postJson($url.'/cost-preview', $body)->assertOk()->assertJsonPath('requires_confirmation', true)->json();
        $this->assertDatabaseCount('fulfillment_allocations', 0);
        $this->actingAs($u)->postJson($url.'/recommended', ['plan_key' => $keys[$o->id]])->assertUnprocessable()->assertJsonValidationErrors('cost_confirmation');
        $response = $this->actingAs($u)->postJson($url.'/recommended', ['plan_key' => $keys[$o->id], 'cost_confirmation' => $quote['confirmation_token']]);
        $this->assertSame(200, $response->status(), $response->getContent());
        $saved = $o->fresh()->fulfillmentAllocation->plan_snapshot['cost_confirmation'];
        $this->assertSame('confirmed', $saved['confirmation_status']);
        $this->assertEquals($quote['known_subtotal_cny'], $saved['known_subtotal_cny']);
        $body = ['order_ids' => [$b->id], 'action' => 'recommend', 'plan_keys' => [$b->id => $keys[$b->id]], 'confirmed' => true];
        $quote = $this->actingAs($u)->postJson('/logistics/wait-stock/batch-allocation/cost-preview', $body)->assertOk()->assertJsonPath('results.0.ok', true)->json('results.0.quote');
        $this->actingAs($u)->postJson('/logistics/wait-stock/batch-allocation', $body)->assertOk()->assertJsonPath('failed', 1);
        $this->actingAs($u)->postJson('/logistics/wait-stock/batch-allocation', [...$body, 'cost_tokens' => [$b->id => $quote['confirmation_token']]])->assertOk()->assertJsonPath('succeeded', 1);
        $this->assertSame('confirmed', $b->fresh()->fulfillmentAllocation->plan_snapshot['cost_confirmation']['confirmation_status']);
    }

    public function test_warehouse_display_returns_one_lowest_comparable_cargo_reference_without_changing_full_rate_rows(): void
    {
        $u = $this->actor(['logistics.view']);
        $o = $this->order($u, 'DE');
        $v = $this->version($u, 'synthetic-display');
        $this->rateComponent($v, 'FACTORY', 'DE', 'SPEEDA', 'sd_standard_battery', 'transport', 169);
        $this->rateComponent($v, 'FACTORY', 'DE', 'SPEEDA', 'sd_economy_battery', 'transport', 132);
        $this->rateComponent($v, 'FACTORY', 'DE', 'SPEEDA', 'sd_economy_general', 'transport', 107);
        $this->rateComponent($v, 'DE', 'DE', 'DHL', 'domestic', 'transport', 5);
        $this->rateComponent($v, 'DE', 'DE', 'DHL', 'international', 'transport', 6);
        app(FxReferenceSettingsService::class)->save(['EUR' => 8], ['EUR' => false], null);
        $url = '/logistics/orders/'.$o->id.'/fulfillment-allocation/rate-preview';
        $r = $this->actingAs($u)->getJson($url)->assertOk()->assertJsonCount(5, 'rows')->assertJsonCount(2, 'warehouse_rows')->json();
        $rows = collect($r['warehouse_rows'])->keyBy('warehouse_code');
        $this->assertSame('sd_economy_battery', $rows['FACTORY']['service']);
        $this->assertEquals(132, $rows['FACTORY']['amount_cny']);
        $this->assertSame('domestic', $rows['DE']['service']);
        Product::whereIn('id', $o->items()->pluck('product_id'))->update(['has_battery' => false]);
        $r = $this->actingAs($u)->getJson($url)->assertOk()->json();
        $this->assertSame('sd_economy_general', collect($r['warehouse_rows'])->firstWhere('warehouse_code', 'FACTORY')['service']);
        $this->assertEquals(132, $r['factory_default_reference']['amount_cny']);
        Product::whereKey($o->items()->first()->product_id)->update(['has_liquid' => true]);
        $r = $this->actingAs($u)->getJson($url)->assertOk()->json();
        $factory = collect($r['warehouse_rows'])->firstWhere('warehouse_code', 'FACTORY');
        $this->assertNull($factory['amount_cny']);
        $this->assertSame('cargo_or_route_unverified',$factory['reason']);
        $this->assertDatabaseCount('fulfillment_allocations',0);
    }
}
