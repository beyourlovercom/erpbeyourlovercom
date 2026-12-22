<?php

namespace App\Modules\Logistics\Application\Restock;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Logistics\Infrastructure\Models\ManualRestockRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ManualRestockRecordController
{
    private const DEPARTMENTS = ['007', 'b2b'];
    private const PROGRESS = ['ordered'=>'已下单', 'communicating'=>'沟通中', 'production'=>'正生产', 'received'=>'已入库'];
    private const HEADERS = ['下单部门','下单时间','产品名','物料号','月均（含分销）','下单数量','备注','商务入库时间','备货进度'];
    private const FIELDS = ['department','ordered_on','product_name','material_number','monthly_average','order_quantity','remark','business_received_on','progress','revision'];

    public function index(Request $request): Response
    {
        $filters = $this->filters($request);
        return Inertia::render('SCM/RestockRecords', [
            'records' => $this->query($filters)->paginate(50)->withQueryString()->through(fn (ManualRestockRecord $r) => $this->row($r)),
            'filters' => $filters,
            'departments' => self::DEPARTMENTS,
            'progressLabels' => self::PROGRESS,
            'canEdit' => Gate::allows('logistics.operate'),
            'today' => now('Asia/Shanghai')->toDateString(),
        ]);
    }

    public function store(Request $request, AuditRecorder $audit): RedirectResponse
    {
        $data = $this->validateRecord($request);
        DB::transaction(function () use ($data, $request, $audit): void {
            $row = ManualRestockRecord::query()->create([...$data, 'created_by'=>$request->user()->id, 'updated_by'=>$request->user()->id, 'revision'=>1]);
            $audit->record(AuditActor::user($request->user(), AuditSource::Web), 'restock.manual_record_created', ManualRestockRecord::class, $row->id, after: $this->row($row), reason:'manual_restock_record');
        });
        return back(303);
    }

    public function update(Request $request, int $record, AuditRecorder $audit): RedirectResponse
    {
        $data = $this->validateRecord($request);
        $revision = (int) $request->validate(['revision'=>'required|integer|min:1'])['revision'];
        DB::transaction(function () use ($data, $revision, $request, $record, $audit): void {
            $row = ManualRestockRecord::query()->lockForUpdate()->findOrFail($record);
            if ($row->revision !== $revision) {
                throw ValidationException::withMessages(['revision'=>'此记录已由其他员工更新，请刷新后再编辑。']);
            }
            $before = $this->row($row);
            $row->fill([...$data, 'updated_by'=>$request->user()->id, 'revision'=>$revision+1])->save();
            $audit->record(AuditActor::user($request->user(), AuditSource::Web), 'restock.manual_record_updated', ManualRestockRecord::class, $row->id, $before, $this->row($row), 'manual_restock_record');
        });
        return back(303);
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = $this->filters($request);
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('备货记录');
        $sheet->fromArray(self::HEADERS, null, 'A1');
        $n = 2;
        foreach ($this->query($filters)->cursor() as $row) {
            $r = $this->row($row);
            $values = [$r['department'],$r['ordered_on'],$r['product_name'],$r['material_number'],$r['monthly_average']??'',(string)$r['order_quantity'],$r['remark']??'',$r['business_received_on']??'',self::PROGRESS[$r['progress']]];
            foreach ($values as $i=>$value) {
                $sheet->setCellValueExplicit([$i+1,$n], $i===5 ? (int)$value : (string)$value, $i===5 ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
            }
            $n++;
        }
        $sheet->freezePane('C2');
        $sheet->setAutoFilter('A1:I'.max(1,$n-1));
        foreach (['A'=>12,'B'=>16,'C'=>45,'D'=>24,'E'=>20,'F'=>16,'G'=>48,'H'=>18,'I'=>16] as $col=>$width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }
        $sheet->getStyle('A1:I1')->getFont()->setBold(true);
        $sheet->getStyle('G2:G'.max(2,$n-1))->getAlignment()->setWrapText(true);
        return response()->streamDownload(function () use ($book): void {
            try { (new Xlsx($book))->save('php://output'); }
            finally { $book->disconnectWorksheets(); }
        }, 'restock-records-'.now('Asia/Shanghai')->format('Ymd').'.xlsx', ['Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    private function filters(Request $request): array
    {
        $v=$request->validate([
            'department'=>['nullable',Rule::in(self::DEPARTMENTS)],
            'progress'=>['nullable',Rule::in(array_keys(self::PROGRESS))],
            'search'=>'nullable|string|max:128',
        ]);
        return ['department'=>$v['department']??'', 'progress'=>$v['progress']??'', 'search'=>trim($v['search']??'')];
    }

    private function query(array $filters): Builder
    {
        $q=ManualRestockRecord::query();
        if ($filters['department']!=='') $q->where('department',$filters['department']);
        if ($filters['progress']!=='') $q->where('progress',$filters['progress']);
        if ($filters['search']!=='') $q->where(fn ($q)=>$q->where('product_name','like','%'.$filters['search'].'%')->orWhere('material_number','like','%'.$filters['search'].'%'));
        return $q->orderByDesc('ordered_on')->orderByDesc('id');
    }

    private function validateRecord(Request $request): array
    {
        return $request->validate([
            'department'=>['required',Rule::in(self::DEPARTMENTS)],
            'ordered_on'=>'required|date_format:Y-m-d',
            'product_name'=>'required|string|max:255',
            'material_number'=>'required|string|max:128',
            'monthly_average'=>'nullable|string|max:32',
            'order_quantity'=>'required|integer|min:1|max:1000000000',
            'remark'=>'nullable|string|max:2000',
            'business_received_on'=>'nullable|date_format:Y-m-d',
            'progress'=>['required',Rule::in(array_keys(self::PROGRESS))],
        ]);
    }

    private function row(ManualRestockRecord $row): array
    {
        return ['id'=>$row->id,...$row->only(self::FIELDS),
            'ordered_on'=>$row->ordered_on?->toDateString(),
            'business_received_on'=>$row->business_received_on?->toDateString()];
    }
}
