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
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class TicketOperationsReportController
{
    private function summary(Request $request, TicketOperationsReport $report): array
    {
        abort_unless(config('ticket_os.enabled') && config('ticket_os.simple_operations_enabled'), 404);
        $user = $request->user();
        abort_unless($user instanceof User && ! DealerAccountAccess::external($user) && TicketWorkbenchAccess::allows($user) && $user->can('analysis.view'), 403);
        $month = $request->validate(['month' => ['sometimes', 'required', 'date_format:Y-m']])['month'] ?? $report::currentMonth();
        if ($month < '2000-01' || $month > $report::currentMonth()) {
            throw ValidationException::withMessages(['month' => '请选择当前月或历史月份。']);
        }

        return $report->monthly($user, $month);
    }

    public function index(Request $request, TicketOperationsReport $report): Response
    {
        return Inertia::render('Customers/Support/TicketOperationsReport', ['report' => $this->summary($request, $report)]);
    }

    public function export(Request $request, TicketOperationsReport $report): StreamedResponse
    {
        $data = $this->summary($request, $report);
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle('月度运营统计');
        $rows = [
            ['月份', $data['month']], ['时区', $data['timezone']], ['截止（不含）', $data['local_cutoff']],
            ['新开工单', $data['tickets_opened']], ['诊断记录', $data['diagnoses_recorded']],
            ['工厂补产品登记', $data['factory']['records'] ?? '数据源未启用'],
            ['登记需补件数（不代表已补）', $data['factory']['registered_units'] ?? '数据源未启用'],
            ['新登记丢件', $data['loss']['recorded'] ?? '未启用或无权限'],
            ['本期标记已完结', $data['loss']['completed'] ?? '未启用或无权限'],
            ['截止仍未完结', $data['loss']['remaining_at_cutoff'] ?? '未启用或无权限'],
            ['范围', '仅统计 ERP 当前权限内已登记记录，不代表历史全量。0 表示无可见登记，不代表没有发生。'],
        ];
        foreach ($rows as $i => [$label, $value]) {
            $sheet->setCellValueExplicit('A'.($i + 1), $label, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('B'.($i + 1), $value, is_int($value) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
        }
        $sheet->getColumnDimension('A')->setWidth(38);
        $sheet->getColumnDimension('B')->setWidth(77);

        return response()->streamDownload(static function () use ($book): void {
            try {
                (new Xlsx($book))->save('php://output');
            } finally {
                $book->disconnectWorksheets();
            }
        }, 'ticket-operations-'.$data['month'].'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
