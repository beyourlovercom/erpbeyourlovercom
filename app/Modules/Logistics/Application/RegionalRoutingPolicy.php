<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Logistics\Infrastructure\Models\RegionalRoutingRule;
use App\Support\Countries\CountryStandard;
use App\Support\Countries\UsStateStandard;

final class RegionalRoutingPolicy
{
    private ?array $custom = null;

    public static function state(string $country, ?string $state): string
    {
        $state = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $state ?? '') ?? ''));
        return $country === 'US' ? (UsStateStandard::resolve($state) ?? $state) : $state;
    }

    public static function postal(?string $value): string
    {
        return strtoupper(preg_replace('/[\s-]+/', '', trim($value ?? '')) ?? '');
    }

    public function customRules(): array
    {
        return $this->custom ??= RegionalRoutingRule::query()->orderBy('id')->get()->toArray();
    }

    public function overview(): array
    {
        return [
            'protected' => config('warehouse_routing.regional_review_rules', []),
            'military' => config('warehouse_routing.countries.US.rules.destination_constraints.military', []),
            'custom' => $this->customRules(),
        ];
    }

    /** Advisory review gate only. No warehouse eligibility or carrier override. */
    public function match(?string $country, array $context = []): ?array
    {
        $code = CountryStandard::resolve($country);
        if (!$code) return null;
        $state = self::state($code, $context['province_state'] ?? $context['state'] ?? null);
        $zip = self::postal($context['postal_code'] ?? $context['zip'] ?? null);
        $military = config('warehouse_routing.countries.US.rules.destination_constraints.military', []);
        $city = strtoupper(trim((string) ($context['city'] ?? '')));
        if ($code === 'US' && (in_array($city, $military['city_codes'] ?? [], true)
            || in_array($state, $military['state_codes'] ?? [], true))) return null;

        $hits = [];
        foreach (config('warehouse_routing.regional_review_rules', []) as $r) {
            $byTerritory = $r['territory_code'] === $code;
            $byState = $code === $r['country_code'] && $state === $r['state_code'];
            $byZip = $code === $r['country_code'] && preg_match('/^\d{5}(?:\d{4})?$/D', $zip)
                && in_array(substr($zip, 0, 3), $r['postal_prefixes'], true);
            if ($byTerritory || $byState || $byZip) $hits[] = $r;
        }
        if ($hits) {
            $rule = $hits[0];
            // Conflicting state and ZIP signals must never imply a preferred route.
            $conflict = count($hits) > 1 || ($code === 'US' && $state !== '' && $state !== $rule['state_code']);
            if ($zip !== '' && (!preg_match('/^\d{5}(?:\d{4})?$/D', $zip) || !in_array(substr($zip,0,3), $rule['postal_prefixes'], true))) $conflict = true;
            return $this->result($rule['key'], $rule['label'], $conflict ? 'manual_compare' : $rule['action'], $conflict);
        }

        // Custom rules are a further review restriction. Multiple matches
        // resolve to neutral manual review, never a conflicting priority.
        $matches = [];
        foreach ($this->customRules() as $r) {
            if (!$r['is_active'] || $r['country_code'] !== $code) continue;
            if ($r['province_state'] !== '' && $state !== $r['province_state']) continue;
            if ($r['postal_prefix'] !== '' && !str_starts_with($zip, $r['postal_prefix'])) continue;
            $matches[] = $r;
        }
        if (!$matches) return null;
        $rule = $matches[0];
        $conflict = count(array_unique(array_column($matches,'action'))) > 1;
        return $this->result('custom:'.$rule['id'], $code.' '.$rule['province_state'].' '.$rule['postal_prefix'], $conflict ? 'manual_compare' : $rule['action'], $conflict);
    }

    private function result(string $key, string $label, string $action, bool $conflict): array
    {
        return [
            'key'=>$key, 'label'=>trim($label), 'action'=>$action,
            'human_review_required'=>true, 'address_conflict'=>$conflict,
            'message'=>trim($label).'：'.($conflict ? '州/邮编或规则冲突，请核实地址并人工比价。' : ($action === 'factory_compare' ? '优先核实中国工厂可用渠道及完整费用，再比较海外仓；不得自动分仓。' : '人工核实可用渠道及完整费用，不预设低价路线。')),
        ];
    }
}
