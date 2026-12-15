<?php
namespace App\Modules\Finance\Application;

use App\Modules\Audit\Application\{AuditActor,AuditService,AuditSource};
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;

final class DomesticBillClassificationSnapshot
{
    public const ACTION='billing.domestic_classification.observed';
    public function __construct(private readonly DomesticBillClassification $classifier,private readonly BillingManagerArchive $archive,private readonly AuditService $audit){}
    /** MySQL JSON objects may be returned in a different key order.
     * Preserve scalar types and list ordering when comparing semantic evidence. */
    public static function canonical(array $value):array
    {
        if(!array_is_list($value))ksort($value,SORT_STRING);
        foreach($value as &$item)if(is_array($item))$item=self::canonical($item);
        unset($item);
        return $value;
    }
    public function refresh(Warehouse $w,int $year,Authenticatable $actor,bool $save=false):array
    {
        abort_unless(config('billing_manager.enabled')&&config('billing_manager.finance_enabled')&&$actor->is_active&&$actor->can('billing.review')&&$actor->can('accounting.view')&&$actor->can('analysis.view')&&$w->code==='FACTORY',403);
        abort_unless($year>=2001&&$year<=2099,422);
        $rows=$this->classifier->year($w,$year);
        if(!$save)return $rows;
        return DB::transaction(function()use($w,$rows,$actor){
            Warehouse::query()->whereKey($w->id)->lockForUpdate()->firstOrFail();
            foreach($rows as $month=>$r){
                $s=DB::table('warehouse_monthly_bills')->where('warehouse_id',$w->id)->where('settlement_month',$month.'-01')->lockForUpdate()->first();
                abort_unless($s&&(int)$s->current_version_id===$r['version_id'],409,'账单已有更新，请重新读取。');
                $v=$this->archive->version($s,$r['version_id']);abort_unless($v->approved_at&&$v->sha256===$r['sha256'],409);$this->archive->verify($v);
                $payload=$r+['settlement_month'=>$month,'parser_revision'=>'domestic-classification-v1','observation_only'=>true];
                $old=DB::table('audit_records')->where('action',self::ACTION)->where('entity_type','warehouse_monthly_bill')->where('entity_id',(string)$s->id)->latest('id')->first();
                if($old&&self::canonical(json_decode($old->after,true,512,JSON_THROW_ON_ERROR))===self::canonical($payload))continue;
                $this->audit->record(AuditActor::user($actor,AuditSource::InternalSystem),self::ACTION,'warehouse_monthly_bill',$s->id,null,$payload,'approved_original_classification_observation');
            }
            return $rows;
        },3);
    }
}
