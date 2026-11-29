<?php
namespace Tests\Feature;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
final class UserUiPreferenceTest extends TestCase
{
    use RefreshDatabase;
    public function test_preference_is_scoped_to_authenticated_account_and_overwritten_in_place(): void
    {
        $a = User::factory()->create(); $b = User::factory()->create(); $url = '/ui/preferences/grid.customers.groups.v1';
        $this->actingAs($a)->putJson($url, ['value' => ['columns' => [['key' => 'email', 'visible' => false]]]])->assertOk();
        $this->actingAs($a)->putJson($url, ['value' => ['columns' => [['key' => 'phone', 'visible' => true]]]])->assertOk();
        $this->assertDatabaseCount('user_ui_preferences', 1);
        $this->actingAs($a)->getJson($url)->assertOk()->assertJsonPath('value.columns.0.key', 'phone');
        $this->actingAs($b)->getJson($url)->assertOk()->assertJsonPath('value', null);
    }
    public function test_preference_routes_require_authentication(): void { $this->get('/ui/preferences/grid.customers.groups.v1')->assertRedirect('/login'); }
    public function test_large_compact_grid_layout_is_bounded_and_account_scoped(): void
    {
        $user=User::factory()->create();
        $other=User::factory()->create();
        $url='/ui/preferences/grid.orders.master.v1';
        $columns=array_map(fn ($i)=>['of__synthetic__'.str_repeat('a',45).$i,0,180,null],range(1,1600));
        $layout=['version'=>1,'compactColumns'=>$columns,'pinnedLeft'=>1,'pinnedRight'=>1,'density'=>'compact','pageSize'=>50];
        $this->assertGreaterThan(65535,strlen(json_encode($layout)));
        $this->actingAs($user)->putJson($url,['value'=>$layout])->assertOk();
        $readback=$this->actingAs($user)->getJson($url)->assertOk()->json('value');
        $expected=$layout; ksort($expected); ksort($readback);
        $this->assertSame($expected,$readback);
        $this->actingAs($other)->getJson($url)->assertOk()->assertJsonPath('value',null);
        $malformed=$layout;
        $malformed['compactColumns'][0][2]=['arbitrary'=>'blob'];
        $this->actingAs($user)->putJson($url,['value'=>$malformed])->assertUnprocessable();
        $malformed=$layout+['blob'=>str_repeat('x',500)];
        $this->actingAs($user)->putJson($url,['value'=>$malformed])->assertUnprocessable();
        $this->actingAs($user)->putJson('/ui/preferences/other.settings',['value'=>$layout])->assertUnprocessable();
        $readback=$this->actingAs($user)->getJson($url)->assertOk()->json('value');
        $expected=$layout; ksort($expected); ksort($readback);
        $this->assertSame($expected,$readback);
    }

    public function test_oversized_preference_payload_is_rejected(): void
    {
        $user = User::factory()->create();
        $response = $this->actingAs($user)->put('/ui/preferences/grid.customers.groups.v1', ['value' => ['blob' => str_repeat('x', 66000)]]);
        self::assertSame(302, $response->getStatusCode());
        $this->assertDatabaseCount('user_ui_preferences', 0);
    }
}
