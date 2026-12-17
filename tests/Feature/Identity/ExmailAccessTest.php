<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use App\Modules\Identity\Application\ExmailAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class ExmailAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_grant_and_revoke_are_enforced_on_both_page_and_data(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['is_active' => true]);
        $staff = User::factory()->create(['is_active' => true]);
        Gate::define('system.permissions.manage', fn (User $user) => $user->is($admin));

        $this->actingAs($staff)->get('/exmail/settings')->assertForbidden();
        $this->get('/exmail/vita')->assertForbidden();
        $this->getJson('/exmail/vita/data')->assertForbidden();
        $this->postJson('/exmail/settings/bindings', ['user_id' => $staff->id, 'entry' => 'vita'])->assertForbidden();

        $this->actingAs($admin)->post('/exmail/settings/bindings', ['user_id' => $staff->id, 'entry' => 'vita'])->assertRedirect('/exmail/settings');
        $this->post('/exmail/settings/bindings', ['user_id' => $staff->id, 'entry' => 'vita'])->assertRedirect('/exmail/settings');
        $this->assertDatabaseCount('exmail_staff_bindings', 1);
        $this->actingAs($staff)->get('/exmail/vita')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('source', 'support'));
        $this->getJson('/exmail/vita/data')->assertStatus(503)->assertHeader('Cache-Control', 'no-store, private');
        $this->get('/exmail/support')->assertForbidden();
        $this->getJson('/exmail/greta/data')->assertForbidden();

        $this->actingAs($admin)->post('/exmail/settings/bindings', ['user_id' => $staff->id, 'entry' => 'greta', 'previous_entry' => 'vita'])->assertRedirect('/exmail/settings');
        $this->assertDatabaseCount('exmail_staff_bindings', 1);
        $this->assertSame('support', app(ExmailAccess::class)->sourceFor($staff, 'greta'));
        $this->actingAs($staff)->get('/exmail/vita')->assertForbidden();
        $this->getJson('/exmail/greta/data')->assertStatus(503);
        $this->actingAs($admin)->delete('/exmail/settings/bindings/'.$staff->id.'/greta')->assertStatus(303);
        $this->actingAs($staff)->getJson('/exmail/greta/data')->assertForbidden();
    }

    public function test_signed_support_inbox_is_shared_only_by_authorized_entries(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://100.64.0.7:8443/*' => Http::response([
            'folder' => 'inbox', 'items' => [[
                'id' => str_repeat('b', 32), 'from' => 'Synthetic', 'subject' => 'Fixture',
                'date_header' => '', 'snippet' => 'Plain text', 'actor' => 'must-not-leak',
            ]], 'actor' => 'must-not-leak',
        ])]);
        $vita = User::factory()->create(['is_active' => true]);
        $greta = User::factory()->create(['is_active' => true]);
        DB::table('exmail_staff_bindings')->insert([
            ['user_id' => $vita->id, 'entry' => 'vita', 'granted_by' => $vita->id],
            ['user_id' => $greta->id, 'entry' => 'greta', 'granted_by' => $vita->id],
        ]);
        $dir = realpath(sys_get_temp_dir()).'/exmail-'.bin2hex(random_bytes(10));
        mkdir($dir, 0700);
        $key = str_repeat('x', 32); // Synthetic unit-test fixture only.
        file_put_contents($dir.'/key', $key);
        chmod($dir.'/key', 0600);
        file_put_contents($dir.'/ca.pem', 'Synthetic transport fixture; HTTP is faked.');
        try {
            config([
                'byl_mail_center.transport' => 'private_tls',
                'byl_mail_center.endpoint' => 'https://100.64.0.7:8443',
                'byl_mail_center.private_peer' => '100.64.0.7',
                'byl_mail_center.private_ca' => $dir.'/ca.pem',
                'byl_mail_center.signing_key' => '',
                'byl_mail_center.signing_key_file' => $dir.'/key',
                'byl_mail_center.exmail_sources.support' => ['mailbox' => str_repeat('a', 32), 'actor' => 'exmail-read-support'],
                'byl_mail_center.exmail_read_enabled' => false,
            ]);
            $this->actingAs($vita)->getJson('/exmail/vita/data')->assertStatus(503);
            config(['byl_mail_center.exmail_read_enabled' => true]);
            $this->getJson('/exmail/greta/data')->assertForbidden();
            $this->getJson('/exmail/support/data')->assertForbidden();
            config(['byl_mail_center.exmail_sources.support' => null]);
            $this->getJson('/exmail/vita/data')->assertStatus(503);
            Http::assertNothingSent();
            config(['byl_mail_center.exmail_sources.support' => ['mailbox' => str_repeat('a', 32), 'actor' => 'exmail-read-support']]);
            $this->getJson('/exmail/vita/data?mailbox=other&actor=erp-1&path=%2Fv1%2Fsettings')
                ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('items.0.subject', 'Fixture')
                ->assertJsonMissingPath('actor')->assertJsonMissingPath('items.0.actor');
            $this->actingAs($greta)->getJson('/exmail/greta/data')->assertOk()->assertJsonPath('items.0.subject', 'Fixture');
            Http::assertSentCount(2);
            $path = '/v1/mailboxes/'.str_repeat('a', 32).'/folders/inbox';
            $nonces = [];
            foreach (Http::recorded() as [$request]) {
                $this->assertSame('GET', $request->method());
                $this->assertSame('https://100.64.0.7:8443'.$path, $request->url());
                $this->assertSame(['exmail-read-support'], $request->header('X-BYL-Actor'));
                $nonce = $request->header('X-BYL-Nonce')[0];
                $nonces[] = $nonce;
                $headers = \bylMailCenterHeaders($key, 'GET', $path, 'exmail-read-support', $request->header('X-BYL-Timestamp')[0], $nonce, '');
                $this->assertSame([$headers['X-BYL-Signature']], $request->header('X-BYL-Signature'));
            }
            $this->assertCount(2, array_unique($nonces));
        } finally {
            unlink($dir.'/ca.pem');
            unlink($dir.'/key');
            rmdir($dir);
        }
    }

    public function test_r5_separate_alias_pages_read_one_andy_source_only_for_existing_andy_session(): void
    {
        $this->withoutVite();
        Http::preventStrayRequests();
        $andy = User::factory()->create(['is_active' => true]);
        $other = User::factory()->create(['is_active' => true]);
        DB::table('exmail_staff_bindings')->insert([
            'user_id' => $andy->id, 'entry' => 'andy', 'granted_by' => $andy->id,
        ]);
        $id = str_repeat('d', 32);
        $path = '/v1/mailboxes/'.$id.'/folders/inbox';
        $endpoint = 'https://100.64.0.7:8443';
        Http::fake([$endpoint.$path => Http::response([
            'folder' => 'inbox', 'items' => [[
                'id' => str_repeat('c', 32), 'from' => 'Synthetic', 'subject' => 'R5 fixture',
                'date_header' => '', 'snippet' => 'Plain text',
            ]],
        ])]);
        $dir = realpath(sys_get_temp_dir()).'/exmail-'.bin2hex(random_bytes(10));
        mkdir($dir, 0700);
        file_put_contents($dir.'/key', str_repeat('y', 32));
        chmod($dir.'/key', 0600);
        file_put_contents($dir.'/ca.pem', 'Synthetic transport fixture; HTTP is faked.');
        try {
            config([
                'byl_mail_center.transport' => 'private_tls',
                'byl_mail_center.endpoint' => $endpoint,
                'byl_mail_center.private_peer' => '100.64.0.7',
                'byl_mail_center.private_ca' => $dir.'/ca.pem',
                'byl_mail_center.signing_key' => '',
                'byl_mail_center.signing_key_file' => $dir.'/key',
                'byl_mail_center.exmail_sources.andy' => ['mailbox' => $id, 'actor' => 'exmail-read-andy'],
                'byl_mail_center.exmail_read_enabled' => true,
                'byl_mail_center.exmail_uat_andy_aliases' => false,
                'byl_mail_center.exmail_uat_andy_user_id' => $andy->id,
            ]);
            $this->actingAs($andy)->getJson('/exmail/greta/data')->assertForbidden();
            config(['byl_mail_center.exmail_uat_andy_aliases' => true]);
            foreach (['andy', 'vita', 'greta'] as $entry) {
                $this->actingAs($other)->get('/exmail/'.$entry)->assertForbidden();
                $this->getJson('/exmail/'.$entry.'/data')->assertForbidden();
            }
            Http::assertNothingSent();

            foreach (['andy', 'vita', 'greta'] as $entry) {
                $this->actingAs($andy)->get('/exmail/'.$entry)->assertOk()
                    ->assertInertia(fn (AssertableInertia $page) => $page->where('entry', $entry)->where('source', 'andy'));
                $this->getJson('/exmail/'.$entry.'/data')->assertOk()->assertJsonPath('items.0.subject', 'R5 fixture');
            }
            Http::assertSentCount(3);
            foreach (Http::recorded() as [$request]) {
                $this->assertSame('GET', $request->method());
                $this->assertSame($endpoint.$path, $request->url());
                $this->assertSame(['exmail-read-andy'], $request->header('X-BYL-Actor'));
            }
            $this->app->instance('env', 'production');
            $this->getJson('/exmail/vita/data')->assertForbidden();
            $this->getJson('/exmail/greta/data')->assertForbidden();
            Http::assertSentCount(3);
            $this->assertDatabaseCount('exmail_staff_bindings', 1);
        } finally {
            $this->app->instance('env', 'testing');
            unlink($dir.'/ca.pem');
            unlink($dir.'/key');
            rmdir($dir);
        }
    }

    public function test_unknown_entries_and_inactive_workers_cannot_be_bound(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $disabled = User::factory()->create(['is_active' => false]);
        Gate::define('system.permissions.manage', fn (User $user) => $user->is($admin));
        $this->actingAs($admin)->postJson('/exmail/settings/bindings', ['user_id' => $disabled->id, 'entry' => 'vita'])->assertUnprocessable();
        $this->postJson('/exmail/settings/bindings', ['user_id' => $admin->id, 'entry' => 'unknown'])->assertUnprocessable();
        $this->getJson('/exmail/unknown/data')->assertNotFound();
        $this->assertSame(0, DB::table('exmail_staff_bindings')->count());
    }
}
