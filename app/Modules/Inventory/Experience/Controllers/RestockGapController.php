<?php

namespace App\Modules\Inventory\Experience\Controllers;

use App\Modules\Inventory\Application\RestockGapCases;
use App\Modules\Inventory\Application\RestockGapSource;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

final class RestockGapController
{
    public function __construct(private readonly RestockGapCases $cases, private readonly RestockGapSource $source) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Inventory/RestockGaps',$this->pageProps($request));
    }

    public function pageProps(Request $request): array
    {
        abort_unless(config('restock_gap.enabled'),404);
        $data=$request->validate([
            'warehouse_id'=>['nullable','integer'],
            'state'=>['nullable','in:needs_action,following,healthy_transit,resolved,paused,all'],
            'q'=>['nullable','string','max:100'],
            'per_page'=>['nullable','integer','in:20,50,100'],
        ]);
        $warehouseId=isset($data['warehouse_id'])?(int)$data['warehouse_id']:null;
        $state=$data['state']??'needs_action';
        $search=$data['q']??'';
        $perPage=(int)($data['per_page']??20);
        $warehouses=$this->source->warehouses();
        abort_if($warehouseId && !collect($warehouses)->contains(fn($w)=>(int)$w->id===$warehouseId),404);
        return [
            ...$this->cases->page($warehouseId,$state,$search,$perPage),
            'warehouses'=>collect($warehouses)->map(fn($w)=>['id'=>$w->id,'name'=>$w->name])->all(),
            'filters'=>['warehouse_id'=>$warehouseId,'state'=>$state,'q'=>$search,'per_page'=>$perPage],
            'canOperate'=>$request->user()->can('inventory.operate'),
            'canConfigure'=>$request->user()->can('inventory.warehouses.manage'),
        ];
    }

    public function refresh(Request $request): RedirectResponse
    {
        abort_unless(config('restock_gap.enabled'),404);
        $data=$request->validate(['warehouse_id'=>['nullable','integer']]);
        $warehouses=collect($this->source->warehouses());
        if(!empty($data['warehouse_id'])){
            $warehouses=$warehouses->where('id',(int)$data['warehouse_id']);
            abort_if($warehouses->isEmpty(),404);
        }
        foreach($warehouses as $warehouse) $this->cases->refresh($warehouse);
        return back()->with('success','补货断档风险已更新。');
    }

    public function acknowledge(Request $request,int $case): RedirectResponse
    {
        abort_unless(config('restock_gap.enabled'),404);
        $data=$request->validate([
            'revision'=>['required','integer','min:1'],
            'plan'=>['required','in:wait,factory_direct,transfer,air'],
            'note'=>['nullable','string','max:2000'],
            'review_on'=>['nullable','date_format:Y-m-d'],
            'acknowledged'=>['accepted'],
        ]);
        $this->cases->acknowledge($case,(int)$data['revision'],$data['plan'],$data['note']??null,$data['review_on']??null,$request->user());
        return back()->with('success','处理方案已确认，移入跟进中。');
    }

    public function eta(Request $request): RedirectResponse
    {
        abort_unless(config('restock_gap.enabled'),404);
        $data=$request->validate([
            'warehouse_id'=>['required','integer'],
            'source_key'=>['required','string','max:80'],
            'expected_sellable_on'=>['nullable','date_format:Y-m-d'],
        ]);
        $warehouse=collect($this->source->warehouses())->firstWhere('id',(int)$data['warehouse_id']);
        abort_unless($warehouse,404);
        $this->cases->setEta($warehouse,$data['source_key'],$data['expected_sellable_on']??null,$request->user());
        return back()->with('success','预计可售上架日期已更新。');
    }
}
