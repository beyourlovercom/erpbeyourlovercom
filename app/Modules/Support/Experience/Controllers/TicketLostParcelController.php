<?php

namespace App\Modules\Support\Experience\Controllers;

use App\Modules\Support\Application\TicketOS\LostParcelRegister;
use App\Modules\Support\Application\TicketOS\TicketCsv;
use Carbon\CarbonImmutable;
use App\Modules\Support\Infrastructure\Models\SupportTicket;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Inertia\Inertia;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class TicketLostParcelController
{
    public function __construct(private readonly LostParcelRegister $register) {}

    public function index(Request $request)
    {
        $actor = $this->register->actor($request->user());
        $table = LostParcelRegister::TABLE;
        $rows = $this->register->rows($actor);
        $warehouseIds = (clone $rows)->distinct()->pluck($table.'.warehouse_id');
        $warehouses = DB::table('warehouses')->whereIn('id', $warehouseIds)->orderBy('id')->get(['id','name']);
        $filters = $request->validate([
            'warehouse_id' => ['nullable','integer','min:1'], 'status' => ['nullable','in:open,completed'],
            'ticket_id' => ['sometimes','required','integer','min:1'],
        ]);
        $context = isset($filters['ticket_id']) ? $this->register->context($actor, (int) $filters['ticket_id']) : null;
        if (isset($filters['warehouse_id'])) {
            $rows->where($table.'.warehouse_id', $filters['warehouse_id']);
        }
        if (isset($filters['status'])) {
            $rows->where($table.'.status', $filters['status']);
        }
        $records = $rows->orderByDesc($table.'.id')->paginate(25, [
            $table.'.id', $table.'.support_ticket_id', $table.'.warehouse_id', $table.'.order_number',
            $table.'.tracking_number', $table.'.status', $table.'.created_at', $table.'.completed_at',
        ])->withQueryString();
        $numbers = SupportTicket::query()->whereKey($records->getCollection()->pluck('support_ticket_id')->unique())
            ->get(['id', 'public_ticket_number'])->mapWithKeys(fn (SupportTicket $ticket) => [$ticket->id => $ticket->ticket_number]);
        $records->through(function (object $row) use ($numbers): object {
            $row->ticket_number = $numbers->get($row->support_ticket_id);
            return $row;
        });

        return Inertia::render('Customers/Support/LostParcels', [
            'records' => $records, 'warehouses' => $warehouses, 'filters' => $filters,
            'canOperate' => $actor->can('customers.operate'), 'ticketContext' => $context,
        ]);
    }

    public function store(Request $request)
    {
        $actor = $this->register->actor($request->user(), write: true);
        $payload = $request->validate([
            'ticket_id' => ['required','integer','min:1'], 'order_number' => ['required','string','max:128'],
            'tracking_number' => ['required','string','max:128'],
        ]);
        try {
            $this->register->register($actor, (int) $payload['ticket_id'], $payload['order_number'], $payload['tracking_number']);
        } catch (HttpExceptionInterface $failure) {
            if ($request->expectsJson() || !in_array($failure->getStatusCode(), [409, 422], true)) throw $failure;
            throw ValidationException::withMessages(['tracking_number' => $failure->getMessage()]);
        }
        return back(303);
    }

    public function complete(Request $request, int $record)
    {
        $actor = $this->register->actor($request->user(), write: true);
        $request->validate(['confirm_compensated' => ['accepted']]);
        $this->register->complete($actor, $record);
        return back(303);
    }

    public function export(Request $request)
    {
        $actor = $this->register->actor($request->user());
        $input = $request->validate(['warehouse_id' => ['required','integer','min:1']]);
        $id = (int) $input['warehouse_id'];
        $table = LostParcelRegister::TABLE;
        $rows = $this->register->rows($actor)->where($table.'.warehouse_id', $id)
            ->where($table.'.status','open')->orderBy($table.'.id')->limit(3001)
            ->get([$table.'.order_number', $table.'.tracking_number']);
        abort_if($rows->isEmpty(), 404, '该仓没有待赔偿记录。');
        abort_if($rows->count() > 3000, 422, '待赔偿记录超过 3000 行，未导出不完整文件。');
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('待赔偿丢件');
        $sheet->fromArray(['客户订单号','物流单号']);
        foreach ($rows as $i => $row) {
            $sheet->setCellValueExplicit('A'.($i+2), $row->order_number, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('B'.($i+2), $row->tracking_number, DataType::TYPE_STRING);
        }
        foreach (['A','B'] as $column) $sheet->getColumnDimension($column)->setWidth(28);
        return response()->streamDownload(static function () use ($book): void {
            try { (new Xlsx($book))->save('php://output'); }
            finally { $book->disconnectWorksheets(); }
        }, 'warehouse-'.$id.'-lost-parcels.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
        ]);
    }
    public function csv(Request $request)
    {
        $actor=$this->register->actor($request->user());
        $input=$request->validate(['warehouse_id'=>['nullable','integer','min:1'],'status'=>['nullable','in:open,completed']]);
        $range=TicketCsv::periodBounds($request);
        if($range) abort_unless(TicketOperationsReportController::allows($actor),403);
        $table=LostParcelRegister::TABLE;
        $rows=$this->register->rows($actor)->join('support_tickets as t','t.id','=',$table.'.support_ticket_id')
            ->leftJoin('warehouses as w','w.id','=',$table.'.warehouse_id')
            ->leftJoin('shipments as s','s.id','=',$table.'.shipment_id')
            ->when(isset($input['warehouse_id']),fn($q)=>$q->where($table.'.warehouse_id',$input['warehouse_id']))
            ->when($range!==null,fn($q)=>$q->where($table.'.created_at','<',$range[1])
                ->where(fn($q)=>$q->whereNull($table.'.completed_at')->orWhere($table.'.completed_at','>=',$range[0])))
            ->when(isset($input['status']),function($q) use($input,$range,$table){
                if(!$range) $q->where($table.'.status',$input['status']);
                elseif($input['status']==='completed') $q->where($table.'.completed_at','<',$range[1]);
                else $q->where(fn($q)=>$q->whereNull($table.'.completed_at')->orWhere($table.'.completed_at','>=',$range[1]));
            })
            ->orderBy($table.'.id')->get([$table.'.id',$table.'.support_ticket_id','t.public_ticket_number',$table.'.order_number',
                $table.'.tracking_number','w.name as warehouse','s.carrier',$table.'.status',$table.'.created_at',$table.'.completed_at']);
        $date=static fn($stamp)=>$stamp?CarbonImmutable::parse($stamp,'UTC')->setTimezone('Asia/Shanghai')->format('Y-m-d H:i:s'):'';
        $export=$rows->map(fn($r)=>[
            $r->public_ticket_number!==null?'#'.$r->public_ticket_number:'TKT-'.str_pad((string)$r->support_ticket_id,8,'0',STR_PAD_LEFT),
            $r->order_number,$r->tracking_number,$r->warehouse,$r->carrier,'',$date($r->created_at),
            ($range ? ($r->completed_at && $r->completed_at < $range[1]) : $r->status==='completed')?'已完结':'待赔偿',
            !$range || ($r->completed_at && $r->completed_at < $range[1])?$date($r->completed_at):'','',
        ])->all();
        return TicketCsv::download('warehouse-lost-parcels'.($range?'-'.$range[2]:'').'.csv',
            ['工单编号','官网订单号','物流单号','发货仓库','承运商','丢件说明','登记日期','赔偿进度','赔偿完结日期','仓库处理备注'],$export);
    }

}
