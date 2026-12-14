<?php

namespace Tests\Feature\Logistics;

use App\Models\Role;
use App\Models\User;
use App\Modules\Logistics\Application\CarrierRoutingPolicy;
use App\Modules\Logistics\Infrastructure\Models\Carrier;
use App\Modules\Logistics\Infrastructure\Models\CountryCarrierRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class CountryCarrierRuleTest extends TestCase
{
    use RefreshDatabase;

    public function test_initial_rules_and_existing_routing(): void
    {
        $routing = app(CarrierRoutingPolicy::class);
        foreach (['HK', 'MO'] as $code) {
            $route = $routing->factoryRoute($code);
            self::assertSame('SF Express', $route['carrier']);
            self::assertNotEmpty($route['service']);
            self::assertFalse($route['automatic_execution']);
            self::assertNull($route['rate_source']);
        }
        self::assertSame('4PX', $routing->factoryRoute('GB')['carrier']);
        self::assertSame('Weship', $routing->factoryRoute('MX')['carrier']);
        self::assertSame('USPS', $routing->warehouseRoute('US', 'US-NY')['carrier']);
    }

    public function test_rule_crud_and_permissions(): void
    {
        $this->withoutVite();
        $base = '/logistics/carriers/country-rules';
        $viewer = $this->user(false);
        $carrier = Carrier::query()->where('name', 'Weship')->firstOrFail();
        $payload = ['country_code' => 'Japan', 'carrier_id' => $carrier->id, 'is_active' => true];
        $this->actingAs($viewer)->get($base)->assertOk();
        $this->post($base, $payload)->assertForbidden();
        $this->actingAs($this->user(true))->post($base, $payload)->assertRedirect();
        $rule = CountryCarrierRule::query()->where('country_code', 'JP')->firstOrFail();
        self::assertSame('Weship', app(CarrierRoutingPolicy::class)->factoryRoute('JP')['carrier']);
        $this->post($base, [...$payload, 'country_code' => '日本'])->assertSessionHasErrors('country_code');
        $this->post($base, [...$payload, 'country_code' => 'XX'])->assertSessionHasErrors('country_code');
        $this->patch($base.'/'.$rule->id, [...$payload, 'is_active' => false])->assertRedirect();
        self::assertSame('4PX', app(CarrierRoutingPolicy::class)->factoryRoute('JP')['carrier']);
        $this->delete($base.'/'.$rule->id)->assertRedirect();
        self::assertNull($rule->fresh());
        foreach (['created', 'updated', 'deleted'] as $action) {
            $this->assertDatabaseHas('audit_records', ['action' => 'carrier.country_rule.'.$action]);
        }
    }

    public function test_overview_exposes_existing_policy_without_changing_route_or_granting_eligibility(): void
    {
        $routing = app(CarrierRoutingPolicy::class);
        self::assertSame($routing->factoryRoute('GB'), $routing->factoryRoute('AU'));
        $before = CountryCarrierRule::query()->count();
        $data = app(\App\Modules\Logistics\Application\CountryCarrierRuleOverview::class)->data();
        $rows = collect($data['rows'])->keyBy('key');
        self::assertSame(count($data['rows']), $rows->count());
        foreach (array_keys(config('carrier_routing.factory_country_overrides')) as $country) {
            $r = $rows->get($country.':FACTORY');
            self::assertNotNull($r);
            self::assertSame('legacy', $r['kind']);
            self::assertSame($routing->factoryRoute($country)['carrier'], $r['carrier_code']);
            self::assertSame($routing->factoryRoute($country)['service'] ?? null, $r['service']);
        }
        foreach (['HK', 'MO'] as $country) {
            self::assertSame('custom', $rows[$country.':FACTORY']['kind']);
        }
        foreach (config('carrier_routing.countries') as $country => $policy) {
            foreach (array_keys($policy['warehouses']) as $warehouse) {
                $r = $rows[$country.':'.$warehouse];
                self::assertSame('warehouse_fixed', $r['kind']);
                self::assertSame($routing->warehouseRoute($country, $warehouse)['carrier'], $r['carrier_code']);
            }
        }
        foreach (config('warehouse_routing.destination_allowlists.DE') as $country) {
            self::assertSame('DHL', $rows[$country.':DE']['carrier_code']);
        }
        self::assertSame('blocked', $rows['DK:DE']['allocation_strategy']);
        self::assertSame('warehouse_default', $rows['NO:DE']['kind']);
        self::assertSame($before, CountryCarrierRule::query()->count());
        $this->withoutVite();
        $this->actingAs($this->user(false))->get('/logistics/carriers/country-rules')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Logistics/Carriers/CountryRules')
                ->where('canOperate', false)->has('rules', $rows->count())->has('fallback'));
    }

    public function test_historical_rule_custom_override_and_disabled_fallback_remain_unambiguous(): void
    {
        $this->withoutVite();
        $this->actingAs($this->user(true));
        $base = '/logistics/carriers/country-rules';
        $carrier = Carrier::where('name', 'SF Express')->firstOrFail();
        $payload = ['country_code'=>'MX','carrier_id'=>$carrier->id,'is_active'=>true];
        $this->post($base,$payload)->assertRedirect();
        $rule = CountryCarrierRule::where('country_code','MX')->sole();
        $getRow = fn () => collect(app(\App\Modules\Logistics\Application\CountryCarrierRuleOverview::class)->data()['rows'])->where('key','MX:FACTORY')->sole();
        self::assertTrue($getRow()['has_legacy']);
        self::assertSame('SF Express', app(CarrierRoutingPolicy::class)->factoryRoute('MX')['carrier']);
        $this->patch($base.'/'.$rule->id,[...$payload,'is_active'=>false])->assertRedirect();
        self::assertFalse($getRow()['is_active']);
        self::assertSame('Weship', app(CarrierRoutingPolicy::class)->factoryRoute('MX')['carrier']);
        $this->delete($base.'/'.$rule->id)->assertRedirect();
        self::assertSame('legacy',$getRow()['kind']);
        self::assertSame('Weship',$getRow()['carrier_code']);
    }

    private function user(bool $operate): User
    {
        $role = Role::query()->create(['key' => 'country-carrier-'.uniqid(), 'label' => 'Country rules']);
        foreach ($operate ? ['logistics.view', 'logistics.operate'] : ['logistics.view'] as $permission) {
            $role->permissions()->firstOrCreate(['key' => $permission], ['label' => $permission]);
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);
        return $user;
    }
}
