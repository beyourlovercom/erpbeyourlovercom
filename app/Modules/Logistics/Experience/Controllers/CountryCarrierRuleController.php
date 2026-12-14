<?php

namespace App\Modules\Logistics\Experience\Controllers;

use App\Modules\Logistics\Infrastructure\Models\Carrier;
use App\Modules\Logistics\Infrastructure\Models\CountryCarrierRule;
use App\Modules\Logistics\Application\CarrierServiceCatalog;
use App\Support\Countries\CountryStandard;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class CountryCarrierRuleController
{
    public function index(Request $request): Response
    {
        return Inertia::render('Logistics/Carriers/CountryRules', [
            'rules' => CountryCarrierRule::query()->with('carrier')->orderBy('country_code')->get()->map(fn ($r) => [
                'id' => $r->id, 'country_code' => $r->country_code, 'carrier_id' => $r->carrier_id,
                'carrier_name' => $r->carrier->displayName(), 'carrier_active' => $r->carrier->is_active,
                'is_active' => $r->is_active,
            ])->values(),
            'carriers' => Carrier::query()->where('is_active', true)->orderBy('id')->get()->map(fn ($c) => [
                'id' => $c->id, 'label' => $c->displayName(),
            ])->values(),
            'canOperate' => $request->user()->can('logistics.operate'),
        ]);
    }

    private function validated(Request $request, ?CountryCarrierRule $rule = null): array
    {
        $request->merge(['country_code' => CountryStandard::resolve((string) $request->input('country_code'))]);
        $unique = Rule::unique('logistics_country_carrier_rules', 'country_code');
        if ($rule) $unique->ignore($rule->id);
        $data = $request->validate([
            'country_code' => ['required', 'string', 'size:2', $unique],
            'carrier_id' => ['required', 'integer', Rule::exists('logistics_carriers', 'id')->where('is_active', true)],
            'is_active' => ['required', 'boolean'],
        ]);
        $carrier = Carrier::query()->findOrFail($data['carrier_id']);
        if ($data['is_active'] && ! app(CarrierServiceCatalog::class)->defaultService($carrier->name, $data['country_code'])) {
            throw ValidationException::withMessages(['carrier_id' => '该承运商没有可用运输服务。']);
        }
        return $data;
    }

    public function store(Request $request): RedirectResponse
    {
        CountryCarrierRule::query()->create($this->validated($request));
        return back()->with('success', '规则已新增');
    }

    public function update(Request $request, CountryCarrierRule $rule): RedirectResponse
    {
        $rule->update($this->validated($request, $rule));
        return back()->with('success', '规则已更新');
    }

    public function destroy(CountryCarrierRule $rule): RedirectResponse
    {
        $rule->delete();
        return back()->with('success', '规则已删除');
    }
}
