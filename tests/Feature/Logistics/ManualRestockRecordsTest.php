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
            $this->assertSame(['下单部门','下单时间','产品名','物料号','月均（含分销）','下单数量','备注','商务入库时间','备货进度'],$sheet->rangeToArray('A1:I1')[0]);
            $this->assertSame('00123',$sheet->getCell('D2')->getValue());
            $this->assertSame('1500+',$sheet->getCell('E2')->getValue());
            $this->assertSame(500,$sheet->getCell('F2')->getValue());
            $this->assertSame(DataType::TYPE_STRING,$sheet->getCell('G2')->getDataType());
            $this->assertSame('2027-01-05',$sheet->getCell('H2')->getValue());
            $this->assertSame('已入库',$sheet->getCell('I2')->getValue());
            $book->disconnectWorksheets();
        } finally { @unlink($tmp); }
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

    private function staff(array $keys): User
    {
        $user=User::factory()->create(['is_active'=>true]);
        $role=Role::create(['key'=>'restock_test_'.uniqid(),'label'=>'Restock test']);
        foreach($keys as $key)$role->permissions()->attach(Permission::firstOrCreate(['key'=>$key],['label'=>$key]));
        $user->roles()->attach($role);
        return $user;
    }
}
