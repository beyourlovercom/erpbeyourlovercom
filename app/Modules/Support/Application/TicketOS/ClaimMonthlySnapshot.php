<?php

namespace App\Modules\Support\Application\TicketOS;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Support\Facades\DB;

final class ClaimMonthlySnapshot
{
    public function __construct(private readonly TicketReportService $report,private readonly AuditRecorder $audit){}

    public static function allows(?User $actor):bool
    {
        return ClaimLedger::allows($actor,true)&&$actor->can('system.permissions.manage');
    }

    public function create(User $actor,TicketReportPeriod $p):int
    {
        abort_unless(self::allows($actor),403);
        abort_unless($p->completeMonth(),422,'仅已结束的完整自然月可以冻结追偿对账快照。');
        $month=substr($p->from,0,7);
        return DB::transaction(function()use($actor,$p,$month):int{
            abort_if(DB::table('support_claim_monthly_snapshots')->where('month',$month)->exists(),409,'该月已有冻结快照，禁止覆盖。');
            $data=$this->report->claims($actor,$p);
            // Snapshot includes only reporting projection. Never copies mail bodies, notes or evidence references.
            $payload=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            abort_if(strlen($payload)>8000000,422,'月度快照超过安全容量，请核对数据范围。');
            $hash=hash('sha256',$payload);
            $id=DB::table('support_claim_monthly_snapshots')->insertGetId(['month'=>$month,'payload'=>$payload,'payload_sha256'=>$hash,'schema_version'=>1,'created_by'=>$actor->id,'created_at'=>now(),'updated_at'=>now()]);
            $this->audit->record(AuditActor::user($actor,AuditSource::Web),'support_claim.month_frozen','support_claim_monthly_snapshot',$id,after:['month'=>$month,'sha256'=>$hash,'row_count'=>count($data['rows'])],reason:'ticket_os.monthly_snapshot');
            return (int)$id;
        });
    }

    public function read(User $actor,int $id,TicketReportPeriod $p):array
    {
        abort_unless(self::allows($actor),403);
        $r=DB::table('support_claim_monthly_snapshots')->where('id',$id)->first();
        abort_unless($r,404);
        abort_unless($p->completeMonth() && $r->month===substr($p->from,0,7),422,'快照与选定月份不一致。');
        abort_unless((int)$r->schema_version===1 && hash_equals($r->payload_sha256,hash('sha256',$r->payload)),409,'快照完整性校验失败。');
        return json_decode($r->payload,true,512,JSON_THROW_ON_ERROR)+['snapshot_id'=>(int)$r->id,'snapshot_sha256'=>$r->payload_sha256,'snapshot_created_at'=>$r->created_at];
    }

    public function metadata(User $actor,TicketReportPeriod $p):?object
    {
        if(!self::allows($actor)||!$p->completeMonth())return null;
        return DB::table('support_claim_monthly_snapshots')->where('month',substr($p->from,0,7))->first(['id','month','payload_sha256','created_at']);
    }
}
