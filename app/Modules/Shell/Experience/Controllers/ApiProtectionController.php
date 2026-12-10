<?php

namespace App\Modules\Shell\Experience\Controllers;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Logistics\Infrastructure\Xlwms\WarehouseOpenApiConnection;
use App\Modules\Shell\Application\ApiInventory;
use App\Modules\Shell\Application\ApiProtection;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

final class ApiProtectionController
{
    public function index(Request $request, ApiInventory $inventory, ApiProtection $protection): Response
    {
        return Inertia::render('Settings/ApiProtection', [
            'assets'=>$inventory->rows(),
            'owner'=>$protection->isOwner($request->user()),
            'provisioned'=>$protection->provisioned(),
            'canInitialize'=>$protection->canInitialize(),
            'vaultStatus'=>config('api_protection.vault_status'),
        ]);
    }

    public function initialize(Request $request,ApiProtection $protection,AuditRecorder $audit):JsonResponse
    {
        abort_unless($request->expectsJson()&&!$request->attributes->get('erp.local_admin_bypass.active'),400);
        $v=Validator::make($request->all(),['password'=>['required','string','max:1024'],'unlock_password'=>['required','string','min:10','max:128','confirmed'],'confirm'=>['required','accepted']]);
        abort_if($v->fails(),422,'解锁密码参数无效');
        $d=$v->validated();
        try{$protection->initialize($request,$d['password'],$d['unlock_password']);}
        catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){throw $e;}
        catch(\Throwable){abort(503,'Owner 授权初始化未确认');}
        $audit->record(AuditActor::user($request->user(),AuditSource::Web),'api_protection.owner_initialized','api_configuration',after:['initialized'=>true],reason:'owner_api_initialize');
        return response()->json(['initialized'=>true])->header('Cache-Control','no-store, private');
    }

    public function updateEnvironment(Request $request,string $scope,ApiProtection $protection,AuditRecorder $audit):JsonResponse
    {
        abort_unless($request->expectsJson()&&$protection->isOwner($request->user()),403);
        $v=Validator::make($request->all(),['values'=>['required','array','min:1'],'values.*'=>['required','string','max:4096'],'confirm'=>['required','accepted']]);
        abort_if($v->fails(),422,'凭证参数无效');
        $values=$v->validated()['values'];
        abort_unless(config('api_protection.vault_status')==='ready'&&array_diff(array_keys($values),ApiInventory::environmentFields($scope))===[],409,'接口或字段不在允许范围');
        try{app(\App\Modules\Shell\Application\ApiConfigVault::class)->rotate($request,$scope,$values);}
        catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){throw $e;}
        catch(\Throwable){abort(503,'凭证保存未确认');}
        $audit->record(AuditActor::user($request->user(),AuditSource::Web),'api_protection.credentials_changed','api_configuration',after:['scope'=>$scope,'credentials_changed'=>true,'locked'=>true],reason:'owner_api_update');
        return response()->json(['saved'=>true,'locked'=>true])->header('Cache-Control','no-store, private');
    }

    public function unlock(Request $request, ApiProtection $protection, AuditRecorder $audit): JsonResponse
    {
        abort_unless($request->expectsJson(), 400);
        $v=Validator::make($request->all(),['scope'=>['required','regex:/^[a-z0-9-]+$/','max:100'],'password'=>['required','string','max:1024'],'unlock_password'=>['required','string','max:1024'],'confirm'=>['required','accepted']]);
        abort_if($v->fails(),422,'解锁参数无效');
        $data=$v->validated();
        $scope=$data['scope'];
        $id=1;
        if(str_starts_with($scope,'warehouse-')){
            abort_unless(preg_match('/^warehouse-[0-9]+$/D',$scope),404);
            $id=(int)substr($scope,10);
            abort_unless(WarehouseOpenApiConnection::query()->whereKey($id)->exists(),404);
        }elseif($scope!=='andy-core'){
            abort_unless(config('api_protection.vault_status')==='ready'&&ApiInventory::environmentFields($scope)!==[],404);
        }
        $protection->unlock($request,$data['scope'],$data['password'],$data['unlock_password']);
        try {
            $audit->record(AuditActor::user($request->user(),AuditSource::Web),'api_protection.unlocked','api_configuration',$id,after:['scope'=>$data['scope'],'expires_seconds'=>600],reason:'owner_api_unlock');
        } catch (\Throwable) {
            $protection->revoke($request,$scope);
            abort(503,'解锁审计未确认');
        }
        return response()->json(['unlocked'=>true,'expires_seconds'=>600])->header('Cache-Control','no-store, private');
    }

    public function updateWordPress(Request $request, ApiProtection $protection, AuditRecorder $audit): JsonResponse
    {
        abort_unless($request->expectsJson(),400);
        abort_unless($protection->isOwner($request->user()),403);
        $v=Validator::make($request->all(),['app_key'=>['required','string','max:191'],'app_secret'=>['required','string','min:6','max:2048'],'confirm'=>['required','accepted']]);
        abort_if($v->fails(),422,'凭证参数无效');
        $data=$v->validated();
        $protection->consume($request,'andy-core');
        try {
            DB::transaction(function() use($data,$request,$audit): void {
                $row=DB::table('wordpress_connector_settings')->where('id',1)->lockForUpdate()->first();
                $origin=(string)($row?->site_url ?? config('services.andy_core.url'));
                $parsed=parse_url($origin);
                abort_unless(is_array($parsed)&&($parsed['scheme']??null)==='https'&&filled($parsed['host']??null)&&!isset($parsed['user'])&&!isset($parsed['pass'])&&!isset($parsed['query'])&&!isset($parsed['fragment']),409,'现有站点地址不可核验');
                $values=['key_id'=>$data['app_key'],'shared_secret'=>\Illuminate\Support\Facades\Crypt::encryptString($data['app_secret']),'last_health_status'=>null,'last_health_checked_at'=>null,'last_health_payload'=>null,'updated_at'=>now()];
                if (!$row) {
                    $values+=['site_url'=>$origin,'connection_key'=>(string)config('services.andy_core.connection_key'),'verify_tls'=>true,'created_at'=>now()];
                }
                DB::table('wordpress_connector_settings')->updateOrInsert(['id'=>1],$values);
                $audit->record(AuditActor::user($request->user(),AuditSource::Web),'api_protection.credentials_changed','wordpress_connector_settings',1,after:['credentials_changed'=>true,'locked'=>true],reason:'owner_api_update');
            });
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable) {
            abort(503,'凭证保存未确认');
        }
        return response()->json(['saved'=>true,'locked'=>true])->header('Cache-Control','no-store, private');
    }

    public function updateWarehouse(Request $request, int $id, ApiProtection $protection, AuditRecorder $audit): JsonResponse
    {
        abort_unless($request->expectsJson(),400);
        abort_unless($protection->isOwner($request->user()),403);
        $v=Validator::make($request->all(),['app_key'=>['required','string','min:6','max:2048'],'app_secret'=>['required','string','min:6','max:2048'],'confirm'=>['required','accepted']]);
        abort_if($v->fails(),422,'凭证参数无效');
        $data=$v->validated();
        try {
        $protection->warehouseWrite($request,$id,function() use($id,$request,$data,$audit): void {
            DB::transaction(function() use($id,$request,$data,$audit): void {
                $row=WarehouseOpenApiConnection::query()->lockForUpdate()->findOrFail($id);
                $row->fill(['app_key_encrypted'=>$data['app_key'],'app_secret_encrypted'=>$data['app_secret'],'last_verified_at'=>null])->save();
                $audit->record(AuditActor::user($request->user(),AuditSource::Web),'api_protection.credentials_changed',WarehouseOpenApiConnection::class,$id,after:['credentials_changed'=>true,'locked'=>true],reason:'owner_api_update');
            });
        });
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable) {
            abort(503,'凭证保存未确认');
        }
        return response()->json(['saved'=>true,'locked'=>true])->header('Cache-Control','no-store, private');
    }
}
