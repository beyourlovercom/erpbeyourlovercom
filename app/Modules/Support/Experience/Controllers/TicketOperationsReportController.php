<?php

namespace App\Modules\Support\Experience\Controllers;

use App\Modules\Identity\Application\DealerAccountAccess;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Support\Application\TicketOS\TicketOperationsReport;
use App\Modules\Support\Application\SupportMailTimeline;
use App\Modules\Support\Application\TicketQuickViewProjection;
use App\Modules\Support\Infrastructure\Models\SupportTicket;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Support\Facades\DB;
use Carbon\CarbonImmutable;
use App\Modules\Support\Application\TicketOS\TicketWorkbenchAccess;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class TicketOperationsReportController
{
    public static function allows(?User $user): bool
    {
        return config('ticket_os.simple_operations_enabled') && $user instanceof User
            && !DealerAccountAccess::external($user) && TicketWorkbenchAccess::allows($user) && $user->can('analysis.view');
    }

    private function summary(Request $request, TicketOperationsReport $report, bool $details = false, bool $cohort = false): array
    {
        abort_unless(config('ticket_os.enabled') && config('ticket_os.simple_operations_enabled'), 404);
        $user = $request->user();
        abort_unless(self::allows($user), 403);
        $input = $request->validate([
            'period' => ['sometimes', 'required', 'in:week,month'],
            'month' => ['sometimes', 'required', 'date_format:Y-m'],
            'week' => ['sometimes', 'required', 'regex:/^[0-9]{4}-W(?:0[1-9]|[1-4][0-9]|5[0-3])$/D'],
        ]);
        $period = $input['period'] ?? (isset($input['month']) ? 'month' : 'week');
        if ($period === 'month') {
            $month = $input['month'] ?? $report::currentMonth();
            if (isset($input['week']) || $month < '2000-01' || $month > $report::currentMonth()) {
                throw ValidationException::withMessages(['month' => '请选择当前月或历史月份。']);
            }
            return $report->monthly($user, $month, $details, $cohort);
        }
        $week = $input['week'] ?? $report::currentWeek();
        if (isset($input['month']) || $week < '2000-W01' || $week > $report::currentWeek()
            || $report::weekStart($week)->format('o-\WW') !== $week) {
            throw ValidationException::withMessages(['week' => '请选择有效的当前周或历史周。']);
        }
        return $report->weekly($user, $week, $details, $cohort);
    }

    public function index(Request $request, TicketOperationsReport $report): \Symfony\Component\HttpFoundation\Response
    {
        $response=Inertia::render('Customers/Support/TicketOperationsReport',['report'=>$this->summary($request,$report)])->toResponse($request);
        $response->headers->set('Cache-Control','private, no-store');
        return $response;
    }

    public function overview(Request $request,TicketOperationsReport $report): \Symfony\Component\HttpFoundation\Response
    {
        $filters=$request->validate([
            'scope'=>['sometimes','required','in:all,period'],
            'q'=>['nullable','string','max:150'],'order_q'=>['nullable','string','max:100'],
            'type'=>['nullable','in:order,internal,unbound'],
            'status'=>['nullable','in:open,waiting_customer,waiting_internal,resolved,closed,unknown'],
            'assignee'=>['nullable','integer','min:1'],
            'per_page'=>['nullable','integer','in:20,50,100'],
        ]);
        $scoped=($filters['scope']??'all')==='period';
        [$data,$overview]=DB::transaction(function()use($request,$report,$scoped,$filters){
            $data=$this->summary($request,$report,false,$scoped);
            $overview=$report->overview($request->user(),$filters,$scoped?($data['ticket_cohort']??[]):null,
                $scoped?CarbonImmutable::parse($data['local_cutoff'])->utc()->toDateTimeString():null);
            unset($data['ticket_cohort']);
            return [$data,$overview];
        });
        $response=Inertia::render('Customers/Support/TicketOverviewPage',['report'=>$data,'overview'=>$overview])->toResponse($request);
        $response->headers->set('Cache-Control','private, no-store');
        return $response;
    }

    /** Read only, and scoped to the authorized management report. No mail identity or synthetic link. */
    public function preview(Request $request,SupportTicket $ticket,TicketOperationsReport $report,TicketQuickViewProjection $projection,SupportMailTimeline $timeline)
    {
        abort_unless(config('ticket_os.enabled')&&config('ticket_os.simple_operations_enabled'),404);
        $actor=$request->user();
        abort_unless(self::allows($actor),403);
        abort_unless($report->visibleTicket($actor,(int)$ticket->id),404);
        $ids=DB::table('support_ticket_order_links')->where('support_ticket_id',$ticket->id)->pluck('order_id')->unique();
        $orders=Order::query()->with('fulfillmentParent')->whereIn('id',$ids)->get()->filter(fn($o)=>TicketWorkbenchAccess::orderAllowed($actor,$o))->values();
        $allVisible=$orders->count()===$ids->count();
        $ticket->load('assignee:id,name');
        $data=$projection->detail($actor,$ticket,$orders,$allVisible,$allVisible&&in_array((int)$ticket->id,$timeline->viewableTicketIds($actor,[(int)$ticket->id]),true));
        return response()->json($data)->header('Cache-Control','private, no-store');
    }

    public function export(Request $request, TicketOperationsReport $report): StreamedResponse
    {
        $data = $this->summary($request, $report, true);
        $periodValue = $data['week'] ?? $data['month'];
        $header = ['数据标识','周期','起始日期','结束日期','期初结转或本期新增','工单编号','主题','工单类型','官网订单号','涉及SKU','负责人','创建时间','完结时间','期末状态','最后处理时间','累计客户来信数','累计客服发件数','仓库/工厂','物流单号','故障数量','赔偿进度','处理结果/问题原因','下一步','本期重开次数','本期完结次数','实际统计截止（北京时间，不含）'];
        return response()->streamDownload(static function () use ($data,$header,$periodValue): void {
            $stream = fopen('php://output','wb');
            fwrite($stream,"\xEF\xBB\xBF");
            fputcsv($stream,$header,',','"','');
            foreach ($data['ticket_rows'] as $row) {
                $values = ['ERP真实记录',$periodValue,substr($data['local_start'],0,10),$data['local_last_day'],
                    $row['origin'],$row['number'],$row['subject'],$row['type'],$row['orders'],$row['sku'],$row['assignee'],
                    $row['opened'],$row['completed'],$row['status'],$row['last_activity'],$row['inbound'],$row['outbound'],
                    $row['location'],$row['tracking'],$row['quantity'],$row['compensation'],$row['reason'],$row['next'],$row['reopened'],$row['completed_events'],$data['local_cutoff']];
                fputcsv($stream,array_map([self::class,'csvCell'],$values),',','"','');
            }
            fclose($stream);
        }, 'ticket-operations-'.$periodValue.'.csv', ['Content-Type'=>'text/csv; charset=UTF-8','Cache-Control'=>'private, no-store']);
    }

    private static function csvCell(mixed $value): string|int
    {
        if (is_int($value)) return $value;
        $value = (string) $value;
        // Excel interprets operator prefixes after whitespace as formulas.
        return preg_match('/^(?:[\x00-\x20]*[=+\-@]|\t|\r|\n)/u',$value) ? "'".$value : $value;
    }
}
