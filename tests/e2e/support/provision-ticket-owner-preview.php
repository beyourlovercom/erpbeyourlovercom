<?php

// This entry point is not a web route. It is restricted to the disposable owner UAT database.
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Support\Application\SupportTicketService;
use App\Modules\Support\Application\TicketOS\ClaimLedger;
use App\Modules\Support\Application\TicketOS\TicketDiagnosisService;
use App\Modules\Support\Infrastructure\Models\SupportTicket;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$root=realpath(dirname(__DIR__,3));
$run=realpath((string)getenv('BYL_E2E_RUN_ROOT'));
$db=realpath((string)getenv('DB_DATABASE'));
if(getenv('APP_ENV')!=='testing'||getenv('BYL_E2E_DISPOSABLE')!=='true'||getenv('DB_CONNECTION')!=='sqlite'||!$run||!$db||
   !str_starts_with($db,$run.DIRECTORY_SEPARATOR.'database'.DIRECTORY_SEPARATOR)||str_starts_with($run,$root.DIRECTORY_SEPARATOR)||
   (fileperms($run)&0077)!==0||getenv('MAIL_MAILER')!=='array'||getenv('ERP_TICKET_OS_ENABLED')!=='true')throw new RuntimeException('Unsafe preview runtime.');
require $root.'/vendor/autoload.php';
$app=require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(DB::connection()->getDriverName()!=='sqlite'||realpath(DB::connection()->getDatabaseName())!==$db||
    DB::table('support_claims')->exists()||SupportTicket::query()->count()!==2)throw new RuntimeException('Preview seed requires exact fresh synthetic fixtures.');
$runId=preg_replace('/[^a-z0-9]/i','',(string)getenv('BYL_E2E_RUN_ID'));
$actor=User::query()->where('email','authorized-'.$runId.'@byl-e2e.invalid')->firstOrFail();
$loss=SupportTicket::query()->where('subject','E2E claim synthetic loss')->firstOrFail();
$refund=SupportTicket::query()->where('subject','E2E claim synthetic refund')->firstOrFail();
$original=Order::query()->where('erp_order_id','E2E-CLAIM-ROOT')->firstOrFail();
$replacement=Order::query()->where('erp_order_id','E2E-CLAIM-R1')->firstOrFail();
$refundOrder=Order::query()->where('erp_order_id','E2E-CLAIM-REFUND')->firstOrFail();
$diagnoses=app(TicketDiagnosisService::class);$ledger=app(ClaimLedger::class);$tickets=app(SupportTicketService::class);
DB::transaction(function()use($actor,$loss,$refund,$original,$replacement,$refundOrder,$diagnoses,$ledger,$tickets){
    $tickets->update($loss,['subject'=>'演示｜原仓包裹丢失，已补发','assigned_user_id'=>$actor->id,'status'=>'waiting_internal'],$actor);
    $diagnoses->add($actor,$loss,['category'=>'lost','symptom'=>'演示包裹未收到','root_cause'=>'合成承运商证明','responsibility'=>'carrier','evidence_reference'=>'SYNTHETIC-LOSS']);
    $diagnoses->note($actor,$loss,'演示：已核对原仓库及补发仓库，等待余款赔付。');
    $id=$ledger->create($actor,$loss,['kind'=>'logistics','replacement_order_id'=>$replacement->id,'original_shipment_id'=>$original->shipment->id,'evidence_reference'=>'SYNTHETIC-LOSS','deadline'=>now('Asia/Shanghai')->addDays(10)->toDateString()]);
    $event=function(int $id,string $action,array $extra=[])use($actor,$ledger){$ledger->event($actor,$id,array_merge(['operation_id'=>(string)Str::uuid(),'action'=>$action,'evidence_reference'=>'SYNTHETIC-OWNER-UAT','occurred_on'=>now()->toDateString()],$extra));};
    $prepare=function(int $id,int $bps=10000)use($actor,$ledger,$event){
        $claim=$ledger->claim($actor,$id);$c=$ledger->candidates($actor,$claim);
        $event($id,'prepare',['cost_ids'=>array_column($c,'id'),'cost_revisions'=>array_column($c,'revision','id'),'responsibility_bps'=>$bps,'other_recovery'=>'0']);
    };
    $prepare($id);$event($id,'submit');$event($id,'confirm',['amount'=>'100.00']);$event($id,'receive',['amount'=>'40.00','receipt_method'=>'cash','receipt_reference'=>'SYNTHETIC-UAT-RECEIPT-1']);
    $tickets->update($refund,['subject'=>'演示｜工厂质量故障，无补发退款','assigned_user_id'=>$actor->id],$actor);
    $d=$diagnoses->add($actor,$refund,['category'=>'function','symptom'=>'演示功能失效','root_cause'=>'合成质量报告','responsibility'=>'factory','evidence_reference'=>'SYNTHETIC-QA','order_item_id'=>$refundOrder->items()->firstOrFail()->id,'verified_defective_units'=>2]);
    $factory=$ledger->create($actor,$refund,['kind'=>'factory','loss_basis'=>'refund_only','diagnosis_id'=>$d,'company_id'=>9001,'factory_proof_type'=>'production_batch','factory_proof_reference'=>'SYNTHETIC-BATCH','evidence_reference'=>'SYNTHETIC-REFUND']);
    $prepare($factory,8000);
    $tickets->create(['subject'=>'演示｜客户咨询，待核实订单','description'=>'合成来信场景。尚未关联真实邮件。','priority'=>'normal','assigned_user_id'=>$actor->id],$actor);
});
$code=Illuminate\Support\Facades\Artisan::call('guides:import-ticket-os-manual',['--actor-id'=>$actor->id,'--apply'=>true]);
if($code!==0)throw new RuntimeException('Synthetic guide import failed.');
echo "OWNER_PREVIEW_SEEDED=PASS\n";
