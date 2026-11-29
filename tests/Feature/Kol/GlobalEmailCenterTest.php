<?php

namespace Tests\Feature\Kol;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\Kol\Application\AffiliateWp\ConnectorResponse;
use App\Modules\Kol\Application\Contracts\AffiliateWpGateway;
use App\Modules\Kol\Application\Contracts\WooEmailManagementGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Tests\TestCase;

final class GlobalEmailCenterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function actor(array $permissions): User
    {
        $role = Role::create(['key' => 'email_v2_'.uniqid(), 'label' => 'Email']);
        foreach ($permissions as $p) {
            $role->permissions()->attach(Permission::firstOrCreate(['key' => $p], ['label' => $p]));
        }
        $u = User::factory()->create(['is_active' => true]);
        $u->roles()->attach($role);

        return $u;
    }

    private function gateway(array $items): void
    {
        $mock = Mockery::mock(AffiliateWpGateway::class);
        $mock->shouldReceive('descriptor')->andReturn(['configured' => true, 'connection_key' => 'fixture']);
        $mock->shouldReceive('snapshot')->with('woo-email-settings', null)->andReturn(new ConnectorResponse(true, '1', 'fixture', 'fixture', ['items' => $items, 'next_cursor' => null]));
        $this->app->instance(AffiliateWpGateway::class, $mock);
    }

    public function test_global_admin_sees_native_and_extension_definitions_but_not_affiliate_without_permission(): void
    {
        $this->gateway([['provider' => 'woocommerce', 'source_id' => 'extension_email', 'label' => 'Extension email', 'runtime_enabled' => true, 'is_manual' => false, 'recipient' => 'Customer', 'content_type' => 'text/html', 'editor_label' => 'WooCommerce', 'fields' => [['key' => 'subject', 'label' => 'Subject', 'type' => 'text', 'value' => 'Order {order_number}'], ['key' => 'api_token', 'value' => 'DO_NOT_PROJECT']], 'unsupported_fields' => [['key' => 'api_token', 'label' => 'Private field', 'type' => 'password', 'value' => 'DO_NOT_PROJECT']]]]);
        $this->actingAs($this->actor(['system.permissions.manage']))->get('/settings/emails')->assertOk()->assertDontSee('DO_NOT_PROJECT')->assertInertia(fn (Assert $page) => $page->component('Settings/EmailCenter/Index')->where('woo.status', 'ready')->where('woo.items.0.id', 'woo:extension_email')->where('woo.items.0.fields.0.value', 'Order {order_number}')->has('woo.items.0.fields', 1)->where('affiliate', null));
        $this->patch('/settings/emails/affiliate/settings', [])->assertForbidden();
    }

    public function test_affiliate_existing_settings_are_reused_and_old_url_redirects(): void
    {
        $this->gateway([]);
        $this->actingAs($this->actor(['system.permissions.manage', 'kol.view', 'kol.affiliates.manage']))->get('/kol/email-center')->assertRedirect('/settings/emails?tab=affiliate');
        $this->get('/settings/emails')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Settings/EmailCenter/Index')->where('affiliate.settings.delay_minutes', 60)->where('affiliate.tasks.total', 0));
        $this->actingAs($this->actor(['kol.view', 'kol.affiliates.manage']))->get('/settings/emails')->assertForbidden();
    }

    public function test_native_mutation_permission_and_default_off(): void
    {
        $transport = Mockery::mock(WooEmailManagementGateway::class);
        $transport->shouldNotReceive('manageWooEmail');
        $this->app->instance(WooEmailManagementGateway::class, $transport);
        $data = ['operation' => 'update', 'email_id' => 'new_order', 'field' => 'subject', 'revision' => str_repeat('a', 64), 'value' => 'Fixture subject'];
        $this->actingAs($this->actor(['kol.view']))->postJson('/settings/emails/woo', $data)->assertForbidden();
        $this->actingAs($this->actor(['system.permissions.manage']))->postJson('/settings/emails/woo', $data)->assertStatus(503);
    }

    public function test_management_routes_pass_only_declared_fields_and_guard_recipient(): void
    {
        $this->gateway([]);
        config(['kol.woo_email_management.enabled' => true, 'kol.woo_email_management.test_recipient' => 'fixture@example.test']);
        $transport = Mockery::mock(WooEmailManagementGateway::class);
        $transport->shouldReceive('manageWooEmail')->once()->with(['operation' => 'appearance'])->andReturn(new ConnectorResponse(true, '1', 'a', 'fixture', ['fields' => [], 'revision' => str_repeat('b', 64)]));
        $transport->shouldReceive('manageWooEmail')->once()->with(['operation' => 'update', 'email_id' => 'new_order', 'field' => 'subject', 'revision' => str_repeat('a', 64), 'value' => 'Fixture subject'])->andReturn(new ConnectorResponse(true, '1', 'b', 'fixture', ['revision' => str_repeat('c', 64)]));
        $transport->shouldReceive('manageWooEmail')->once()->with(['operation' => 'preview', 'email_id' => 'new_order'])->andReturn(new ConnectorResponse(true, '1', 'c', 'fixture', ['html' => '<p>Dummy order</p>', 'subject' => 'Fixture', 'sample' => true]));
        $transport->shouldReceive('manageWooEmail')->once()->with(['operation' => 'test', 'email_id' => 'new_order', 'recipient' => 'fixture@example.test'])->andReturn(new ConnectorResponse(true, '1', 'd', 'fixture', ['status' => 'mail_accepted', 'sample' => true]));
        $this->app->instance(WooEmailManagementGateway::class, $transport);
        $this->actingAs($this->actor(['system.permissions.manage']));
        $this->postJson('/settings/emails/woo', ['operation' => 'appearance'])->assertOk()->assertJsonPath('data.revision', str_repeat('b', 64));
        $this->postJson('/settings/emails/woo', ['operation' => 'update', 'email_id' => 'new_order', 'field' => 'subject', 'revision' => str_repeat('a', 64), 'value' => 'Fixture subject', 'unexpected' => 'ignored'])->assertOk();
        $this->postJson('/settings/emails/woo', ['operation' => 'preview', 'email_id' => 'new_order'])->assertOk()->assertJsonPath('data.sample', true);
        $this->postJson('/settings/emails/woo', ['operation' => 'test', 'email_id' => 'new_order', 'recipient' => 'other@example.test'])->assertStatus(422);
        $this->postJson('/settings/emails/woo',['operation' => 'test', 'email_id' => 'new_order', 'recipient' => 'fixture@example.test'])->assertOk()->assertJsonPath('data.status','mail_accepted');
    }
}
