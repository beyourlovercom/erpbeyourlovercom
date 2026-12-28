<?php

namespace Tests\Feature\Logistics;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Logistics\Application\HistoricalImport\LegacyShipmentArchive;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use ZipArchive;

final class LegacyShipmentArchiveTest extends TestCase
{
    use RefreshDatabase;
    private array $paths = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) if (is_file($path)) unlink($path);
        parent::tearDown();
    }

    private function actor(array $permissions, ?string $roleKey = null): User
    {
        $role = Role::firstOrCreate(['key' => $roleKey ?? 'legacy_archive_'.uniqid()], ['label' => 'Archive synthetic role']);
        foreach ($permissions as $p) $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['key'=>$p], ['label'=>$p])->id]);
        $user = User::factory()->create(['is_active'=>true]);
        $user->roles()->attach($role);
        return $user;
    }

    private function operator(): User
    {
        return $this->actor(['logistics.view','logistics.operate','system.permissions.manage','orders.view']);
    }

    private function order(User $user, string $no, ?string $tracking = null): Order
    {
        $o = Order::create(['internal_order_number'=>$no,'external_order_number'=>$no,'erp_order_id'=>'ERP-'.$no,
            'source_type'=>'manual','order_kind'=>'customer','order_date'=>'2026-11-01','order_status'=>'pending_shipment','currency'=>'USD','owner_id'=>$user->id]);
        if ($tracking !== null) $o->shipment()->create(['shipment_status'=>'shipped','tracking_number'=>$tracking,'shipped_at'=>now()]);
        return $o;
    }

    private function file(array $rows): UploadedFile
    {
        $path = tempnam(base_path('storage'), 'legacy-archive-');
        $this->paths[] = $path;
        $zip = new ZipArchive(); $zip->open($path);
        $sheet = '';
        foreach ($rows as $i => $row) {
            $sheet .= '<row r="'.($i+1).'">';
            foreach ($row as $j => $value) $sheet .= '<c r="'.chr(65+$j).($i+1).'" t="inlineStr"><is><t>'.htmlspecialchars($value, ENT_XML1).'</t></is></c>';
            $sheet .= '</row>';
        }
        $zip->addFromString('[Content_Types].xml','<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/xl/workbook.xml" ContentType="x"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="x"/></Types>');
        $zip->addFromString('xl/workbook.xml','<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Archive" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels','<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="worksheets/sheet1.xml" Type="worksheet"/></Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml','<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$sheet.'</sheetData></worksheet>');
        $zip->close();
        return new UploadedFile($path,'legacy-synthetic.xlsx','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',null,true);
    }

    private function approve(int $id, User $user): array
    {
        $a=app(LegacyShipmentArchive::class);
        $b=$a->batchSummary($id,$user);
        $a->commit($id,$b['manifest_sha256'],'ARCHIVE-'.substr($b['manifest_sha256'],0,12),$user);
        return $b;
    }

    public function test_default_gates_and_internal_permission_boundaries(): void
    {
        $admin=$this->operator();
        $file=$this->file([['Order No.','Tracking No.'],['LEGACY-A','TRACK0001']]);
        $this->actingAs($admin)->post('/logistics/historical-archive/preview',['file'=>$file])->assertForbidden();
        $this->assertDatabaseCount(LegacyShipmentArchive::BATCHES,0);
        $ordinary=$this->actor(['orders.view']);
        $kol=$this->actor(['orders.view','kol.view']);
        $external=$this->actor(['orders.view','logistics.view'],'dealer_external');
        foreach ([$ordinary,$kol] as $user) {
            $this->actingAs($user)->get('/logistics/historical-archive')->assertForbidden();
            $this->get('/orders')->assertOk()->assertInertia(fn($p)=>$p->where('legacyArchive',null));
        }
        $this->assertFalse(LegacyShipmentArchive::canView($external));
        $response=$this->actingAs($external)->get('/logistics/historical-archive');
        $this->assertTrue(in_array($response->getStatusCode(),[302,403],true));
    }

    public function test_import_preserves_all_safe_evidence_and_both_surfaces_search_without_operations(): void
    {
        config(['logistics.legacy_archive_preview_enabled'=>true,'logistics.legacy_archive_commit_enabled'=>true]);
        $admin=$this->operator();$actual=$this->order($admin,'EXACT-A','TRACK1001');
        $other=$this->order($admin,'OTHER-A','TRACK1002');$this->order($admin,'ONLY-A');
        $this->order($admin,'CONFLICT-A','TRACK1003');$this->order($admin,'ALSO-CONFLICT','TRACK1003');
        $head=['Order No.','Tracking No.','Status','Input Time','SKU','Quantity','Carrier','Warehouse','Email'];
        $values=[
            ['EXACT-A','TRACK1001','2.1 Shipping','11月20日','SKU-A','1','DHL','China','ignore@example.invalid'],
            ['OLD-X','TRACK1002','2.2 Shared','7月2日','SKU-B','2','DHL','US','private@example.invalid'],
            ['ONLY-A','TRACK3333','2.1 Shipping','8月1日','SKU-C','1','DHL','US',''],
            ['UNKNOWN-A','UNKNOWN123','2.8 Cancel','9月3日','SKU-C','3','UP','US',''],
            ['CONFLICT-A','TRACK1003','3.0 Finished','9月4日','SKU-C','1','DHL','US',''],
            ['','TRACK5555','2.1 Shipping','9月4日','SKU-X','1','DHL','US',''],
            ['MISSING-TRACK','','2.1 Shipping','9月4日','SKU-X','1','DHL','US',''],
            ['MULTI-A','TRACK2222 TRACK3333','2.1 Shipping','9月5日','SKU-X','1','DHL','US',''],
        ];
        $values[]=$values[0];
        $f=$this->file([$head,...$values]);$a=app(LegacyShipmentArchive::class);
        $before=DB::table('orders')->count();$ships=DB::table('shipments')->count();$attempts=DB::table('shipment_attempts')->count();
        $id=$a->preview($f,$admin);$this->assertSame($id,$a->preview($f,$admin));
        $this->assertDatabaseCount(LegacyShipmentArchive::ROWS,9);
        $this->assertDatabaseHas(LegacyShipmentArchive::ROWS,['source_order_no'=>'EXACT-A','match_kind'=>'exact_order_tracking','matched_order_id'=>$actual->id,'source_input_time_raw'=>'11月20日']);
        $this->assertDatabaseHas(LegacyShipmentArchive::ROWS,['source_order_no'=>'OLD-X','match_kind'=>'tracking_only_review','matched_order_id'=>null]);
        $this->assertDatabaseHas(LegacyShipmentArchive::ROWS,['source_order_no'=>'CONFLICT-A','match_kind'=>'identity_conflict','matched_order_id'=>null]);
        $this->assertDatabaseHas(LegacyShipmentArchive::ROWS,['source_order_no'=>'UNKNOWN-A','source_status_raw'=>'2.8 Cancel','match_kind'=>'unmatched']);
        $this->assertDatabaseHas(LegacyShipmentArchive::ROWS,['source_order_no'=>'ONLY-A','match_kind'=>'order_only_review','matched_order_id'=>null]);
        $this->assertDatabaseHas(LegacyShipmentArchive::ROWS,['source_order_no'=>'MULTI-A','match_kind'=>'tracking_requires_review']);
        $this->assertDatabaseHas(LegacyShipmentArchive::ROWS,['source_row_number'=>10,'duplicate_evidence'=>true]);
        $this->assertStringNotContainsString('@example.invalid',json_encode(DB::table(LegacyShipmentArchive::ROWS)->get()));
        $this->actingAs($admin)->get('/orders?search=UNKNOWN123')->assertOk()->assertInertia(fn($p)=>$p->where('legacyArchive.total',0));
        $b=$this->approve($id,$admin);$this->approve($id,$admin);
        $this->assertSame($before,DB::table('orders')->count());$this->assertSame($ships,DB::table('shipments')->count());$this->assertSame($attempts,DB::table('shipment_attempts')->count());
        $this->get('/logistics/historical-archive?q=UNKNOWN123')->assertOk()->assertInertia(fn($p)=>$p->component('Logistics/LegacyArchive')->where('rows.total',1)->where('rows.data.0.source_order_no','UNKNOWN-A')->where('rows.data.0.order_url',null));
        $this->get('/orders?search=UNKNOWN-A')->assertOk()->assertInertia(fn($p)=>$p->where('orders.total',0)->where('legacyArchive.total',1));
        $this->get('/orders?search=TRACK1001')->assertOk()->assertInertia(fn($p)=>$p->where('orders.total',1)->where('legacyArchive.total',2)->where('legacyArchive.rows.0.order_number','ERP-EXACT-A'));
        $this->get('/logistics/historical-archive?q=ERP-EXACT-A')->assertOk()->assertInertia(fn($p)=>$p->where('rows.total',2));
        $a->rollback($id,$b['manifest_sha256'],'ROLLBACK-'.substr($b['manifest_sha256'],0,12),$admin);
        $this->assertDatabaseCount(LegacyShipmentArchive::ROWS,9);
        $this->get('/orders?search=UNKNOWN-A')->assertOk()->assertInertia(fn($p)=>$p->where('legacyArchive.total',0));
        $this->assertSame($before,DB::table('orders')->count());$this->assertSame($ships,DB::table('shipments')->count());
    }

    public function test_commit_rejects_live_identity_drift_and_refresh_requires_new_manifest(): void
    {
        config(['logistics.legacy_archive_preview_enabled'=>true,'logistics.legacy_archive_commit_enabled'=>true]);
        $admin=$this->operator();$this->order($admin,'EXACT-Z','TRACK7777');
        $a=app(LegacyShipmentArchive::class);$id=$a->preview($this->file([['Order No.','Tracking No.'],['EXACT-Z','TRACK7777']]),$admin);
        $b=$a->batchSummary($id,$admin);
        $this->order($admin,'NEW-Z','TRACK7777');
        $this->actingAs($admin)->post('/logistics/historical-archive/'.$id.'/commit',['manifest_sha256'=>$b['manifest_sha256'],'confirmation'=>'ARCHIVE-'.substr($b['manifest_sha256'],0,12)])->assertStatus(409);
        $a->refreshPreview($id,$admin);$new=$a->batchSummary($id,$admin);
        $this->assertNotSame($b['manifest_sha256'],$new['manifest_sha256']);
        $this->assertDatabaseHas(LegacyShipmentArchive::ROWS,['source_order_no'=>'EXACT-Z','match_kind'=>'identity_conflict','matched_order_id'=>null]);
        $this->post('/logistics/historical-archive/'.$id.'/commit',['manifest_sha256'=>$b['manifest_sha256'],'confirmation'=>'ARCHIVE-'.substr($b['manifest_sha256'],0,12)])->assertStatus(422);
        $this->approve($id,$admin);
        $this->assertDatabaseHas(LegacyShipmentArchive::BATCHES,['id'=>$id,'state'=>'committed']);
    }
    public function test_supplemental_conflicting_source_is_preserved_without_an_automatic_link(): void
    {
        config(['logistics.legacy_archive_preview_enabled'=>true,'logistics.legacy_archive_commit_enabled'=>true]);
        $admin=$this->operator();$this->order($admin,'EXACT-V','TRACK8888');
        $f=$this->file([['Order No.','Tracking No.'],['EXACT-V','TRACK8888']]);
        $a=app(LegacyShipmentArchive::class);$id=$a->preview($f,$admin,true);
        $b=$a->batchSummary($id,$admin);
        $this->assertTrue($b['evidence_only']);
        $this->assertDatabaseHas(LegacyShipmentArchive::ROWS,['source_order_no'=>'EXACT-V','match_kind'=>'source_variant_review','matched_order_id'=>null]);
        $this->actingAs($admin)->post('/logistics/historical-archive/preview',['file'=>$f,'evidence_only'=>0])->assertStatus(409);
        $this->approve($id,$admin);
        $this->get('/logistics/historical-archive?q=TRACK8888')->assertOk()->assertInertia(fn($p)=>$p->where('rows.data.0.order_url',null)->where('rows.data.0.match_kind','source_variant_review'));
        $this->get('/logistics/historical-archive?q=%25')->assertOk()->assertInertia(fn($p)=>$p->where('rows.total',0));
        $this->assertDatabaseCount('orders',1);$this->assertDatabaseCount('shipments',1);
    }

    public function test_populated_archive_cannot_be_destroyed_by_schema_rollback(): void
    {
        config(['logistics.legacy_archive_preview_enabled'=>true]);
        $admin=$this->operator();
        $archive=app(LegacyShipmentArchive::class);
        $archive->preview($this->file([['Order No.','Tracking No.'],['OLD-1','TRACK1111']]),$admin);
        $migration=require database_path('migrations/2026_12_24_050000_create_logistics_legacy_archive_tables.php');
        try {
            $migration->down();
            $this->fail('Populated historical evidence must not be dropped.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Preserve historical shipment evidence',$e->getMessage());
        }
        $this->assertDatabaseCount(LegacyShipmentArchive::BATCHES,1);
        $this->assertDatabaseCount(LegacyShipmentArchive::ROWS,1);
    }

    public function test_email_and_kol_archive_lookup_is_exact_and_permission_scoped_without_copying_email(): void
    {
        config(['logistics.legacy_archive_preview_enabled'=>true,'logistics.legacy_archive_commit_enabled'=>true]);
        $admin=$this->actor(['logistics.view','logistics.operate','system.permissions.manage','orders.view','kol.view','kol.views.manage']);
        $kol=\App\Modules\Kol\Infrastructure\Models\Kol::create(['display_name'=>'Historical creator','status'=>'active','relationship_stage'=>'prospect','owner_id'=>$admin->id,'contact_email'=>'creator@example.invalid']);
        $other=\App\Modules\Kol\Infrastructure\Models\Kol::create(['display_name'=>'Conflicting creator','status'=>'active','relationship_stage'=>'prospect','contact_email'=>'conflict@example.invalid']);
        $o=$this->order($admin,'ORDER-EMAIL','TRACKEMAIL1');
        $o->address()->create(['recipient_name'=>'Synthetic recipient','phone'=>'000','email'=>'buyer@example.invalid','country'=>'US','province_state'=>'CA','city'=>'Test','address_line_1'=>'Synthetic']);
        $ko=$this->order($admin,'ORDER-KOL','TRACKKOL001');$ko->update(['order_kind'=>'kol_fulfillment','kol_id'=>$kol->id]);
        $conflict=$this->order($admin,'ORDER-CFL','TRACKCFL001');$conflict->update(['order_kind'=>'kol_fulfillment','kol_id'=>$kol->id]);
        foreach ([['OLD-CREATOR','TRACKOLD001',$kol->id], ['ORDER-CFL','TRACKCFL001',$other->id], ['OLD-X','TRACKOLD002',$other->id]] as [$number,$tracking,$kid]) {
            $hash=hash('sha256',$number);
            DB::table('kol_historical_collaboration_archives')->insert(['source_key'=>$hash,'kol_id'=>$kid,'order_number'=>$number,'tracking_number'=>$tracking,'source_references'=>'[]','media_references'=>'[]','payload_sha256'=>$hash,'created_at'=>now(),'updated_at'=>now()]);
        }
        $f=$this->file([['Order No.','Tracking No.','Email','代理'],['ORDER-EMAIL','TRACKEMAIL1','sourceforeign@example.invalid','DHL'],['ORDER-KOL','TRACKKOL001',''],['OLD-CREATOR','TRACKOLD001',''],['ORDER-CFL','TRACKCFL001',''],['OLD-X','TRACKOLD002','']]);
        $archive=app(LegacyShipmentArchive::class);$id=$archive->preview($f,$admin);$this->approve($id,$admin);
        $this->assertDatabaseHas(LegacyShipmentArchive::ROWS,['source_order_no'=>'ORDER-EMAIL','source_carrier_raw'=>'DHL']);
        $this->assertDatabaseHas(LegacyShipmentArchive::ROWS,['source_order_no'=>'ORDER-KOL','matched_kol_id'=>$kol->id,'kol_match_kind'=>'exact_order_kol']);
        $this->assertDatabaseHas(LegacyShipmentArchive::ROWS,['source_order_no'=>'OLD-CREATOR','matched_order_id'=>null,'matched_kol_id'=>$kol->id,'kol_match_kind'=>'exact_history_kol']);
        $this->assertDatabaseHas(LegacyShipmentArchive::ROWS,['source_order_no'=>'ORDER-CFL','matched_kol_id'=>null,'kol_match_kind'=>'identity_conflict']);
        $this->assertStringNotContainsString('@example.invalid',json_encode(DB::table(LegacyShipmentArchive::ROWS)->get()));
        $this->actingAs($admin)->get('/logistics/historical-archive?q=buyer%40example.invalid')->assertOk()->assertInertia(fn($p)=>$p->where('rows.total',1)->where('rows.data.0.source_order_no','ORDER-EMAIL'));
        $this->get('/orders?search=buyer%40example.invalid')->assertOk()->assertInertia(fn($p)=>$p->where('orders.total',1)->where('legacyArchive.total',1));
        $this->get('/logistics/historical-archive?q=creator%40example.invalid')->assertOk()->assertInertia(fn($p)=>$p->where('rows.total',2)->where('rows.data.0.kol_name','Historical creator')->where('rows.data.0.kol_url','/kol/library/'.$kol->id));
        $this->get('/orders?search=creator%40example.invalid')->assertOk()->assertInertia(fn($p)=>$p->where('legacyArchive.total',2));
        $this->get('/logistics/historical-archive?q=sourceforeign%40example.invalid')->assertOk()->assertInertia(fn($p)=>$p->where('rows.total',0));
        $this->get('/logistics/historical-archive?q=TRACKOLD00')->assertOk()->assertInertia(fn($p)=>$p->where('rows.total',2));
        $reader=$this->actor(['logistics.view']);
        $this->actingAs($reader)->get('/logistics/historical-archive?q=buyer%40example.invalid')->assertOk()->assertInertia(fn($p)=>$p->where('rows.total',0));
        $this->get('/logistics/historical-archive?q=creator%40example.invalid')->assertOk()->assertInertia(fn($p)=>$p->where('rows.total',0));
        $this->get('/logistics/historical-archive?q=OLD-CREATOR')->assertOk()->assertInertia(fn($p)=>$p->where('rows.total',1)->where('rows.data.0.kol_url',null)->where('rows.data.0.kol_name',null));
        $scoped=$this->actor(['logistics.view','orders.view','kol.view']);
        $this->actingAs($scoped)->get('/logistics/historical-archive?q=creator%40example.invalid')->assertOk()->assertInertia(fn($p)=>$p->where('rows.total',0));
        $this->get('/logistics/historical-archive?q=OLD-CREATOR')->assertOk()->assertInertia(fn($p)=>$p->where('rows.data.0.kol_url',null));
        $this->assertDatabaseCount('orders',3);$this->assertDatabaseCount('shipments',3);$this->assertDatabaseCount('kol_historical_collaboration_archives',3);
    }

}
