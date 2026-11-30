<?php

namespace Tests\Unit;

use App\Modules\Logistics\Application\UsFulfillmentZoneResolver;
use App\Modules\Logistics\Application\WarehouseRoutingPolicy;
use App\Support\Countries\UsStateStandard;
use Tests\TestCase;

final class UsStateStandardTest extends TestCase
{
    public function test_all_fifty_states_and_special_us_postal_codes(): void
    {
        $states = [
            'Alabama' => 'AL', 'Alaska' => 'AK', 'Arizona' => 'AZ', 'Arkansas' => 'AR',
            'California' => 'CA', 'Colorado' => 'CO', 'Connecticut' => 'CT', 'Delaware' => 'DE',
            'Florida' => 'FL', 'Georgia' => 'GA', 'Hawaii' => 'HI', 'Idaho' => 'ID',
            'Illinois' => 'IL', 'Indiana' => 'IN', 'Iowa' => 'IA', 'Kansas' => 'KS',
            'Kentucky' => 'KY', 'Louisiana' => 'LA', 'Maine' => 'ME', 'Maryland' => 'MD',
            'Massachusetts' => 'MA', 'Michigan' => 'MI', 'Minnesota' => 'MN', 'Mississippi' => 'MS',
            'Missouri' => 'MO', 'Montana' => 'MT', 'Nebraska' => 'NE', 'Nevada' => 'NV',
            'New Hampshire' => 'NH', 'New Jersey' => 'NJ', 'New Mexico' => 'NM', 'New York' => 'NY',
            'North Carolina' => 'NC', 'North Dakota' => 'ND', 'Ohio' => 'OH', 'Oklahoma' => 'OK',
            'Oregon' => 'OR', 'Pennsylvania' => 'PA', 'Rhode Island' => 'RI', 'South Carolina' => 'SC',
            'South Dakota' => 'SD', 'Tennessee' => 'TN', 'Texas' => 'TX', 'Utah' => 'UT',
            'Vermont' => 'VT', 'Virginia' => 'VA', 'Washington' => 'WA', 'West Virginia' => 'WV',
            'Wisconsin' => 'WI', 'Wyoming' => 'WY',
        ];
        $this->assertCount(50, $states);
        foreach ($states + ['District of Columbia' => 'DC', 'Washington, D.C.' => 'DC', 'Puerto Rico' => 'PR', 'Guam' => 'GU', 'American Samoa' => 'AS', 'Northern Mariana Islands' => 'MP', 'U.S. Virgin Islands' => 'VI', 'Armed Forces Americas' => 'AA', 'Armed Forces Europe' => 'AE', 'Armed Forces Pacific' => 'AP'] as $name => $code) {
            $this->assertSame($code, UsStateStandard::resolve($name));
            $this->assertSame($code, UsStateStandard::resolve(' '.strtolower($code).' '));
        }
    }

    public function test_only_exact_us_values_are_normalized(): void
    {
        $this->assertSame('NY', UsStateStandard::resolve('  new   york '));
        foreach (['Boulder', 'XX', 'Colo', 'Ontario', '', null] as $invalid) {
            $this->assertNull(UsStateStandard::resolve($invalid));
        }
        $this->assertSame('CO', UsStateStandard::forAddress('USA', 'Colorado'));
        $this->assertSame('Colorado', UsStateStandard::forAddress('CA', 'Colorado'));
        $this->assertSame('Boulder', UsStateStandard::forAddress('US', 'Boulder'));
        $this->assertSame('Ontario', UsStateStandard::forAddress('CA', 'Ontario'));
    }

    public function test_routing_preserves_zone_conflicts_and_special_destination_rules(): void
    {
        $resolver = app(UsFulfillmentZoneResolver::class);
        $this->assertSame($resolver->resolve('80302', ['state' => 'CO']), $resolver->resolve('80302', ['state' => 'Colorado']));
        $this->assertSame('state_zip_zone_conflict', $resolver->resolve('80302', ['state' => 'New York'])['status']);
        $this->assertSame('unsupported_state', $resolver->resolve('80302', ['state' => 'Boulder'])['status']);
        $policy = app(WarehouseRoutingPolicy::class);
        $this->assertTrue($policy->isUsAkHiDestination(['state' => 'Hawaii']));
        $this->assertTrue($policy->isUsMilitaryDestination(['state' => 'Armed Forces Europe']));
    }
}
