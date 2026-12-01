<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Finance\Application\FxReferenceSettingsService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Read-only versioned quotation. Never falls back to a different warehouse, service or rate version. */
final class VersionedRateQuoteService
{
    public function __construct(private readonly FxReferenceSettingsService $fx) {}

    public function quote(array $request): array
    {
        return $this->calculate($request, false);
    }

    /** Draft transport-only reference, never an eligible/complete fulfillment quote. */
    public function quoteDraftTransport(array $request): array
    {
        return $this->calculate($request, true);
    }

    /** Explicit actual-weight-only reference; dimensions are unknown, never a complete quote. */
    public function quoteWeightOnlyReference(array $request, bool $draft): array
    {
        return $this->calculate($request, $draft, true);
    }

    private function calculate(array $request, bool $draft, bool $weightOnly = false): array
    {
        $id = $request['version_id'] ?? null;
        $date = $request['as_of'] ?? null;
        $warehouse = $request['warehouse_code'] ?? null;
        $carrier = $request['carrier'] ?? null;
        $service = $request['service'] ?? null;
        $country = $request['country'] ?? null;
        $postal = $request['postal_code'] ?? null;
        $packages = $request['packages'] ?? null;
        $handling = $request['handling_policy'] ?? 'internal';
        if (! is_int($id) || $id <= 0 || ! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
            || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))
            || ! is_string($warehouse) || ! $warehouse || ! is_string($carrier) || ! $carrier || ! is_string($service) || ! $service
            || ! is_string($country) || ! preg_match('/^[A-Z]{2}$/D', $country)
            || ! is_string($postal) || ! is_array($packages) || ! $packages || count($packages) > 100
            || ! in_array($handling, ['supplier', 'internal'], true)) {
            return $this->blocked('invalid_input');
        }
        $version = DB::table('logistics_rate_versions')->find($id);
        if ($draft) {
            if (! $version || $version->status !== 'draft') {
                return $this->blocked('draft_rate_version_required');
            }
        } elseif (! $version || $version->status !== 'approved' || ! $version->approved_at || ! $version->approved_by) {
            return $this->blocked('rate_version_not_approved');
        }
        if (! $version->effective_from || $date < $version->effective_from || ($version->effective_until && $date > $version->effective_until)) {
            return $this->blocked('rate_version_outside_effective_dates');
        }
        $bookKey = DB::table('logistics_rate_books')->where('id', $version->book_id)->value('key');
        $public = $bookKey === 'usps_public_20261004';
        $zone = null;
        $zoneRows = collect();
        $originZip = null;
        if ($public) {
            if (! $draft || $weightOnly || $carrier !== 'USPS' || ! in_array($service, ['priority', 'ground_advantage'], true) || $country !== 'US') {
                return $this->blocked('public_zone_reference_only');
            }
            $zip = trim($postal);
            if (! preg_match('/^\d{5}(?:-\d{4})?$/D', $zip)) {
                return $this->blocked('postal_code_invalid');
            }
            $originZip = DB::table('warehouses')->where('code', $warehouse)->where('country_code', 'US')
                ->where('is_active', true)->value('postal_code');
            if (! is_string($originZip) || ! preg_match('/^\d{5}$/D', trim($originZip))) {
                return $this->blocked('warehouse_origin_zip_missing');
            }
            $zoneRows = DB::table('logistics_rate_zones')->where('version_id', $id)->where('warehouse_code', $warehouse)
                ->where('carrier', 'USPS')->where('destination_country', 'US')->get();
            $originPrefix = substr(trim($originZip), 0, 3);
            $versionNotes = json_decode($version->notes ?? '[]', true);
            $zoneChartValidUntil = is_array($versionNotes) ? ($versionNotes['usps_zone_chart_sync']['valid_until'] ?? null) : null;
            if ($zoneRows->isEmpty() || $zoneRows->contains(fn ($row) => ! str_starts_with((string) $row->source_cells, 'GetZoneChart/'.$originPrefix.'/'))) {
                return $this->blocked('usps_zone_chart_missing');
            }
            if (! is_string($zoneChartValidUntil) || $date > $zoneChartValidUntil) {
                return $this->blocked('usps_zone_chart_outside_validity');
            }
            $rows = DB::table('logistics_rate_components')->where('version_id', $id)
                ->where('warehouse_code', 'USPS-PUBLIC')->where('carrier', $carrier)->where('service', $service)
                ->where('destination_country', $country)->orderBy('id')->get();
        } else {
            if (($request['reference_zone'] ?? null) !== null) {
                return $this->blocked('public_zone_reference_only');
            }
            $rows = DB::table('logistics_rate_components')->where('version_id', $id)
                ->where('warehouse_code', $warehouse)->where('carrier', $carrier)->where('service', $service)
                ->where('destination_country', $country)->orderBy('id')->get();
        }
        if ($draft) {
            $rows = $rows->where('component_type', 'transport')->values();
        }
        if ($rows->isEmpty()) {
            return $this->blocked('rate_scope_missing');
        }
        // The 1123 supplier workbook has two Australian zone matrices and
        // separate PH/MY labels. Bind only this exact archived source, for
        // draft transport estimates; never promote its evidence to approval.
        $sd1123 = $draft && $bookKey === 'speeda_sd' && $warehouse === 'FACTORY'
            && $carrier === 'SPEEDA' && DB::table('logistics_rate_source_files')
                ->where('id', $version->source_file_id)->value('sha256')
                === 'e7edd7f11d32773a9761122c5a08bebac8128cbf22075cc641d475e4e96caef6';
        if ($sd1123 && $country === 'KR' && in_array($service, ['sd_standard_battery', 'sd_standard_general'], true)) {
            if (! preg_match('/^\\d{5}$/D', trim($postal))) {
                return $this->blocked('postal_code_invalid');
            }
            if ($this->sd1123PostalEvidence($id, 'evidence.kr_excluded', $country, trim($postal))->isNotEmpty()) {
                return $this->blocked('postal_rate_excluded');
            }
        }
        if ($sd1123 && $rows->contains(fn ($r) => $r->destination_zone !== null)) {
            $resolved = $this->sd1123Zone($id, $country, $service, $postal, $rows);
            if (isset($resolved['reason'])) {
                return $this->blocked($resolved['reason']);
            }
            $zone = $resolved['zone'];
            $rows = $resolved['rows'];
        } elseif (! $public && $rows->contains(fn ($r) => $r->destination_zone !== null)) {
            $zones = DB::table('logistics_rate_zones')->where('version_id', $id)
                ->where('warehouse_code', $warehouse)->where('carrier', $carrier)->where('service', $service)
                ->where('destination_country', $country)->get();
            $zip = trim($postal);
            if ($country !== 'US' || ! preg_match('/^\d{5}(?:-\d{4})?$/D', $zip)) {
                return $this->blocked('postal_code_invalid');
            }
            $zip = substr($zip, 0, 5);
            $matches = $zones->filter(function ($z) use ($zip) {
                if (! in_array($z->postal_match_type, ['prefix', 'range', 'exact'], true)) {
                    return false;
                }
                $start = $z->postal_start;
                $end = $z->postal_end ?? $start;
                if (! preg_match('/^(\d{3}|\d{5})$/D', $start) || strlen($start) !== strlen($end) || ! ctype_digit($end)) {
                    return false;
                }
                $value = substr($zip, 0, strlen($start));
                if ($z->postal_match_type === 'exact' && strlen($start) !== 5) {
                    return false;
                }

                return strcmp($value, $start) >= 0 && strcmp($value, $end) <= 0;
            })->values();
            if ($matches->count() !== 1 || (! $draft && $matches[0]->review_status !== 'verified') || ! preg_match('/^[1-9]$/D', $matches[0]->zone_label)) {
                return $this->blocked('postal_zone_missing_or_ambiguous');
            }
            $zone = $matches[0]->zone_label;
            $rows = $rows->filter(fn ($r) => $r->destination_zone === null || $r->destination_zone === $zone)->values();
        }
        if ($sd1123) {
            foreach ($rows as $row) {
                $rule = json_decode($row->rule_spec, true);
                if (! is_array($rule)) {
                    continue;
                }
                // SDZH B63-B64: fuel included, max actual / DIM 8000.
                // The workbook does not specify rounding, so this remains an
                // unrounded transport reference. VAT is explicitly not included.
                if (str_starts_with($service, 'sd_europe_tax_') && ($rule['basis'] ?? null) === 'review_required') {
                    $rule = ['basis' => 'max', 'dim_divisor' => 8000, 'volume_unit' => 'cm3_kg', 'handling_included' => true,
                        'sd_reference_max_length_inclusive_cm' => 55, 'sd_reference_max_sum_inclusive_cm' => 90];
                    if (in_array($country, ['DE', 'FR', 'IT', 'ES'], true)) {
                        $rule['sd_reference_max_dimensions_inclusive_cm'] = [55, 40, 35];
                        $rule['sd_reference_min_face_cm'] = [15, 10];
                        $rule['sd_reference_max_sum_inclusive_cm'] = 130;
                    }
                    if ($country === 'RO' && $date >= '2025-12-30') {
                        $rule['sd_reference_fixed_surcharge'] = 42;
                    }
                    $prefixes = match ($country) {
                        'ES' => ['07', '35', '38', '51', '52'],
                        'PT' => ['9'],
                        default => [],
                    };
                    if ($prefixes) {
                        $rule['excluded_zip_prefixes'] = $prefixes;
                    }
                }
                // SD-S A260-A261: 1g increments and rectangular package limits.
                // The source does NOT specify a DIM divisor or weight basis.
                // This is an actual-weight-only scenario, never a full quote.
                if ($service === 'sd_small' && ($rule['basis'] ?? null) === 'review_required') {
                    $rule = ['basis' => 'actual', 'increment' => 0.001, 'handling_included' => true,
                        'sd_reference_max_dimensions_inclusive_cm' => [60, 50, 40], 'sd_reference_max_sum_inclusive_cm' => 90,
                        'sd_reference_min_face_cm' => [14, 9], 'sd_reference_max_actual_exclusive_kg' => 2,
                        'sd_reference_max_billed_exclusive_kg' => 2];
                    if (in_array($country, ['IN', 'AE', 'SA', 'MA', 'OM', 'BH', 'QA', 'KW'], true)) {
                        $rule['catalog_restriction_source_cell'] = 'A266';
                    }
                }
                if ($service === 'sd_standard_special') {
                    $prefixes = match ($country) {
                        'GB' => ['BFPO', 'GY', 'IM', 'JE'], 'FR' => ['96', '97', '98', '00'],
                        'ES' => ['35', '38'], 'PT' => ['9'], default => [],
                    };
                    if ($prefixes) {
                        $rule['excluded_zip_prefixes'] = $prefixes;
                    }
                    // Exact postal exclusions must not be converted to prefixes.
                    if ($country === 'DE' && in_array(trim($postal), ['78266', '27498'], true)) {
                        return $this->blocked('postal_rate_excluded');
                    }
                }
                if ($country === 'FR' && in_array($service, ['sd_standard_battery', 'sd_standard_general', 'sd_economy_battery', 'sd_economy_general', 'sd_island_general'], true)) {
                    $rule['excluded_zip_prefixes'] = ['97', '98', '00'];
                }
                if ($country === 'KR' && in_array($service, ['sd_standard_battery', 'sd_standard_general'], true)
                    && $this->sd1123PostalEvidence($id, 'evidence.kr_remote', $country, trim($postal))->isNotEmpty()) {
                    // A264 / A371: 30 CNY per parcel, not per kilogram.
                    $rule['sd_reference_fixed_surcharge'] = 30;
                }
                if ($service === 'sd_standard_special' && in_array($country, ['US', 'CA'], true)) {
                    // A40/A41 and A68: dimensions and oversized fee, in cm.
                    $rule['sd_reference_min_dimensions_exclusive_cm'] = [15, 10, 1];
                    $rule['sd_reference_max_length_exclusive_cm'] = $country === 'US' ? 50 : 60;
                    if ($country === 'US') {
                        $rule['sd_reference_max_sum_exclusive_cm'] = 120;
                    } else {
                        $rule['max_girth_cm'] = 270;
                    }
                    $rule['sd_reference_girth_fee_threshold_cm'] = 120;
                    $rule['sd_reference_girth_fee'] = 20;
                }
                $row->rule_spec = json_encode($rule, JSON_THROW_ON_ERROR);
            }
        }
        if (! $draft && $rows->contains(fn ($r) => $r->review_status !== 'verified')) {
            return $this->blocked('rate_rule_unreviewed');
        }
        if (! $public) {
            // Explicit coverage marker on approved transport rule; no implicit zero handling.
            $transport = $rows->where('component_type', 'transport')->values();
            $handlingRows = $rows->where('component_type', 'handling')->values();
            if ($transport->count() !== 1 || $handlingRows->count() > 1 || $rows->count() !== $transport->count() + $handlingRows->count()) {
                return $this->blocked('rate_components_missing_or_ambiguous');
            }
            $transportRule = json_decode($transport[0]->rule_spec, true);
            if (is_array($transportRule) && isset($transportRule['catalog_restriction_source_cell'])) {
                return $this->blocked('supplier_catalog_restriction');
            }
            if (! is_array($transportRule) || (! $draft && (($transportRule['coverage_complete'] ?? false) !== true
                || ($handlingRows->isEmpty() && ($transportRule['handling_included'] ?? false) !== true)))) {
                return $this->blocked('rate_coverage_unverified');
            }
        }
        $result = [];
        $packageZones = [];
        $taxReferences = [];
        $sdEu = $sd1123 && str_starts_with($service, 'sd_europe_tax_');
        $sdSmall = $sd1123 && $service === 'sd_small';
        $rateBands = DB::table('logistics_rate_bands')->whereIn('component_id', $rows->pluck('id'))->orderBy('sequence')->get()->groupBy('component_id');
        foreach ($packages as $index => $package) {
            if (! is_array($package) || (! $public && ($package['eligibility'] ?? null) !== 'confirmed')) {
                return $this->blocked('eligibility_unconfirmed');
            }
            $rawWeight = $package['weight_kg'] ?? null;
            $basis = $package['weight_basis'] ?? null;
            $quantity = $package['item_count'] ?? null;
            $dims = $package['dimensions_cm'] ?? null;
            if (! $this->positive($rawWeight) || ! in_array($basis, ['measured_packaged', 'estimated_packaged', 'bare'], true)) {
                return $this->blocked('missing_weight');
            }
            if (! is_int($quantity) || $quantity < 1 || $quantity > 10000) {
                return $this->blocked('invalid_quantity');
            }
            if (! $weightOnly && (! is_array($dims) || count($dims) !== 3 || count(array_filter($dims, fn ($v) => $this->positive($v))) !== 3)) {
                return $this->blocked('missing_dimensions');
            }
            $gross = (float) $rawWeight * ($basis === 'bare' ? 1.2 : 1);
            if (! is_finite($gross) || $gross > 1000 || (! $weightOnly && max($dims) > 10000)) {
                return $this->blocked('invalid_measurement');
            }
            $dims = $weightOnly ? [] : array_values(array_map('floatval', $dims));
            if ($sdEu || $sdSmall) {
                $tax = $this->sd1123TaxReference($package, $country, $sdEu);
                if (isset($tax['reason'])) {
                    return $this->blocked($tax['reason']);
                }
                $taxReferences[] = ['package_index' => $index, ...$tax];
            }
            $packageRows = $rows;
            $packageZone = $zone;
            if ($public) {
                $packageZone = $this->uspsZone($zoneRows, substr(trim($postal), 0, 5), $service, $gross);
                if ($packageZone === null) {
                    return $this->blocked('postal_zone_missing_or_ambiguous');
                }
                $packageZones[$index] = $packageZone;
                $packageRows = $rows->where('destination_zone', $packageZone)->values();
            }
            $transport = $packageRows->where('component_type', 'transport')->values();
            $handlingRows = $packageRows->where('component_type', 'handling')->values();
            if ($transport->count() !== 1 || $handlingRows->count() > 1 || $packageRows->count() !== $transport->count() + $handlingRows->count()) {
                return $this->blocked('rate_components_missing_or_ambiguous');
            }
            $orderedRows = $transport->concat($handlingRows);
            foreach ($orderedRows as $row) {
                $out = $this->component($row, $gross, $dims, $quantity, $date, $postal, $handling, $warehouse, $rateBands->get($row->id, collect()), $weightOnly);
                if (isset($out['reason'])) {
                    return $this->blocked($out['reason']);
                }
                $result[] = ['package_index' => $index, 'component_id' => $row->id, 'component_key' => $row->component_key,
                    'component_type' => $row->component_type, 'source_sheet' => $row->source_sheet, 'weight_basis' => $basis,
                    'input_weight_kg' => (float) $rawWeight, 'gross_weight_kg' => $gross, 'currency' => $row->currency,
                    'zone' => $packageZone, ...$out];
            }
            if (! $draft && $warehouse !== 'FACTORY' && $handling === 'internal' && $quantity > 1) {
                $result[] = ['package_index' => $index, 'component_type' => 'extra_item_handling', 'component_key' => 'owner_internal_extra_item',
                    'currency' => 'USD', 'amount' => (float) ($quantity - 1), 'source_sheet' => null, 'source_cells' => null];
            }
        }
        $totals = [];
        foreach ($result as $line) {
            $totals[$line['currency']] = round(($totals[$line['currency']] ?? 0) + $line['amount'], 6);
        }
        $fx = $this->fx->convertToCny(array_map(fn ($currency, $amount) => ['currency' => $currency, 'revenue' => $amount], array_keys($totals), array_values($totals)));
        $usedZones = array_values(array_unique(array_values($packageZones ?: ($zone !== null ? [0 => $zone] : []))));
        $summaryZone = count($usedZones) === 1 ? $usedZones[0] : null;

        if ($weightOnly) {
            return ['status' => 'weight_only_reference', 'reason' => 'dimensions_unavailable', 'version_id' => $id, 'as_of' => $date, 'zone' => $summaryZone, 'package_zones' => $packageZones, 'origin_zip' => $public ? $originZip : null,
                'components' => $result, 'native_totals' => null, 'total_cny' => null, 'reference_native_totals' => $totals,
                'reference_total_cny' => ($fx['available'] ?? false) ? $fx['amount_cny'] : null, 'fx' => $fx,
                'estimate_only' => true, 'eligible_for_ranking' => false, 'coverage' => $draft ? 'draft_actual_weight_transport_only' : 'actual_weight_only'];
        }
        if ($draft) {
            return ['status' => 'draft_estimate', 'reason' => $public ? 'public_zone_base_reference_only' : ($sdSmall ? 'sd_small_weight_basis_unverified' : ($sdEu ? 'sd_europe_rounding_vat_unverified' : 'unapproved_transport_reference')), 'version_id' => $id, 'as_of' => $date, 'zone' => $summaryZone, 'package_zones' => $packageZones, 'origin_zip' => $public ? $originZip : null,
                'components' => $result, 'native_totals' => null, 'total_cny' => null, 'reference_native_totals' => $totals,
                'reference_total_cny' => ($fx['available'] ?? false) ? $fx['amount_cny'] : null, 'fx' => $fx,
                'estimate_only' => true, 'eligible_for_ranking' => false,
                'coverage' => $public ? 'public_base_transport_only' : ($sdSmall ? 'actual_weight_scenario_only' : ($sdEu ? 'duty_included_vat_excluded_unrounded' : 'transport_only')),
                'tax_references' => $taxReferences];
        }

        return ['status' => ($fx['available'] ?? false) ? 'ready' : 'fx_unavailable',
            'reason' => ($fx['available'] ?? false) ? null : ($fx['reason'] ?? 'fx_unavailable'),
            'version_id' => $id, 'as_of' => $date, 'zone' => $summaryZone, 'package_zones' => $packageZones, 'origin_zip' => $public ? $originZip : null, 'components' => $result,
            'native_totals' => $totals, 'total_cny' => ($fx['available'] ?? false) ? $fx['amount_cny'] : null,
            'fx' => $fx, 'estimate_only' => true];
    }

    /**
     * Supplier quote scenario, not a tax determination. VAT is kept separate
     * from transport and never substituted for an actual invoice or sales VAT.
     */
    private function sd1123TaxReference(array $package, string $country, bool $eu): array
    {
        $value = $package['declared_value'] ?? null;
        $currency = $package['declared_currency'] ?? null;
        $tax = ['scope' => $eu ? 'duty_included_vat_excluded' : 'ddu_recipient_pays',
            'declared_value' => null, 'declared_currency' => null, 'carrier_vat_reference' => null,
            'status' => 'declaration_unverified'];
        if ($value === null && $currency === null) {
            return $tax;
        }
        if (! $this->positive($value) || ! is_string($currency) || ! in_array($currency, ['USD', 'EUR', 'SGD'], true)) {
            return ['reason' => 'declared_value_invalid'];
        }
        // Compare only in the source's explicit threshold currencies, not
        // approximate exchange-rate equivalents.
        $limit = $eu ? match ($currency) {'EUR' => 150, 'USD' => 155, default => null}
            : ($country === 'SG' ? ($currency === 'SGD' ? 400 : null) : ($currency === 'USD' ? 100 : null));
        if ($limit === null) {
            return ['reason' => 'declared_currency_unverified'];
        }
        if ((float) $value >= $limit) {
            return ['reason' => 'declared_value_outside_rule'];
        }
        $tax['declared_value'] = (float) $value;
        $tax['declared_currency'] = $currency;
        $tax['status'] = $eu ? 'vat_rate_or_ioss_unverified' : 'recipient_tax_not_estimated';
        if (! $eu) {
            return $tax;
        }
        $mode = $package['vat_mode'] ?? null;
        if ($mode === 'ioss_confirmed') {
            $tax['carrier_vat_reference'] = 0.0;
            $tax['status'] = 'ioss_carrier_collection_zero_sales_vat_separate';
        } elseif ($mode === 'supplier_prepay') {
            $rate = $package['verified_supplier_vat_percent'] ?? null;
            if (! is_numeric($rate) || ! is_finite((float) $rate) || (float) $rate <= 0 || (float) $rate > 98) {
                return $tax;
            }
            $tax['carrier_vat_reference'] = round((float) $value * ((float) $rate + 2) / 100, 4);
            $tax['supplier_vat_percent'] = (float) $rate;
            $tax['status'] = 'manual_supplier_rate_scenario_only';
        }

        return $tax;
    }

    /** Exact matches only; retain leading zeroes and never infer a missing postcode. */
    private function sd1123PostalEvidence(int $id, string $scope, string $country, string $postal): Collection
    {
        return DB::table('logistics_rate_zones')->where('version_id', $id)
            ->where('warehouse_code', 'FACTORY')->where('carrier', 'SPEEDA')
            ->where('destination_country', $country)->where('service', $scope)
            ->where('source_sheet', '邮编分区')->where('postal_match_type', 'exact')
            ->where('postal_start', $postal)->get();
    }

    private function sd1123Zone(int $id, string $country, string $service, string $postal, Collection $rows): array
    {
        $standard = in_array($service, ['sd_standard_battery', 'sd_standard_general'], true);
        $economy = in_array($service, ['sd_economy_battery', 'sd_economy_general'], true);
        $scope = match (true) {
            $country === 'AU' && $standard => 'evidence.au_zone_a',
            $country === 'AU' && $economy => 'evidence.au_zone_b',
            $country === 'MY' && $standard => 'evidence.my_zone',
            $country === 'PH' && $standard => 'evidence.ph_zone',
            default => null,
        };
        if ($scope === null) {
            return ['reason' => 'postal_zone_binding_unverified'];
        }
        $postal = trim($postal);
        $pattern = $country === 'MY' ? '/^\\d{5}$/D' : '/^\\d{4}$/D';
        if (! preg_match($pattern, $postal)) {
            return ['reason' => 'postal_code_invalid'];
        }
        if ($country === 'AU' && $this->sd1123PostalEvidence($id, 'evidence.au_excluded', $country, $postal)->isNotEmpty()) {
            return ['reason' => 'postal_rate_excluded'];
        }
        $labels = $this->sd1123PostalEvidence($id, $scope, $country, $postal)->pluck('zone_label')->unique()->values();
        if ($labels->count() !== 1) {
            return ['reason' => 'postal_zone_missing_or_ambiguous'];
        }
        $label = $labels[0];
        $canonical = match ($country) {
            'AU' => preg_match('/^澳大利亚-([1-4])区$/uD', $label, $m) ? $m[1].'区' : null,
            'MY' => in_array($label, ['西马', '东马'], true) ? $label : null,
            'PH' => match ($label) {
                '马尼拉大都会' => 'manila',
                '其他区域' => 'other',
                default => null,
            },
            default => null,
        };
        if ($canonical === null) {
            return ['reason' => 'postal_zone_binding_unverified'];
        }
        $matched = $rows->filter(function ($row) use ($country, $canonical) {
            $z = ltrim((string) $row->destination_zone, '/-');
            if ($country === 'PH') {
                $z = match ($z) {
                    '马尼拉大都区', '菲律宾马尼拉大都' => 'manila',
                    '其他地区', '菲律宾其他地区' => 'other',
                    default => null,
                };
            }

            return $z === $canonical;
        })->values();
        if ($matched->count() !== 1 || (json_decode($matched[0]->rule_spec, true)['basis'] ?? null) !== 'review_required') {
            return ['reason' => 'postal_zone_binding_unverified'];
        }
        // Standard A171-A172 / A280-A281 and economy A64-A65 / A73-A74.
        // This does not resolve cargo, duties, address types or other fees.
        $matched[0]->rule_spec = json_encode(['basis' => 'max', 'dim_divisor' => 8000,
            'volume_unit' => 'cm3_kg', 'increment' => 0.001, 'handling_included' => true], JSON_THROW_ON_ERROR);

        return ['zone' => $label, 'rows' => $matched];
    }

    private function uspsZone(Collection $zones, string $destinationZip, string $service, float $grossKg): ?string
    {
        $exceptionService = match ($service) {
            'priority' => 'priority',
            'ground_advantage' => $grossKg < 0.45359237 ? 'ground_advantage_under_16oz' : 'ground_advantage',
            default => null,
        };
        if ($exceptionService === null || ! preg_match('/^\d{5}$/D', $destinationZip)) {
            return null;
        }
        $matches = function (string $scope, int $digits) use ($zones, $destinationZip) {
            return $zones->filter(function ($row) use ($scope, $digits, $destinationZip) {
                if ($row->review_status !== 'verified' || $row->service !== $scope || ! in_array($row->postal_match_type, ['prefix', 'range', 'exact'], true)
                    || strlen((string) $row->postal_start) !== $digits || strlen((string) ($row->postal_end ?? $row->postal_start)) !== $digits) {
                    return false;
                }
                $start = (string) $row->postal_start;
                $end = (string) ($row->postal_end ?? $start);
                if (! ctype_digit($start) || ! ctype_digit($end)) {
                    return false;
                }
                if ($digits === 5 && $row->postal_match_type === 'prefix') {
                    return false;
                }
                if ($digits === 3 && $row->postal_match_type === 'exact') {
                    return false;
                }
                $value = substr($destinationZip, 0, $digits);

                return strcmp($value, $start) >= 0 && strcmp($value, $end) <= 0;
            })->values();
        };
        foreach ([$exceptionService, '*'] as $scope) {
            $exception = $matches($scope, 5);
            if ($exception->count() > 1) {
                return null;
            }
            if ($exception->count() === 1) {
                return preg_match('/^[1-9]$/D', (string) $exception[0]->zone_label) ? (string) $exception[0]->zone_label : null;
            }
        }
        $base = $matches('*', 3);
        if ($base->count() !== 1 || ! preg_match('/^[1-9]$/D', (string) $base[0]->zone_label)) {
            return null;
        }

        return (string) $base[0]->zone_label;
    }

    private function positive(mixed $v): bool
    {
        return is_numeric($v) && is_finite((float) $v) && (float) $v > 0;
    }

    private function blocked(string $reason): array
    {
        return ['status' => 'unavailable', 'reason' => $reason, 'components' => [], 'native_totals' => null, 'total_cny' => null, 'estimate_only' => true];
    }

    private function component(object $row, float $gross, array $dims, int $quantity, string $date, string $postal, string $handling, string $warehouse, Collection $rateBands, bool $weightOnly = false): array
    {
        $rule = json_decode($row->rule_spec, true);
        $known = ['basis', 'dim_divisor', 'volume_unit', 'volume_threshold', 'minimum', 'increment', 'max_actual_kg', 'max_billed',
            'max_dimensions_cm', 'min_dimensions_cm', 'max_girth_cm', 'excluded_zip_prefixes', 'fuel_percent', 'seasonal_fee', 'seasonal_mmdd',
            'coverage_complete', 'handling_included', 'rounding_tiers', 'dim_inches_rounding', 'dim_max_lb', 'dim_rounding_increment',
            'oversized_amount', 'oversized_length_girth_min_in', 'oversized_length_girth_max_in', 'nonstandard_length_fees',
            'nonstandard_volume_threshold_in3', 'nonstandard_volume_fee', 'sd_reference_fixed_surcharge',
            'sd_reference_min_dimensions_exclusive_cm', 'sd_reference_max_length_exclusive_cm',
            'sd_reference_max_sum_exclusive_cm', 'sd_reference_girth_fee_threshold_cm', 'sd_reference_girth_fee',
            'sd_reference_max_dimensions_inclusive_cm', 'sd_reference_min_face_cm', 'sd_reference_max_length_inclusive_cm',
            'sd_reference_max_sum_inclusive_cm', 'sd_reference_max_actual_exclusive_kg', 'sd_reference_max_billed_exclusive_kg'];
        if (! is_array($rule) || array_diff(array_keys($rule), $known)) {
            return ['reason' => 'rule_unsupported'];
        }
        $unit = $row->weight_unit;
        $factor = match ($unit) {
            'kg' => 1.0, 'lb' => 1 / 0.45359237, 'oz' => 16 / 0.45359237, default => null
        };
        if ($factor === null || ! in_array($row->pricing_mode, ['fixed_band', 'linear_band'], true)) {
            return ['reason' => 'rule_unsupported'];
        }
        rsort($dims, SORT_NUMERIC);
        if (isset($rule['sd_reference_max_actual_exclusive_kg']) && $gross >= $rule['sd_reference_max_actual_exclusive_kg']) {
            return ['reason' => 'package_weight_outside_rule'];
        }
        if (! $weightOnly) {
            foreach ($rule['sd_reference_max_dimensions_inclusive_cm'] ?? [] as $i => $limit) {
                if ($dims[$i] > $limit) {
                    return ['reason' => 'package_dimensions_outside_rule'];
                }
            }
            foreach ($rule['sd_reference_min_face_cm'] ?? [] as $i => $limit) {
                if ($dims[$i] < $limit) {
                    return ['reason' => 'package_dimensions_outside_rule'];
                }
            }
            if ((isset($rule['sd_reference_max_length_inclusive_cm']) && $dims[0] > $rule['sd_reference_max_length_inclusive_cm'])
                || (isset($rule['sd_reference_max_sum_inclusive_cm']) && array_sum($dims) > $rule['sd_reference_max_sum_inclusive_cm'])) {
                return ['reason' => 'package_dimensions_outside_rule'];
            }
        }
        if (! $weightOnly && isset($rule['sd_reference_min_dimensions_exclusive_cm'])) {
            foreach ($rule['sd_reference_min_dimensions_exclusive_cm'] as $i => $limit) {
                if ($dims[$i] <= $limit) {
                    return ['reason' => 'package_dimensions_outside_rule'];
                }
            }
        }
        if (! $weightOnly && ((isset($rule['sd_reference_max_length_exclusive_cm']) && $dims[0] >= $rule['sd_reference_max_length_exclusive_cm'])
            || (isset($rule['sd_reference_max_sum_exclusive_cm']) && array_sum($dims) >= $rule['sd_reference_max_sum_exclusive_cm']))) {
            return ['reason' => 'package_dimensions_outside_rule'];
        }
        foreach (['max_dimensions_cm', 'min_dimensions_cm'] as $key) {
            if (! isset($rule[$key])) {
                continue;
            }
            if (! is_array($rule[$key]) || count($rule[$key]) !== 3 || count(array_filter($rule[$key], fn ($v) => $this->positive($v))) !== 3) {
                return ['reason' => 'rule_unsupported'];
            }
            $limits = array_values(array_map('floatval', $rule[$key]));
            rsort($limits, SORT_NUMERIC);
            foreach ($dims as $i => $dim) {
                if (($key === 'max_dimensions_cm' && $dim >= $limits[$i]) || ($key === 'min_dimensions_cm' && $dim < $limits[$i])) {
                    return ['reason' => 'package_dimensions_outside_rule'];
                }
            }
        }
        if (isset($rule['max_girth_cm']) && (! $this->positive($rule['max_girth_cm']) || (! $weightOnly && $rule['max_girth_cm'] <= $dims[0] + 2 * ($dims[1] + $dims[2])))) {
            return ['reason' => 'package_dimensions_outside_rule'];
        }
        if (isset($rule['max_actual_kg']) && (! $this->positive($rule['max_actual_kg']) || $gross > (float) $rule['max_actual_kg'])) {
            return ['reason' => 'package_weight_outside_rule'];
        }
        if (isset($rule['excluded_zip_prefixes'])) {
            if (trim($postal) === '') {
                return ['reason' => 'postal_code_invalid'];
            }
            if (! is_array($rule['excluded_zip_prefixes'])) {
                return ['reason' => 'rule_unsupported'];
            }
            foreach ($rule['excluded_zip_prefixes'] as $prefix) {
                if (! is_string($prefix) || $prefix === '') {
                    return ['reason' => 'rule_unsupported'];
                }
                if (str_starts_with($postal, $prefix)) {
                    return ['reason' => 'postal_rate_excluded'];
                }
            }
        }
        $actual = $gross * $factor;
        $volume = $weightOnly ? null : array_product($dims);
        $dim = null;
        $basis = $rule['basis'] ?? null;
        if (! in_array($basis, ['actual', 'max', 'conditional_max'], true)) {
            return ['reason' => 'rule_unsupported'];
        }
        // Opt-in per source version; never alter an existing supplier's DIM convention.
        $inchRounding = $rule['dim_inches_rounding'] ?? null;
        $dimMaxLb = $rule['dim_max_lb'] ?? null;
        if (($inchRounding !== null && ($inchRounding !== 'ceil' || ($rule['volume_unit'] ?? null) !== 'in3_lb' || $basis === 'actual'))
            || ($dimMaxLb !== null && (! $this->positive($dimMaxLb) || ($rule['volume_unit'] ?? null) !== 'in3_lb' || $basis === 'actual'))) {
            return ['reason' => 'rule_unsupported'];
        }
        $raw = $actual;
        if ($basis !== 'actual' && ! $weightOnly) {
            if (! $this->positive($rule['dim_divisor'] ?? null)) {
                return ['reason' => 'rule_unsupported'];
            }
            $volumeUnit = $rule['volume_unit'] ?? null;
            if ($volumeUnit === 'cm3_kg') {
                $volumeNative = $volume;
                $dim = ($volumeNative / (float) $rule['dim_divisor']) * $factor;
            } elseif ($volumeUnit === 'in3_lb') {
                $volumeNative = $inchRounding === 'ceil'
                    ? array_product(array_map(static fn (float $cm): float => ceil(round($cm / 2.54, 10)), $dims))
                    : $volume / (2.54 ** 3);
                $dimLb = $volumeNative / (float) $rule['dim_divisor'];
                if ($dimMaxLb !== null) {
                    $dimLb = min($dimLb, (float) $dimMaxLb);
                }
                $dim = $dimLb * 0.45359237 * $factor;
                if ($volumeNative > (float) ($rule['volume_threshold'] ?? 0) && isset($rule['dim_rounding_increment'])) {
                    if (! $this->positive($rule['dim_rounding_increment'])) {
                        return ['reason' => 'rule_unsupported'];
                    }
                    $dimStep = (float) $rule['dim_rounding_increment'];
                    $dim = ceil(round($dim / $dimStep, 10)) * $dimStep;
                }
            } else {
                return ['reason' => 'rule_unsupported'];
            }
            if ($basis === 'conditional_max' && ! $this->positive($rule['volume_threshold'] ?? null)) {
                return ['reason' => 'rule_unsupported'];
            }
            if ($basis === 'max' || $volumeNative > (float) $rule['volume_threshold']) {
                $raw = max($actual, $dim);
            }
        }
        if ($weightOnly && $basis !== 'actual' && (! $this->positive($rule['dim_divisor'] ?? null)
            || ! in_array($rule['volume_unit'] ?? null, ['cm3_kg', 'in3_lb'], true)
            || ($basis === 'conditional_max' && ! $this->positive($rule['volume_threshold'] ?? null)))) {
            return ['reason' => 'rule_unsupported'];
        }
        $billed = $raw;
        if (isset($rule['minimum'])) {
            if (! $this->positive($rule['minimum'])) {
                return ['reason' => 'rule_unsupported'];
            }
            $billed = max($billed, (float) $rule['minimum']);
        }
        if (isset($rule['rounding_tiers'])) {
            $tiers = $rule['rounding_tiers'];
            if (isset($rule['increment']) || ! is_array($tiers) || ! array_is_list($tiers) || $tiers === []) {
                return ['reason' => 'rule_unsupported'];
            }
            $previous = 0.0;
            $step = null;
            foreach ($tiers as $i => $tier) {
                if (! is_array($tier) || ! array_key_exists('up_to', $tier) || ! $this->positive($tier['increment'] ?? null)) {
                    return ['reason' => 'rule_unsupported'];
                }
                $limit = $tier['up_to'];
                if ($limit === null) {
                    if ($i !== count($tiers) - 1) {
                        return ['reason' => 'rule_unsupported'];
                    }
                } elseif (! $this->positive($limit) || (float) $limit <= $previous) {
                    return ['reason' => 'rule_unsupported'];
                }
                if ($step === null && ($limit === null || $billed <= (float) $limit)) {
                    $step = (float) $tier['increment'];
                }
                if ($limit !== null) {
                    $previous = (float) $limit;
                }
            }
            if ($step === null || $tiers[count($tiers) - 1]['up_to'] !== null) {
                return ['reason' => 'rule_unsupported'];
            }
            $billed = ceil(round($billed / $step, 10)) * $step;
        } elseif (isset($rule['increment'])) {
            if (! $this->positive($rule['increment'])) {
                return ['reason' => 'rule_unsupported'];
            }
            $step = (float) $rule['increment'];
            $billed = ceil(round($billed / $step, 10)) * $step;
        }
        $billed = round($billed, 9);
        if (isset($rule['sd_reference_max_billed_exclusive_kg']) && $billed >= $rule['sd_reference_max_billed_exclusive_kg']) {
            return ['reason' => 'package_weight_outside_rule'];
        }
        if (isset($rule['max_billed']) && (! $this->positive($rule['max_billed']) || $billed > (float) $rule['max_billed'])) {
            return ['reason' => 'package_weight_outside_rule'];
        }
        // USPS nonstandard and length-plus-girth measurements are rounded to the nearest inch;
        // dimensional weight above one cubic foot separately uses upward whole-inch rounding.
        $inchDims = $weightOnly ? [] : array_map(static fn (float $cm): float => round($cm / 2.54), $dims);
        rsort($inchDims, SORT_NUMERIC);
        $lengthPlusGirth = $weightOnly ? null : $inchDims[0] + 2 * ($inchDims[1] + $inchDims[2]);
        $oversized = false;
        if (! $weightOnly && $row->carrier === 'USPS') {
            $maximumLengthPlusGirth = (float) ($rule['oversized_length_girth_max_in'] ?? 130);
            if ($lengthPlusGirth > $maximumLengthPlusGirth) {
                return ['reason' => 'package_dimensions_outside_rule'];
            }
        }
        if (! $weightOnly && $row->service === 'ground_advantage') {
            $minimumOversize = (float) ($rule['oversized_length_girth_min_in'] ?? 108);
            $oversized = $lengthPlusGirth > $minimumOversize;
            if ($oversized && ! $this->positive($rule['oversized_amount'] ?? null)) {
                return ['reason' => 'oversized_rate_missing'];
            }
        }
        $band = null;
        if ($oversized) {
            $base = (float) $rule['oversized_amount'];
        } else {
            $bands = $rateBands->filter(function ($band) use ($billed) {
                $min = $band->min_weight === null || ($band->min_inclusive ? $billed >= (float) $band->min_weight : $billed > (float) $band->min_weight);
                $max = $band->max_weight === null || ($band->max_inclusive ? $billed <= (float) $band->max_weight : $billed < (float) $band->max_weight);

                return $min && $max;
            })->values();
            if ($bands->count() !== 1) {
                return ['reason' => 'weight_band_missing_or_ambiguous'];
            }
            $band = $bands[0];
            if (! is_numeric($band->fixed_amount) || (float) $band->fixed_amount < 0) {
                return ['reason' => 'invalid_rate_amount'];
            }
            $base = (float) $band->fixed_amount;
        }
        if ($row->pricing_mode === 'linear_band') {
            if (! is_numeric($band->per_weight_amount) || (float) $band->per_weight_amount < 0) {
                return ['reason' => 'invalid_rate_amount'];
            }
            $base += $billed * (float) $band->per_weight_amount;
        }
        $extra = 0.0;
        if ($row->component_type === 'handling' && $quantity > 1 && ($handling === 'supplier' || $warehouse === 'FACTORY')) {
            if (! is_numeric($band->per_extra_item_amount) || (float) $band->per_extra_item_amount < 0) {
                return ['reason' => 'extra_item_rate_missing'];
            }
            $extra = ($quantity - 1) * (float) $band->per_extra_item_amount;
        }
        $seasonal = 0.0;
        if (array_key_exists('seasonal_fee', $rule)) {
            $range = $rule['seasonal_mmdd'] ?? null;
            if (! is_numeric($rule['seasonal_fee']) || (float) $rule['seasonal_fee'] < 0 || ! is_array($range) || count($range) !== 2 || ! is_string($range[0]) || ! is_string($range[1]) || $range[0] > $range[1]) {
                return ['reason' => 'rule_unsupported'];
            }
            $md = substr($date, 5);
            if ($md >= $range[0] && $md <= $range[1]) {
                $seasonal = (float) $rule['seasonal_fee'];
            }
        }
        $nonstandard = 0.0;
        if (! $weightOnly && ! $oversized && isset($rule['nonstandard_length_fees'])) {
            if (! is_array($rule['nonstandard_length_fees'])) {
                return ['reason' => 'rule_unsupported'];
            }
            foreach ($rule['nonstandard_length_fees'] as $fee) {
                if (! is_array($fee) || ! $this->positive($fee['min_exclusive_in'] ?? null)
                    || ! $this->positive($fee['max_inclusive_in'] ?? null) || ! is_numeric($fee['amount'] ?? null) || (float) $fee['amount'] < 0) {
                    return ['reason' => 'rule_unsupported'];
                }
                if ($inchDims[0] > (float) $fee['min_exclusive_in'] && $inchDims[0] <= (float) $fee['max_inclusive_in']) {
                    $nonstandard += (float) $fee['amount'];
                    break;
                }
            }
        }
        if (! $weightOnly && ! $oversized && isset($rule['nonstandard_volume_threshold_in3'], $rule['nonstandard_volume_fee'])) {
            if (! $this->positive($rule['nonstandard_volume_threshold_in3']) || ! is_numeric($rule['nonstandard_volume_fee']) || (float) $rule['nonstandard_volume_fee'] < 0) {
                return ['reason' => 'rule_unsupported'];
            }
            $feeDimensions = array_map(static fn (float $cm): float => round($cm / 2.54), $dims);
            $feeVolume = array_product($feeDimensions);
            if ($feeVolume > (float) $rule['nonstandard_volume_threshold_in3']) {
                $nonstandard += (float) $rule['nonstandard_volume_fee'];
            }
        }
        $nonstandard += (float) ($rule['sd_reference_fixed_surcharge'] ?? 0);
        if (! $weightOnly && isset($rule['sd_reference_girth_fee_threshold_cm'], $rule['sd_reference_girth_fee'])
            && $dims[0] + 2 * ($dims[1] + $dims[2]) >= $rule['sd_reference_girth_fee_threshold_cm']) {
            $nonstandard += (float) $rule['sd_reference_girth_fee'];
        }
        $fuel = $rule['fuel_percent'] ?? 0;
        if (! is_numeric($fuel) || (float) $fuel < 0 || (float) $fuel > 100) {
            return ['reason' => 'rule_unsupported'];
        }
        $amount = round(($base + $extra + $seasonal + $nonstandard) * (1 + (float) $fuel / 100), 6);

        return ['amount' => $amount, 'base_amount' => round($base, 6), 'extra_item_amount' => round($extra, 6),
            'seasonal_amount' => $seasonal, 'nonstandard_amount' => round($nonstandard, 6), 'oversized_price_applied' => $oversized,
            'fuel_amount' => round($amount - $base - $extra - $seasonal - $nonstandard, 6),
            'actual_weight' => round($actual, 9), 'dimensional_weight' => $dim === null ? null : round($dim, 9),
            'pre_rounding_weight' => round($raw, 9), 'billable_weight' => $billed, 'weight_unit' => $unit,
            'fixed_tariff_amount' => $band !== null ? (float) $band->fixed_amount : null,
            'weight_tariff_amount' => $band !== null && $row->pricing_mode === 'linear_band' ? round($billed * (float) $band->per_weight_amount, 6) : null,
            'band_id' => $band?->id, 'source_cells' => $band?->source_cells ?? ($oversized ? $row->source_cells : null), 'rule' => $rule];
    }
}
