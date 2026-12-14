<?php

namespace App\Modules\Logistics\Experience\Controllers;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Logistics\Application\RegionalRoutingPolicy;
use App\Modules\Logistics\Infrastructure\Models\RegionalRoutingRule;
use App\Support\Countries\CountryStandard;
use App\Support\Countries\UsStateStandard;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class RegionalRoutingRuleController
{
    private function validated(Request $request, ?RegionalRoutingRule $rule = null): array
    {
        $raw = $request->validate([
            'country_code'=>['required','string','max:100'],
            'province_state'=>['nullable','string','max:80'],
            'postal_prefix'=>['nullable','string','max:24'],
            'action'=>['required',Rule::in(['factory_compare','manual_compare'])],
            'is_active'=>['required','boolean'],
        ]);
        $country = CountryStandard::resolve($raw['country_code']);
        if (!$country) throw ValidationException::withMessages(['country_code'=>'请选择有效国家/地区。']);
        $state = RegionalRoutingPolicy::state($country,$raw['province_state'] ?? null);
        $zip = RegionalRoutingPolicy::postal($raw['postal_prefix'] ?? null);
        if ($state === '' && $zip === '') throw ValidationException::withMessages(['province_state'=>'州/省或邮编前缀至少填写一项。']);
        if (mb_strlen($state)>80 || ($country==='US' && $state!=='' && !UsStateStandard::resolve($state))) {
            throw ValidationException::withMessages(['province_state'=>'州/省无效；美国使用 USPS 州名或州代码。']);
        }
        if ($zip!=='' && !preg_match($country==='US' ? '/^\d{3,5}$/D' : '/^[A-Z0-9]{2,12}$/D',$zip)) {
            throw ValidationException::withMessages(['postal_prefix'=>'美国邮编前缀须为 3–5 位数字；其他国家须为 2–12 位字母数字。']);
        }
        $query = RegionalRoutingRule::query()->where('country_code',$country)->where('province_state',$state)->where('postal_prefix',$zip);
        if ($rule) $query->where('id','!=',$rule->id);
        if ($query->exists()) throw ValidationException::withMessages(['postal_prefix'=>'相同国家、州/省及邮编条件已存在。']);
        return ['country_code'=>$country,'province_state'=>$state,'postal_prefix'=>$zip,'action'=>$raw['action'],'is_active'=>$raw['is_active']];
    }

    public function store(Request $request): RedirectResponse
    {
        try {
            DB::transaction(function () use ($request): void {
                $rule = RegionalRoutingRule::query()->create($this->validated($request));
                $this->audit($request,'created',$rule,[],$this->snapshot($rule));
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['postal_prefix'=>'相同地区条件已存在。']);
        }
        return back()->with('success','区域规则已新增');
    }

    public function update(Request $request, RegionalRoutingRule $regionalRule): RedirectResponse
    {
        try {
            DB::transaction(function () use ($request,$regionalRule): void {
                $rule = RegionalRoutingRule::query()->lockForUpdate()->findOrFail($regionalRule->id);
                $before=$this->snapshot($rule);
                $rule->update($this->validated($request,$rule));
                if ($before!==$this->snapshot($rule)) $this->audit($request,'updated',$rule,$before,$this->snapshot($rule));
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['postal_prefix'=>'相同地区条件已存在。']);
        }
        return back()->with('success','区域规则已更新');
    }

    public function destroy(Request $request, RegionalRoutingRule $regionalRule): RedirectResponse
    {
        DB::transaction(function () use ($request,$regionalRule): void {
            $rule=RegionalRoutingRule::query()->lockForUpdate()->findOrFail($regionalRule->id);
            $this->audit($request,'deleted',$rule,$this->snapshot($rule),[]);
            $rule->delete();
        });
        return back()->with('success','区域规则已删除');
    }

    private function snapshot(RegionalRoutingRule $rule): array
    {
        return $rule->only(['country_code','province_state','postal_prefix','action','is_active']);
    }

    private function audit(Request $request,string $action,RegionalRoutingRule $rule,array $before,array $after): void
    {
        app(AuditRecorder::class)->record(AuditActor::user($request->user(),AuditSource::Web),
            'carrier.regional_rule.'.$action,RegionalRoutingRule::class,$rule->id,before:$before,after:$after,
            reason:'regional_routing_manual_review_configuration');
    }
}
