<?php
namespace Tests\Feature\Finance;

use App\Models\{Permission,Role,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

final class LogisticsCostControlAccessTest extends TestCase
{
    use RefreshDatabase;
    private function employee(array $permissions):User
    {
        $role=Role::create(['key'=>'lc-'.uniqid(),'label'=>'物流费用测试']);
        foreach($permissions as $key)$role->permissions()->attach(Permission::firstOrCreate(['key'=>$key],['label'=>$key]));
        $user=User::factory()->create(['is_active'=>true]);$user->roles()->attach($role);return $user;
    }
    private function invoice():UploadedFile
    {
        $b=new Spreadsheet;$b->getActiveSheet()->fromArray([['发货日期','订单号','部门','追踪单号','金额'],[46328,'C123-007','B站007','4PXTEST01',100],[null,null,null,null,100]]);
        $path=tempnam(sys_get_temp_dir(),'lc-feature-');(new Xlsx($b))->save($path);$b->disconnectWorksheets();
        return new UploadedFile($path,'test.xlsx','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',null,true);
    }
    public function test_logistics_can_upload_but_cannot_read_finance_or_publish():void
    {
        $this->withoutVite();
        Storage::fake('local');
        $operator=$this->employee(['logistics.operate','logistics.view']);
        $this->actingAs($operator)->getJson('/accounting/logistics-cost')->assertForbidden();
        $this->get('/logistics/cost-bill-upload?month=2026-11')->assertOk()->assertInertia(fn(Assert $p)=>$p->component('Finance/LogisticsCostControl')->where('uploadOnly',true)->where('canPublish',false)->missing('report.erp')->missing('report.site'));
        $file=$this->invoice();
        try{
            $response=$this->postJson('/logistics/cost-bill-upload',['month'=>'2026-11','bill'=>$file])->assertOk()->assertJsonPath('state','draft');
            $id=$response->json('id');
            $this->postJson('/logistics/cost-bill-upload',['month'=>'2026-11','bill'=>$file])->assertOk()->assertJsonPath('id',$id);
            $this->postJson('/logistics/cost-bill-upload',['month'=>'2026-10','bill'=>$file])->assertUnprocessable();
            $this->assertDatabaseCount('logistics_cost_snapshots',1);
            $this->postJson('/accounting/logistics-cost/publish/'.$id,['month'=>'2026-11'])->assertForbidden();
            $this->postJson('/accounting/logistics-cost/refresh-sales',['month'=>'2026-11'])->assertForbidden();
            $finance=$this->employee(['accounting.view','analysis.view']);
            $this->actingAs($finance)->postJson('/accounting/logistics-cost/publish/'.$id,['month'=>'2026-11'])->assertOk()->assertJsonPath('published',true);
            $this->assertDatabaseHas('logistics_cost_snapshots',['id'=>$id,'state'=>'published','actor_id'=>$operator->id,'published_by'=>$finance->id]);
            $this->assertDatabaseCount('shipment_carrier_billing',0);
        }finally{if(is_file($file->getRealPath()))unlink($file->getRealPath());}
    }
    public function test_declared_settlement_month_must_match_selection():void
    {
        $this->withoutVite();Storage::fake('local');
        $operator=$this->employee(['logistics.operate','logistics.view']);
        $book=new Spreadsheet;
        $book->getActiveSheet()->fromArray([['纳入月份：2026-11 月结清单'],['发货日期','订单号','部门','追踪单号','金额'],['2026-10-25','C123-007','B站007','4PXTEST01',100],[null,null,null,null,100]]);
        $p=tempnam(sys_get_temp_dir(),'lc-month-');(new Xlsx($book))->save($p);$book->disconnectWorksheets();
        $file=new UploadedFile($p,'test-month.xlsx','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',null,true);
        try{
            $this->actingAs($operator)->postJson('/logistics/cost-bill-upload',['month'=>'2026-10','bill'=>$file])->assertUnprocessable();
            $this->assertDatabaseCount('logistics_cost_snapshots',0);
            $this->postJson('/logistics/cost-bill-upload',['month'=>'2026-11','bill'=>$file])->assertOk()->assertJsonPath('summary.total_fen',10000);
        }finally{if(is_file($p))unlink($p);}
    }
}
