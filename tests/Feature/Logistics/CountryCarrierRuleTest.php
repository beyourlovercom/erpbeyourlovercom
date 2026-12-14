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
