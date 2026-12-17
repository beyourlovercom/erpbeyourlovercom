<?php

namespace App\Modules\Support\Experience\Controllers;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Support\Application\TicketOS\ClaimLedger;
use App\Modules\Support\Application\TicketOS\ClaimMonthlySnapshot;
use App\Modules\Support\Application\TicketOS\TicketReportPeriod;
use App\Modules\Support\Application\TicketOS\TicketReportService;
use App\Modules\Support\Application\TicketOS\TicketReportWorkbook;
use App\Modules\Support\Application\TicketOS\TicketWorkbenchAccess;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

final class TicketReportController
{
    private function actor(Request $r):User
    {
        abort_unless(config('ticket_os.enabled') && config('ticket_os.extended'),404);
        $u=$r->user();abort_unless($u instanceof User && TicketWorkbenchAccess::allows($u),403);return $u;
    }

    private function options(Request $r):array
    {
        return $r->validate(['kind'=>['nullable',Rule::in(['all','factory','logistics'])],'target_id'=>['nullable','integer','min:1'],'snapshot_id'=>['nullable','integer','min:1']]);
    }

    private function claimData(User $u,TicketReportPeriod $p,array $o,TicketReportService $report,ClaimMonthlySnapshot $snapshot):array
    {
        $kind=$o['kind']??'all';$target=isset($o['target_id'])?(int)$o['target_id']:null;
        if(!empty($o['snapshot_id'])){
            $data=$snapshot->read($u,(int)$o['snapshot_id'],$p);
            abort_if($kind==='all'&&$target!==null,422);
            $data['rows']=array_values(array_filter($data['rows'],fn($r)=>($kind==='all'||$r['kind']===$kind)&&($target===null||$r['target_id']===$target)));
            $data['kind']=$kind;$data['target_id']=$target;$data['totals']=$report->totals($data['rows']);
            $ids=array_column($data['rows'],'id');$data['receipts']=array_values(array_filter($data['receipts'],fn($r)=>in_array($r['claim_id'],$ids,true)));
            return $data;
        }
        return $report->claims($u,$p,$kind,$target);
    }

    public function index(Request $r,TicketReportService $report,ClaimMonthlySnapshot $snapshot)
    {
        $u=$this->actor($r);$p=TicketReportPeriod::from($r->all());$o=$this->options($r);
        $finance=ClaimLedger::allows($u);
        if(!$finance && !empty($o['snapshot_id']))abort(403);
        $claims=$finance?$this->claimData($u,$p,$o,$report,$snapshot):null;
        // Don't send internal free-form root causes or entire export rows to the index.
        if($claims){$claims['row_count']=count($claims['rows']);$claims['rows']=array_map(fn($r)=>array_diff_key($r,['root_cause'=>true]),array_slice($claims['rows'],0,100));unset($claims['receipts']);}
        $ops=$report->operations($u,$p);unset($ops['new_tickets']);
        return Inertia::render('Customers/Support/Reports',['operations'=>$ops,'claims'=>$claims,'targets'=>$finance?$report->targets($u):[],'options'=>$o,'canFreeze'=>ClaimMonthlySnapshot::allows($u)&&$p->completeMonth(),'snapshot'=>$snapshot->metadata($u,$p)]);
    }

    public function export(Request $r,TicketReportService $report,ClaimMonthlySnapshot $snapshot,TicketReportWorkbook $workbook)
    {
        $u=$this->actor($r);$p=TicketReportPeriod::from($r->all());$o=$this->options($r);
        $mode=$r->validate(['report'=>['required',Rule::in(['operations','claims','external'])]])['report'];
        $suffix=$p->from.'_'.$p->to.'.xlsx';
        if($mode==='operations'){
            abort_if(!empty($o['snapshot_id'])&&!ClaimMonthlySnapshot::allows($u),403);
            return $workbook->download($workbook->operations($report->operations($u,$p)),'ticket-operations-'.$suffix);
        }
        abort_unless(ClaimLedger::allows($u),403);
        $kind=$o['kind']??'all';$target=(int)($o['target_id']??0);
        if($mode==='external'){
            abort_unless(in_array($kind,['factory','logistics'],true)&&$target>0,422,'对外导出必须指定一个工厂或原发货仓库。');
            abort_unless(collect($report->targets($u))->contains(fn($t)=>$t['kind']===$kind&&$t['id']===$target),404,'该追偿对象不可访问。');
        }
        $data=$this->claimData($u,$p,$o,$report,$snapshot);
        if($mode==='external'){
            $data['rows']=array_values(array_filter($data['rows'],fn($row)=>$row['kind']===$kind&&$row['target_id']===$target&&$row['state']!=='draft'));
            $data['totals']=$report->totals($data['rows']);$data['receipts']=[];
        }
        return $workbook->download($workbook->claims($data,$mode==='external'),'ticket-'.$mode.'-'.$kind.($target?'-'.$target:'').'-'.$suffix);
    }

    public function freeze(Request $r,ClaimMonthlySnapshot $snapshot)
    {
        $u=$this->actor($r);$p=TicketReportPeriod::from($r->all());
        try{$id=$snapshot->create($u,$p);}catch(UniqueConstraintViolationException){abort(409,'该月已有冻结快照。');}
        return redirect()->route('ticket-os.reports.index',['mode'=>'month','from'=>$p->from,'snapshot_id'=>$id]);
    }
}
