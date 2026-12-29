<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Application\MailNativeSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class MailNativeSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_both_entries_bound_to_same_immutable_user_and_revocation(): void
    {
        $u = User::factory()->create(['is_active' => true]);
        $sid = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMN';
        config(['session.driver' => 'database', 'session.domain' => null, 'mail-native.enabled' => true, 'mail-native.transport_verified' => true,
            'mail-native.public_origin' => 'https://mail.beyourlover.com', 'mail-native.cache_store' => 'array',
            'mail-native.bindings' => ['admin' => ['erp_user_id' => $u->id, 'password_hash' => password_hash('password', PASSWORD_DEFAULT)]]]);
        DB::table('sessions')->insert(['id' => $sid, 'user_id' => $u->id, 'payload' => 'synthetic', 'last_activity' => now()->timestamp]);
        $s = app(MailNativeSession::class);
        $this->assertNull($s->login('unknown', 'password'));
        $this->assertNull($s->login('admin', 'wrong'));
        $ind = $s->login('admin', 'password');
        $this->assertNotNull($ind);
        $ticket = $s->issue($u, $sid);
        $this->assertNotNull($ticket);
        $grant = $s->exchange($ticket);
        $this->assertNotNull($grant);
        $this->assertNull($s->exchange($ticket));
        $this->assertSame($u->id, $s->verified($grant)->id);
        $this->assertSame($u->id, $s->verified($ind)->id);
        DB::table('sessions')->where('id', $sid)->delete();
        $this->assertNull($s->verified($grant));
        $this->assertSame($u->id, $s->verified($ind)->id);
        $u->forceFill(['is_active' => false])->save();
        $this->assertNull($s->verified($ind));
    }

    public function test_expiry_wrong_origin_default_off_and_no_implicit_binding(): void
    {
        $u = User::factory()->create(['is_active' => true]);
        $sid = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMN';
        $this->assertNull(MailNativeSession::origin());
        config(['session.driver' => 'database', 'session.domain' => null, 'mail-native.enabled' => true, 'mail-native.transport_verified' => true,
            'mail-native.public_origin' => 'https://mail.beyourlover.com', 'mail-native.cache_store' => 'array', 'mail-native.bindings' => []]);
        $s = app(MailNativeSession::class);
        $this->assertNull($s->issue($u, $sid));
        config(['mail-native.bindings' => ['admin' => ['erp_user_id' => $u->id, 'password_hash' => password_hash('password', PASSWORD_DEFAULT)]]]);
        DB::table('sessions')->insert(['id' => $sid, 'user_id' => $u->id, 'payload' => 'synthetic', 'last_activity' => now()->timestamp]);
        $ticket = $s->issue($u, $sid);
        $this->travel(61)->seconds();
        $this->assertNull($s->exchange($ticket));
        config(['mail-native.public_origin' => 'https://wrong.example.invalid']);
        $this->assertNull($s->login('admin', 'password'));
    }
}
