<?php
namespace App\Modules\Logistics\Application\Wlwy;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Identity\Application\RolePreset;
use App\Modules\Identity\Application\AuthorizationKeys;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use ZipArchive;

/** Temporary, fixed evidence-only download. No provider calls, jobs or business writes. */
final class CanadaRestockPrintTest
{
    private const ORDER=4;
    // Owner-approved temporary named logistics acceptance operator; no role grant.
    private const ACCEPTANCE_USER=19;
    private const SNAPSHOT='a9b360fa011fc7b6df44a768c14520ca7b9cf836424eab3eb90efeddbb52b344';
    private const FILES=[
        'warehouse'=>['CA02-CARTON-COMPAT-TEST-ONLY.zip','f2964806287b487022792e59e89cfd66b65bb90ad7420d8a3b6b6d6f0c2d91dd'],
        'factory'=>['CA02-SKU-BARCODE-COMPAT-TEST-ONLY.zip','31adc899663ef5b318594d94ee9b22e3f36870c912211f6f5b07a16314c4e9cf'],
    ];
    public static function authorized(?User $user,int $id):bool
    {
        if($id!==self::ORDER||!$user?->is_active||!Gate::forUser($user)->allows('logistics.view')||!Gate::forUser($user)->allows('logistics.operate'))return false;
        $roles=$user->roles()->pluck('key');
        if($roles->contains('chunyi_external'))return false;
        return $roles->intersect([RolePreset::Administrator->roleKey(),AuthorizationKeys::SuperAdmin->value])->isNotEmpty()
            || ((int)$user->id===self::ACCEPTANCE_USER && $user->name==='dede' && $roles->contains(RolePreset::Logistics->roleKey()));
    }
    private static function matchesSnapshot(int $id):bool
    {
        $order=DB::table('independent_restock_orders')->where('id',$id)->first();
        if(!$order||$order->status!=='final'||$order->reference!=='007-BH-20261208-BF9049D4EB')return false;
        if(!DB::table('warehouse_openapi_connections')->where('warehouse_id',$order->warehouse_id)->where('provider','wlwy')->where('oms_warehouse_code','CA02')->exists())return false;
        $v=DB::table('independent_restock_versions')->where('order_id',$id)->where('version',2)->first();
        return $v&&hash_equals(self::SNAPSHOT,hash('sha256',$v->payload));
    }
    private static function paths():?array
    {
        $root=storage_path('app/private/restock-print-test-20261211');
        $out=[];
        foreach(self::FILES as $key=>[$name,$sha]){
            $path=$root.'/'.$name;
            if(!is_file($path)||is_link($path)||!is_readable($path)||filesize($path)>($key==='factory'?2:1)*1024*1024||!hash_equals($sha,(string)hash_file('sha256',$path)))return null;
            $out[$key]=$path;
        }
        return $out;
    }
    public static function available(?User $user,int $id):bool
    {
        return self::authorized($user,$id)&&self::matchesSnapshot($id)&&self::paths()!==null;
    }
    public function download(?User $user,int $id,string $kind)
    {
        abort_unless(self::authorized($user,$id),403);
        abort_unless(self::matchesSnapshot($id),409,'测试资料与当前备货版本不一致');
        $paths=self::paths();
        abort_unless($paths,404,'测试资料尚未准备');
        $headers=['Content-Type'=>'application/zip','Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff'];
        if(isset($paths[$kind]))return response()->download($paths[$kind],basename($paths[$kind]),$headers);
        abort_unless($kind==='all',404);
        $tmp=tempnam(sys_get_temp_dir(),'restock-print-test-');
        abort_unless($tmp,503);
        chmod($tmp,0600);
        try{
            $zip=new ZipArchive();
            if($zip->open($tmp,ZipArchive::OVERWRITE)!==true)throw new \RuntimeException('Cannot assemble test ZIP');
            foreach($paths as $path)if(!$zip->addFile($path,basename($path)))throw new \RuntimeException('Cannot add test archive');
            $zip->addFromString('TEST-ONLY.txt',"TEST ONLY — NOT FOR SHIPMENT\nCartons 4 and 6 have unresolved SKU differences. No live receiving or inventory posting. Carton layout, grouping and letter rules are not approved. 15 exact inbound SKU matches and 1 catalog-only TL278A sample; VA617A missing. Warehouse and factory packages contain print-only samples. Obtain physical scan receipts before activation. Official PI/PL is available separately in ERP.\n");
            if(!$zip->close())throw new \RuntimeException('Cannot close test archive');
            return response()->download($tmp,'CA02-COMPAT-V1-TEST-ONLY.zip',$headers)->deleteFileAfterSend(true);
        }catch(\Throwable $e){@unlink($tmp);throw $e;}
    }
}
