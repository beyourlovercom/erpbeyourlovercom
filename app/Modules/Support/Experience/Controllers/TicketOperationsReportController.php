<?php

namespace App\Modules\Support\Experience\Controllers;

use App\Modules\Identity\Application\DealerAccountAccess;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Support\Application\TicketOS\TicketOperationsReport;
use App\Modules\Support\Application\TicketOS\TicketWorkbenchAccess;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class TicketOperationsReportController
{
    public static function allows(?User $user): bool
    {
        return config('ticket_os.simple_operations_enabled') && $user instanceof User
            && !DealerAccountAccess::external($user) && TicketWorkbenchAccess::allows($user) && $user->can('analysis.view');
    }

    private function summary(Request $request, TicketOperationsReport $report, bool $details = false): array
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
            return $report->monthly($user, $month, $details);
        }
        $week = $input['week'] ?? $report::currentWeek();
        if (isset($input['month']) || $week < '2000-W01' || $week > $report::currentWeek()
            || $report::weekStart($week)->format('o-\WW') !== $week) {
            throw ValidationException::withMessages(['week' => '请选择有效的当前周或历史周。']);
        }
        return $report->weekly($user, $week, $details);
    }

    public function index(Request $request, TicketOperationsReport $report): Response
    {
        return Inertia::render('Customers/Support/TicketOperationsReport', ['report' => $this->summary($request, $report)]);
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
