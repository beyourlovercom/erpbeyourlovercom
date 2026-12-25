<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use App\Modules\Identity\Application\MailCenterReadState;
use App\Modules\Identity\Application\MailCenterReadSyncIntents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class MailCenterReadSyncIntentsTest extends TestCase
{
    use RefreshDatabase;

    private string $mailbox;

    private string $message;

    private string $key;

    private $vita;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vita = User::factory()->create(['is_active' => true]);
        $this->mailbox = str_repeat('a', 32);
        $this->message = str_repeat('b', 32);
        $this->key = str_repeat('c', 64);
        config(['support_triage.enabled' => true, 'support_triage.mailbox' => $this->mailbox, 'support_triage.vita_actor_id' => $this->vita->id,
            'byl_mail_center.support_workspace' => true, 'byl_mail_center.read_sync.enabled' => true, 'byl_mail_center.read_sync.historical_enabled' => true, 'byl_mail_center.read_sync.key' => $this->key,
            'support_triage.push_key' => str_repeat('d', 64)]);
    }

    public function test_explicit_read_generation_and_stale_receipt_cannot_override_new_intent(): void
    {
        $read = app(MailCenterReadState::class);
        $q = app(MailCenterReadSyncIntents::class);
        $this->assertFalse($read->mark($this->mailbox, $this->message, $this->vita->id, true));
        $first = $q->claim($this->mailbox)[0];
        $this->assertTrue($first['desired']);
        $this->assertFalse($q->enqueue($this->mailbox, $this->message, $this->vita->id, true));
        $this->assertTrue($read->mark($this->mailbox, $this->message, $this->vita->id, false));
        $this->assertFalse($q->receipt($this->mailbox, $first['operation_id'], $first['generation'], $first['lease_id'], ['status' => 'verified', 'seen' => true, 'epoch' => 4, 'uid' => 7]));
        $second = $q->claim($this->mailbox)[0];
        $this->assertFalse($second['desired']);
        $this->assertSame(2, $second['generation']);
        $this->assertTrue($q->receipt($this->mailbox, $second['operation_id'], 2, $second['lease_id'], ['status' => 'verified', 'seen' => false, 'epoch' => 4, 'uid' => 7]));
        $this->assertDatabaseHas('mail_center_read_sync_intents', ['message' => $this->message, 'status' => 'completed', 'confirmed_generation' => 2, 'provider_seen' => false]);
        $this->assertDatabaseCount('mail_center_read_marks', 0);
    }

    public function test_unknown_reclaims_same_operation_id_and_historical_never_unread(): void
    {
        $q = app(MailCenterReadSyncIntents::class);
        $this->assertFalse($q->enqueue($this->mailbox, $this->message, $this->vita->id, false, true));
        $this->assertFalse($q->enqueue($this->mailbox, $this->message, $this->vita->id, true, true));
        DB::table('mail_center_read_marks')->insert(['mailbox' => $this->mailbox, 'message' => $this->message, 'actor_id' => $this->vita->id, 'read_at' => now()->subDay()]);
        $this->assertTrue($q->enqueue($this->mailbox, $this->message, $this->vita->id, true, true));
        $a = $q->claim($this->mailbox)[0];
        $this->assertTrue($a['historical']);
        $this->assertSame([], $q->claim($this->mailbox));
        $q->receipt($this->mailbox, $a['operation_id'], 1, $a['lease_id'], ['status' => 'unknown']);
        $b = $q->claim($this->mailbox)[0];
        $this->assertSame($a['operation_id'], $b['operation_id']);
        $this->assertNotSame($a['lease_id'], $b['lease_id']);
        $this->assertFalse($q->receipt($this->mailbox, $a['operation_id'], 1, $a['lease_id'], ['status' => 'verified', 'seen' => true, 'epoch' => 1, 'uid' => 2]));
        $this->assertTrue($q->receipt($this->mailbox, $b['operation_id'], 1, $b['lease_id'], ['status' => 'verified', 'seen' => true, 'epoch' => 1, 'uid' => 2]));
        $this->assertFalse($q->enqueue($this->mailbox, $this->message, $this->vita->id, true, true));
    }

    public function test_worker_key_is_separate_mailbox_exact_and_default_off(): void
    {
        $q = app(MailCenterReadSyncIntents::class);
        $this->assertTrue($q->enqueue($this->mailbox, $this->message, $this->vita->id, true));
        $url = '/integration/mail-read-sync/claim';
        $this->postJson($url, ['mailbox' => $this->mailbox, 'limit' => 1], ['Authorization' => 'Bearer '.str_repeat('d', 64)])->assertForbidden();
        $h = ['Authorization' => 'Bearer '.$this->key];
        $this->postJson($url, ['mailbox' => str_repeat('f', 32), 'limit' => 1], $h)->assertForbidden();
        $r = $this->postJson($url, ['mailbox' => $this->mailbox, 'limit' => 1], $h)->assertOk()->json('items.0');
        $this->postJson('/integration/mail-read-sync/receipt', ['mailbox' => $this->mailbox, 'operation_id' => $r['operation_id'], 'generation' => 1, 'lease_id' => $r['lease_id'], 'status' => 'verified', 'seen' => true, 'epoch' => 5, 'uid' => 9], $h)->assertOk()->assertJsonPath('accepted', true);
        config(['byl_mail_center.read_sync.enabled' => false]);
        $this->postJson($url, ['mailbox' => $this->mailbox, 'limit' => 1], $h)->assertForbidden();
    }

    public function test_external_observation_is_read_only_and_not_attributed_to_human(): void
    {
        DB::table('support_mail_index')->insert(['id' => $this->message, 'received_at' => now()->timestamp, 'direction' => 'inbox', 'subject' => 'fixture']);
        $q = app(MailCenterReadSyncIntents::class);
        $this->assertTrue($q->observe($this->mailbox, $this->message, 0, null, true, 8, 12));
        $this->assertDatabaseHas('mail_center_read_marks', ['mailbox' => $this->mailbox, 'message' => $this->message, 'actor_id' => 0, 'origin' => 'provider']);
        $this->assertSame([], $q->claim($this->mailbox));
        $row = DB::table('mail_center_read_sync_intents')->where('message', $this->message)->first();
        $this->assertTrue($q->observe($this->mailbox, $this->message, 0, $row->operation_id, false, 8, 12));
        $this->assertDatabaseCount('mail_center_read_marks', 0);
        $this->assertTrue($q->enqueue($this->mailbox, $this->message, $this->vita->id, true));
        $this->assertFalse($q->observe($this->mailbox, $this->message, 0, $row->operation_id, false, 8, 12));
    }
    public function test_observation_window_keeps_recent_completed_including_old_backfill_origin(): void
    {
        $q=app(MailCenterReadSyncIntents::class);
        $old=str_repeat('1',32);$recent=str_repeat('2',32);$new=str_repeat('3',32);
        foreach([$old=>now()->subHours(49),$recent=>now()->subHours(47),$new=>now()] as $id=>$at){
            DB::table('support_mail_index')->insert(['id'=>$id,'received_at'=>$at->timestamp,'direction'=>'inbox','subject'=>'fixture']);
        }
        $this->assertFalse($q->observe($this->mailbox,$old,0,null,true,1,2));
        $this->assertTrue($q->observe($this->mailbox,$recent,0,null,true,1,2));
        // Old completed records remain retained; a stale receipt cannot mutate them.
        $this->assertDatabaseMissing('mail_center_read_sync_intents',['message'=>$old]);
        DB::table('mail_center_read_marks')->insert(['mailbox'=>$this->mailbox,'message'=>$old,'actor_id'=>$this->vita->id,'read_at'=>now()->subDays(3)]);
        $this->assertTrue($q->enqueue($this->mailbox,$old,$this->vita->id,true,true));
        $claim=$q->claim($this->mailbox)[0];
        $q->receipt($this->mailbox,$claim['operation_id'],1,$claim['lease_id'],['status'=>'verified','seen'=>true,'epoch'=>1,'uid'=>3]);
        DB::table('mail_center_read_sync_intents')->where('message',$recent)->update(['historical'=>true]);
        config(['byl_mail_center.read_sync.historical_enabled'=>false]);
        $ids=array_column($q->observationCandidates($this->mailbox), 'message');
        $this->assertContains($recent,$ids);
        $this->assertContains($new,$ids);
        $this->assertNotContains($old,$ids);
        $this->assertFalse($q->observe($this->mailbox,$old,1,$claim['operation_id'],false,1,3));
        $this->assertDatabaseHas('mail_center_read_marks',['message'=>$old]);
        $this->assertSame([], $q->claim($this->mailbox));
    }

    public function test_new_explicit_read_is_prioritized_ahead_of_unknown_without_historical_backfill(): void
    {
        $q=app(MailCenterReadSyncIntents::class);$new=str_repeat('d',32);
        config(['byl_mail_center.read_sync.historical_enabled'=>false]);
        $q->enqueue($this->mailbox,$this->message,$this->vita->id,true);
        $first=$q->claim($this->mailbox)[0];
        $q->receipt($this->mailbox,$first['operation_id'],1,$first['lease_id'],['status'=>'unknown']);
        $q->enqueue($this->mailbox,$new,$this->vita->id,true);
        $this->assertSame($new,$q->claim($this->mailbox,1)[0]['message']);
    }
}
