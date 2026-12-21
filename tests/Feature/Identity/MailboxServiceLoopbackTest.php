<?php

namespace Tests\Feature\Identity;

use App\Models\Permission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class MailboxServiceLoopbackTest extends TestCase
{
    use RefreshDatabase;

    public function test_laravel_session_to_real_independent_mail_center_and_readback(): void
    {
        $python = getenv('BYL_MAIL_TEST_PYTHON');
        if (! $python) {
            $this->markTestSkipped('Explicit isolated Python runtime required.');
        }
        $admin=User::factory()->create(['is_active'=>true,'permission_mode'=>'custom']);
        $admin->customPermissions()->attach(Permission::query()->firstOrCreate(['key'=>'system.permissions.manage'],['label'=>'Manage permissions']));
        $staff=User::factory()->create(['is_active'=>true]);
        $other=User::factory()->create(['is_active'=>true]);
        $key=base64_encode(random_bytes(32));
        $fixtureRoot = sys_get_temp_dir().'/byl-mail-fixture-'.bin2hex(random_bytes(16));
        mkdir($fixtureRoot, 0700);
        $fixtureRoot=realpath($fixtureRoot);
        $keyFile=$fixtureRoot.'/erp-signing.key';
        file_put_contents($keyFile, base64_decode($key, true));
        chmod($keyFile, 0600);
        $process=new Process([$python,base_path('apps/byl-mail-center/tests/serve_fixture.py')],base_path(),[
            'BYL_FIXTURE_ROOT'=>$fixtureRoot,'BYL_FIXTURE_SIGNING_KEY'=>$key,'BYL_FIXTURE_ADMIN'=>'erp-'.$admin->id,'PYTHONDONTWRITEBYTECODE'=>'1',
        ]);
        $process->setTimeout(20);
        $process->start();
        try {
            $ready=$process->waitUntil(fn ($type,$output)=>$type===Process::OUT && preg_match('/^\d+\s*$/D', $output));
            $this->assertTrue($ready);
            $port=(int)trim($process->getOutput());
            $this->assertGreaterThan(0,$port);
            config(['byl_mail_center.pilot'=>true,'byl_mail_center.endpoint'=>'http://127.0.0.1:'.$port,'byl_mail_center.signing_key'=>'','byl_mail_center.signing_key_file'=>$keyFile]);
            $this->actingAs($staff)->postJson('/account/mailboxes/provision',[
                'address'=>'employee@example.test','password'=>'fixture-only','kind'=>'personal','sync_days'=>30,
            ])->assertOk()->assertJsonPath('ok',true);
            $response=$this->getJson('/account/mailboxes/data')->assertOk()->assertJsonPath('online',true)->assertJsonPath('mailboxes.0.address','employee@example.test')->assertDontSee('fixture-only');
            $mid=$response->json('mailboxes.0.id');
            $workspace='/account/mailboxes/'.$mid.'/workspace';
            $this->getJson($workspace.'/folders/inbox')->assertStatus(409);
            config(['byl_mail_center.workspace_pilot'=>true]);
            // The actual independent settings-only fixture must continue to
            // reject workspace operations even when the ERP local UI flag is on.
            $this->getJson($workspace.'/folders/inbox')->assertStatus(409);
            $this->getJson($workspace.'/folders/inbox?before=1')->assertStatus(422);
            $this->postJson($workspace.'/folders/all_mail/search',['query'=>'43503','page'=>0,'limit'=>200,'sort'=>'desc'])->assertStatus(409);
            $this->postJson($workspace.'/folders/inbox/search',['query'=>'43503','page'=>0,'limit'=>201,'sort'=>'desc'])->assertStatus(422);
            $this->getJson($workspace.'/outbox')->assertStatus(409);
            $this->postJson($workspace.'/sync/inbox',[])->assertStatus(409);
            $this->postJson($workspace.'/outbox',['idempotency_key'=>'one','message'=>[
                'to'=>['recipient@example.test'],'subject'=>'Fixture','body'=>'Fixture only',
            ]])->assertStatus(409);

            $this->postJson('/account/mailboxes/'.$mid.'/settings',['password'=>'fixture-rotated','sync_days'=>90])->assertOk();
            $this->getJson('/account/mailboxes/data')->assertJsonPath('mailboxes.0.sync_days',90)->assertJsonPath('mailboxes.0.enabled',false);
            $this->actingAs($other)->getJson('/account/mailboxes/data')->assertJsonPath('mailboxes',[]);
            $this->postJson('/account/mailboxes/'.$mid.'/settings',['password'=>'fixture-other','sync_days'=>30])->assertForbidden();
            $this->actingAs($admin)->postJson('/account/mailboxes/provision',[
                'address'=>'shared@example.test','password'=>'fixture-shared','kind'=>'shared','sync_days'=>30,
            ])->assertOk();
            $shared=$this->getJson('/account/mailboxes/data')->assertJsonPath('admin',true)->assertJsonPath('mailboxes',[])->assertJsonPath('shared.0.address','shared@example.test')->json('shared.0.id');
            $url='/account/mailboxes/'.$shared.'/grants';
            $this->postJson($url,['employee_id'=>$staff->id,'read'=>true,'send'=>true,'manage'=>false])->assertOk();
            $this->actingAs($staff)->getJson('/account/mailboxes/data')->assertJsonCount(2,'mailboxes');
            $this->actingAs($admin)->postJson($url,['employee_id'=>$staff->id,'read'=>false,'send'=>false,'manage'=>false])->assertOk();
            $this->actingAs($staff)->getJson('/account/mailboxes/data')->assertJsonCount(1,'mailboxes');
            $this->postJson('/account/mailboxes/'.$mid.'/test')->assertStatus(409)->assertJsonPath('ok',false);
        } finally {
            $process->stop(1);
            File::deleteDirectory($fixtureRoot);
        }
        $this->assertFalse($process->isRunning());
    }
}
