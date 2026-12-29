<?php

namespace Tests\Feature\Logistics;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Logistics\Infrastructure\Models\ManualRestockRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

final class ManualRestockRecordsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_authorized_operator_can_create_edit_filter_and_export_records(): void
    {
        $user=$this->staff(['logistics.view','logistics.operate']);
        $data=[
            'department'=>'007','ordered_on'=>'2026-12-15','product_name'=>'Sample SKU','material_number'=>'00123',
            'monthly_average'=>'1500+','order_quantity'=>500,'remark'=>'=1+1','business_received_on'=>null,'progress'=>'ordered',
        ];
        $this->actingAs($user)->post('/logistics/restock/records',$data)->assertRedirect();
        $row=ManualRestockRecord::query()->sole();
        $this->assertSame(1,$row->revision);
        $this->assertSame($user->id,(int)$row->created_by);
        $this->assertDatabaseHas('audit_records',['action'=>'restock.manual_record_created','entity_id'=>(string)$row->id]);
        $this->get('/logistics/restock/records?department=007&search=00123')->assertOk()->assertInertia(fn(Assert $page)=>$page
            ->component('SCM/RestockRecords')->where('records.total',1)->where('records.data.0.ordered_on','2026-12-15')
            ->where('records.data.0.material_number','00123')->where('records.data.0.monthly_average','1500+')->where('canEdit',true));
        $this->patch('/logistics/restock/records/'.$row->id,[...$data,'revision'=>1,'progress'=>'received','business_received_on'=>'2027-01-05'])->assertRedirect();
        $this->assertSame('received',$row->fresh()->progress);
        $this->assertSame(2,$row->fresh()->revision);
        $this->patch('/logistics/restock/records/'.$row->id,[...$data,'revision'=>1])->assertSessionHasErrors('revision');
        $this->assertSame('received',$row->fresh()->progress);
        $response=$this->get('/logistics/restock/records/export?department=007')->assertOk();
        $this->assertStringContainsString('spreadsheetml.sheet',(string)$response->headers->get('Content-Type'));
        $tmp=tempnam(sys_get_temp_dir(),'restock-records-');
        try {
            file_put_contents($tmp,$response->streamedContent());
            $book=IOFactory::load($tmp);
            $sheet=$book->getActiveSheet();
            $this->assertSame(['下单部门','下单时间','SKU','产品名','物料号','月均（含分销）','下单数量','备注','商务入库时间','备货进度'],$sheet->rangeToArray('A1:J1')[0]);
            $this->assertSame('00123',$sheet->getCell('E2')->getValue());
            $this->assertSame('1500+',$sheet->getCell('F2')->getValue());
            $this->assertSame(500,$sheet->getCell('G2')->getValue());
            $this->assertSame(DataType::TYPE_STRING,$sheet->getCell('H2')->getDataType());
            $this->assertSame('2027-01-05',$sheet->getCell('I2')->getValue());
            $this->assertSame('已入库',$sheet->getCell('J2')->getValue());
            $book->disconnectWorksheets();
        } finally { @unlink($tmp); }
    }

    public function test_cancelled_progress_can_be_saved_filtered_and_exported_without_deletion(): void
    {
        $user=$this->staff(['logistics.view','logistics.operate']);
        $data=['department'=>'007','ordered_on'=>'2026-12-28','product_name'=>'Synthetic order','material_number'=>'001','order_quantity'=>7,'progress'=>'ordered'];
        $this->actingAs($user)->post('/logistics/restock/records',$data)->assertRedirect();
        $row=ManualRestockRecord::query()->sole();
        $this->patch('/logistics/restock/records/'.$row->id,[...$data,'revision'=>1,'progress'=>'cancelled'])->assertRedirect();
        $this->assertDatabaseCount('manual_restock_records',1);
        $this->assertSame('cancelled',$row->fresh()->progress);
        $this->assertSame(7,$row->fresh()->order_quantity);
        $this->assertSame(2,$row->fresh()->revision);
        $this->get('/logistics/restock/records?progress=cancelled')->assertOk()->assertInertia(fn(Assert $p)=>$p
            ->where('records.total',1)->where('records.data.0.progress','cancelled')->where('progressLabels.cancelled','已取消'));
        $this->get('/logistics/restock/records?progress=ordered')->assertOk()->assertInertia(fn(Assert $p)=>$p->where('records.total',0));
        $response=$this->get('/logistics/restock/records/export?progress=cancelled')->assertOk();
        $tmp=tempnam(sys_get_temp_dir(),'restock-cancelled-');
        try {
            file_put_contents($tmp,$response->streamedContent());
            $book=IOFactory::load($tmp);
            $this->assertSame('已取消',$book->getActiveSheet()->getCell('J2')->getValue());
            $book->disconnectWorksheets();
        } finally { @unlink($tmp); }
        $this->assertDatabaseHas('audit_records',['action'=>'restock.manual_record_updated','entity_id'=>(string)$row->id]);
    }

    public function test_permissions_and_input_validation(): void
    {
        $viewer=$this->staff(['logistics.view']);
        $none=$this->staff([]);
        $operator=$this->staff(['logistics.view','logistics.operate']);
        $this->actingAs($viewer)->get('/logistics/restock/records')->assertOk()->assertInertia(fn(Assert $page)=>$page->where('canEdit',false));
        $this->post('/logistics/restock/records',[])->assertForbidden();
        $this->patch('/logistics/restock/records/1',[])->assertForbidden();
        $this->actingAs($none)->get('/logistics/restock/records')->assertForbidden();
        $this->get('/logistics/restock/records/export')->assertForbidden();
        $this->actingAs($operator)->post('/logistics/restock/records',['department'=>'wrong','progress'=>'invalid','order_quantity'=>0])->assertSessionHasErrors(['department','progress','order_quantity','ordered_on','product_name','material_number']);
        $this->assertDatabaseCount('manual_restock_records',0);
    }

    public function test_sku_lookup_returns_real_material_versions_and_records_selected_identity(): void
    {
        $operator=$this->staff(['logistics.view','logistics.operate']);
        $viewer=$this->staff(['logistics.view']);
        $none=$this->staff([]);
        $product=\App\Modules\Products\Infrastructure\Models\Product::create(['sku'=>'TL278B','name'=>'Sample inventory product','material_full_name'=>'Master name','is_active'=>true]);
        $other=\App\Modules\Products\Infrastructure\Models\Product::create(['sku'=>'TL278B-V','name'=>'Different product','is_active'=>true]);
        $v1=$product->materialVersions()->create(['material_code'=>'00123','code_key'=>'00123','material_name'=>'工厂物料甲','binding_source'=>'manual','factory_stock_approved'=>true]);
        $v2=$product->materialVersions()->create(['material_code'=>'ABC002','code_key'=>'ABC002','material_name'=>'工厂物料乙','binding_source'=>'manual','factory_stock_approved'=>true]);
        $wrong=$other->materialVersions()->create(['material_code'=>'WRONG','code_key'=>'WRONG','material_name'=>'其他产品','binding_source'=>'manual']);
        $this->actingAs($none)->getJson('/logistics/restock/records/sku-search?sku=TL278B')->assertForbidden();
        $this->actingAs($viewer)->getJson('/logistics/restock/records/sku-search?sku=tl278b')->assertOk()
            ->assertJsonCount(2,'matches')->assertJsonPath('matches.0.sku','TL278B')->assertJsonPath('matches.0.material_number','00123')
            ->assertJsonPath('matches.1.product_name','工厂物料乙')->assertJsonPath('matches.0.exact',true);
        $this->getJson('/logistics/restock/records/sku-search?sku=TL278B-V')->assertOk()->assertJsonCount(1,'matches');
        $this->getJson('/logistics/restock/records/sku-search?sku=does-not-exist')->assertOk()->assertJsonCount(0,'matches');
        $data=['department'=>'b2b','ordered_on'=>'2026-12-22','sku'=>'tl278b','product_id'=>$product->id,'material_version_id'=>$v2->id,
            'product_name'=>'client input','material_number'=>'untrusted','order_quantity'=>500,'progress'=>'communicating'];
        $this->actingAs($operator)->postJson('/logistics/restock/records',[...$data,'material_version_id'=>$wrong->id])->assertUnprocessable()->assertJsonValidationErrors('material_version_id');
        $this->postJson('/logistics/restock/records',[...$data,'sku'=>'TL278B-V'])->assertUnprocessable()->assertJsonValidationErrors('sku');
        $this->post('/logistics/restock/records',$data)->assertRedirect();
        $row=ManualRestockRecord::query()->sole();
        $this->assertSame('TL278B',$row->sku);
        $this->assertSame('工厂物料乙',$row->product_name);
        $this->assertSame('ABC002',$row->material_number);
        $this->assertSame($v2->id,$row->material_version_id);
        $this->get('/logistics/restock/records?search=TL278B')->assertOk()->assertInertia(fn(Assert $page)=>$page->where('records.total',1)->where('records.data.0.sku','TL278B'));
        // Updating progress after a catalogue rename preserves the purchased snapshot.
        $v2->update(['material_name'=>'更名后的物料']);
        $this->patch('/logistics/restock/records/'.$row->id,[...$data,'sku'=>'TL278B','revision'=>1,'progress'=>'production'])->assertRedirect();
        $this->assertSame('工厂物料乙',$row->fresh()->product_name);
        $this->assertSame('production',$row->fresh()->progress);
        $this->assertDatabaseCount('manual_restock_records',1);
    }

    private function staff(array $keys): User
    {
        $user=User::factory()->create(['is_active'=>true]);
        $role=Role::create(['key'=>'restock_test_'.uniqid(),'label'=>'Restock test']);
        foreach($keys as $key)$role->permissions()->attach(Permission::firstOrCreate(['key'=>$key],['label'=>$key]));
        $user->roles()->attach($role);
        return $user;
    }
}
