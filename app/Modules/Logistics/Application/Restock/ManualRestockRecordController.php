<?php

namespace App\Modules\Logistics\Application\Restock;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Logistics\Infrastructure\Models\ManualRestockRecord;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductMaterialVersion;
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
    private const PROGRESS = ['ordered'=>'已下单', 'communicating'=>'沟通中', 'production'=>'正生产', 'received'=>'已入库', 'cancelled'=>'已取消'];
    private const HEADERS = ['下单部门','下单时间','SKU','产品名','物料号','月均（含分销）','下单数量','备注','商务入库时间','备货进度'];
    private const FIELDS = ['department','ordered_on','sku','product_id','material_version_id','product_name','material_number','monthly_average','order_quantity','remark','business_received_on','progress','revision'];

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
        $revision = (int) $request->validate(['revision'=>'required|integer|min:1'])['revision'];
        DB::transaction(function () use ($revision, $request, $record, $audit): void {
            $row = ManualRestockRecord::query()->lockForUpdate()->findOrFail($record);
            if ($row->revision !== $revision) {
                throw ValidationException::withMessages(['revision'=>'此记录已由其他员工更新，请刷新后再编辑。']);
            }
            $data = $this->validateRecord($request, $row);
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
        $sheet->setTitle('工厂下单');
        $sheet->fromArray(self::HEADERS, null, 'A1');
        $n = 2;
        foreach ($this->query($filters)->cursor() as $row) {
            $r = $this->row($row);
            $values = [$r['department'],$r['ordered_on'],$r['sku']??'',$r['product_name'],$r['material_number'],$r['monthly_average']??'',(string)$r['order_quantity'],$r['remark']??'',$r['business_received_on']??'',self::PROGRESS[$r['progress']]];
            foreach ($values as $i=>$value) {
                $sheet->setCellValueExplicit([$i+1,$n], $i===6 ? (int)$value : (string)$value, $i===6 ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
            }
            $n++;
        }
        $sheet->freezePane('D2');
        $sheet->setAutoFilter('A1:J'.max(1,$n-1));
        foreach (['A'=>12,'B'=>16,'C'=>18,'D'=>45,'E'=>24,'F'=>20,'G'=>16,'H'=>48,'I'=>18,'J'=>16] as $col=>$width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }
        $sheet->getStyle('A1:J1')->getFont()->setBold(true);
        $sheet->getStyle('H2:H'.max(2,$n-1))->getAlignment()->setWrapText(true);
        return response()->streamDownload(function () use ($book): void {
            try { (new Xlsx($book))->save('php://output'); }
            finally { $book->disconnectWorksheets(); }
        }, 'factory-orders-'.now('Asia/Shanghai')->format('Ymd').'.xlsx', ['Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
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
        if ($filters['search']!=='') $q->where(fn ($q)=>$q->where('product_name','like','%'.$filters['search'].'%')->orWhere('material_number','like','%'.$filters['search'].'%')->orWhere('sku','like','%'.$filters['search'].'%'));
        return $q->orderByDesc('ordered_on')->orderByDesc('id');
    }

    /** Read-only product master lookup. Exact matches come first; no inventory mutations. */
    public function skuLookup(Request $request): \Illuminate\Http\JsonResponse
    {
        $validated=$request->validate(['sku'=>'required|string|min:2|max:128']);
        $needle=mb_strtoupper(trim($validated['sku']),'UTF-8');
        if(mb_strlen($needle)<2)return response()->json(['matches'=>[],'limited'=>false]);
        $products=Product::query()->businessCatalog()
            ->whereRaw('SUBSTR(UPPER(TRIM(sku)), 1, ?) = ?', [mb_strlen($needle),$needle])
            ->with(['materialVersions'=>fn($q)=>$q->orderBy('id')])
            ->orderByRaw('CASE WHEN UPPER(TRIM(sku)) = ? THEN 0 ELSE 1 END',[$needle])
            ->orderByDesc('is_active')->orderBy('sku')->orderBy('id')->limit(21)->get();
        $exact=$products->filter(fn($p)=>mb_strtoupper(trim((string)$p->sku),'UTF-8')===$needle);
        if($exact->isNotEmpty()) $products=$exact;
        $limited=$products->count()>20;
        $matches=[];
        foreach($products->take(20) as $p) {
            $versions=$p->materialVersions->filter(fn($v)=>trim((string)$v->material_code)!==''&&trim((string)$v->material_name)!=='');
            if($versions->isEmpty()) {
                $matches[]=['sku'=>$p->sku,'product_id'=>(int)$p->id,'material_version_id'=>null,'display_name'=>$p->name,
                    'product_name'=>$p->material_full_name?:$p->name,'material_number'=>null,'active'=>(bool)$p->is_active,'verified'=>false,
                    'exact'=>mb_strtoupper(trim((string)$p->sku),'UTF-8')===$needle];
                continue;
            }
            foreach($versions as $v) {
                $matches[]=['sku'=>$p->sku,'product_id'=>(int)$p->id,'material_version_id'=>(int)$v->id,'display_name'=>$p->name,
                    'product_name'=>$v->material_name,'material_number'=>$v->material_code,'active'=>(bool)$p->is_active,
                    'verified'=>(bool)$v->factory_stock_approved,'exact'=>mb_strtoupper(trim((string)$p->sku),'UTF-8')===$needle];
            }
        }
        return response()->json(['matches'=>array_slice($matches,0,100),'limited'=>$limited||count($matches)>100]);
    }

    private function validateRecord(Request $request, ?ManualRestockRecord $existing = null): array
    {
        $data=$request->validate([
            'sku'=>'nullable|string|max:128',
            'product_id'=>'nullable|integer|min:1',
            'material_version_id'=>'nullable|integer|min:1',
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
        // Older cached clients must not erase the identity while editing a new record.
        if($existing)foreach(['sku','product_id','material_version_id'] as $field)if(!array_key_exists($field,$data))$data[$field]=$existing->{$field};
        // Legacy rows and deliberately manual unmatched entries remain editable.
        $data['sku']=trim((string)($data['sku']??''))?:null;
        $data['product_id']=isset($data['product_id'])?(int)$data['product_id']:null;
        $data['material_version_id']=isset($data['material_version_id'])?(int)$data['material_version_id']:null;
        if($existing && $existing->sku===$data['sku'] && $existing->product_id===$data['product_id'] && $existing->material_version_id===$data['material_version_id'] && $existing->material_version_id) {
            $data['product_name']=$existing->product_name; $data['material_number']=$existing->material_number;
            return $data; // Do not silently rewrite original purchase evidence on a progress update.
        }
        if($data['product_id']){
            $product=Product::query()->businessCatalog()->find($data['product_id']);
            if(!$product || !$data['sku'] || strcasecmp(trim((string)$product->sku),$data['sku'])!==0)throw ValidationException::withMessages(['sku'=>'SKU 与选择的库存商品不一致，请重新选择。']);
            $data['sku']=$product->sku;
            if($data['material_version_id']){
                $version=$product->materialVersions()->find($data['material_version_id']);
                if(!$version || trim((string)$version->material_name)==='' || trim((string)$version->material_code)==='')throw ValidationException::withMessages(['material_version_id'=>'请选择该 SKU 对应的有效物料。']);
                $data['product_name']=$version->material_name; $data['material_number']=$version->material_code;
            }
        }elseif($data['material_version_id']){
            throw ValidationException::withMessages(['sku'=>'请选择物料所属的 SKU。']);
        }
        return $data;
    }

    private function row(ManualRestockRecord $row): array
    {
        return ['id'=>$row->id,...$row->only(self::FIELDS),
            'ordered_on'=>$row->ordered_on?->toDateString(),
            'business_received_on'=>$row->business_received_on?->toDateString()];
    }
}
