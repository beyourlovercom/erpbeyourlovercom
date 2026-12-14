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

    public function test_regional_rules_protect_military_and_review_state_zip_and_territory_aliases(): void
    {
        $policy = app(\App\Modules\Logistics\Application\RegionalRoutingPolicy::class);
        foreach ([
            ['US',['state'=>'Alaska'],'ak','factory_compare'],
            ['US',['postal_code'=>'99501'],'ak','factory_compare'],
            ['US',['state'=>'Hawaii','postal_code'=>'96815-0001'],'hi','factory_compare'],
            ['US',['postal_code'=>'96720'],'hi','factory_compare'],
            ['US',['state'=>'PR','postal_code'=>'00601'],'pr','factory_compare'],
            ['US',['postal_code'=>'00901'],'pr','factory_compare'],
            ['PR',['postal_code'=>'00701'],'pr','factory_compare'],
            ['VI',['postal_code'=>'00820'],'vi','manual_compare'],
            ['US',['postal_code'=>'00820'],'vi','manual_compare'],
            ['US',['state'=>'AK','postal_code'=>'07001'],'ak','manual_compare'],
            ['US',['state'=>'CA','postal_code'=>'96815'],'hi','manual_compare'],
            ['US',['state'=>'HI','postal_code'=>'99501'],'ak','manual_compare'],
        ] as [$country,$ctx,$key,$action]) {
            $r=$policy->match($country,$ctx);
            self::assertSame($key,$r['key'],json_encode($ctx));
            self::assertSame($action,$r['action'],json_encode($ctx));
            self::assertTrue($r['human_review_required']);
        }
        foreach ([
            ['US',['state'=>'AE','city'=>'APO','postal_code'=>'96815']],
            ['US',['state'=>'CA','postal_code'=>'90210']],
            ['US',['postal_code'=>'96910']],
            ['CA',['postal_code'=>'99501']],
        ] as [$country,$ctx]) self::assertNull($policy->match($country,$ctx));
    }

    public function test_regional_crud_is_audited_normalized_and_does_not_override_country_carrier(): void
    {
        $this->withoutVite();
        $base='/logistics/carriers/regional-rules';
        $payload=['country_code'=>'United States','province_state'=>'California','postal_prefix'=>'902','action'=>'manual_compare','is_active'=>true];
        $this->actingAs($this->user(false))->post($base,$payload)->assertForbidden();
        $this->actingAs($this->user(true))->post($base,$payload)->assertRedirect();
        $rule=\App\Modules\Logistics\Infrastructure\Models\RegionalRoutingRule::sole();
        self::assertSame('US',$rule->country_code);
        self::assertSame('CA',$rule->province_state);
        $match=fn($country,$ctx)=>(new \App\Modules\Logistics\Application\RegionalRoutingPolicy)->match($country,$ctx);
        self::assertSame('manual_compare',$match('US',['state'=>'California','postal_code'=>'90210'])['action']);
        self::assertNull($match('US',['state'=>'CA','postal_code'=>'90001']));
        self::assertNull($match('US',['state'=>'TX','postal_code'=>'90210']));
        $this->post($base,[...$payload,'province_state'=>'CA'])->assertSessionHasErrors('postal_prefix');
        $this->post($base,[...$payload,'province_state'=>'','postal_prefix'=>''])->assertSessionHasErrors('province_state');
        $this->post($base,[...$payload,'postal_prefix'=>'9'])->assertSessionHasErrors('postal_prefix');
        $this->post($base,[...$payload,'country_code'=>'XX'])->assertSessionHasErrors('country_code');
        $this->patch($base.'/'.$rule->id,[...$payload,'is_active'=>false])->assertRedirect();
        self::assertNull($match('US',['state'=>'CA','postal_code'=>'90210']));
        $this->delete($base.'/'.$rule->id)->assertRedirect();
        self::assertNull($rule->fresh());
        foreach(['created','updated','deleted'] as $action) $this->assertDatabaseHas('audit_records',['action'=>'carrier.regional_rule.'.$action]);
        $this->post($base,['country_code'=>'US','province_state'=>'','postal_prefix'=>'006','action'=>'manual_compare','is_active'=>true])->assertRedirect();
        self::assertSame('pr',$match('US',['postal_code'=>'00601'])['key']);
        self::assertSame('factory_compare',$match('US',['postal_code'=>'00601'])['action']);
        self::assertSame('4PX',app(CarrierRoutingPolicy::class)->factoryRoute('US')['carrier']);
        self::assertSame('USPS',app(CarrierRoutingPolicy::class)->warehouseRoute('US','US-NY')['carrier']);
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
