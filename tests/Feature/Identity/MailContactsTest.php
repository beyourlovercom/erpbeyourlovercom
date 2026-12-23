<?php

namespace Tests\Feature\Identity;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

final class MailContactsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key'=>'base64:'.base64_encode(str_repeat('c',32)),
            'byl_mail_center.pilot'=>true,
            'byl_mail_center.workspace_pilot'=>true,
        ]);
    }

    public function test_contacts_are_shared_encrypted_and_versioned_across_users(): void
    {
        $a = User::factory()->create(['is_active'=>true]);
        $b = User::factory()->create(['is_active'=>true]);
        $url='/mail/contacts';
        $rev=$this->actingAs($a)->getJson($url)->assertOk()->assertJsonCount(0,'contacts')->json('revision');
        $this->actingAs($b)->getJson($url)->assertOk()->assertJsonPath('revision',$rev);
        $one=[['name'=>'Factory','email'=>'factory@example.test']];
        $saved=$this->actingAs($a)->putJson($url,['contacts'=>$one,'revision'=>$rev])->assertOk()->assertJsonPath('contacts.0.email','factory@example.test')->json('revision');
        $this->assertNotSame($rev,$saved);
        $sealed=DB::table('mail_shared_contacts')->where('id',1)->value('sealed');
        $this->assertStringNotContainsString('factory@example.test',(string)$sealed);
        $this->assertSame($one,json_decode(Crypt::decryptString($sealed),true));
        $this->actingAs($b)->getJson($url)->assertOk()->assertJsonPath('contacts.0.email','factory@example.test')->assertJsonPath('revision',$saved)->assertHeader('Cache-Control','no-store, private');
        $this->putJson($url,['contacts'=>[],'revision'=>$rev])->assertConflict();
        $edited=[['name'=>'Updated factory','email'=>'new-factory@example.test']];
        $next=$this->putJson($url,['contacts'=>$edited,'revision'=>$saved])->assertOk()->assertJsonPath('contacts.0.name','Updated factory')->json('revision');
        $this->actingAs($a)->getJson($url)->assertOk()->assertJsonPath('contacts.0.name','Updated factory');
        $this->putJson($url,['contacts'=>[],'revision'=>$saved])->assertConflict();
        $this->putJson($url,['contacts'=>[],'revision'=>$next])->assertOk()->assertJsonCount(0,'contacts');
        $this->actingAs($b)->getJson($url)->assertOk()->assertJsonCount(0,'contacts');
        $this->getJson('/ui/preferences/mail.contacts.v1')->assertForbidden();
        $this->putJson('/ui/preferences/mail.contacts.v1',['value'=>['sealed'=>'forged']])->assertForbidden();
    }

    public function test_existing_contacts_are_imported_deduplicated_and_legacy_rows_preserved(): void
    {
        $a=User::factory()->create(['is_active'=>true]);
        $b=User::factory()->create(['is_active'=>true]);
        $rows=[
            [$a,[['name'=>'Factory','email'=>'factory@example.test']]],
            [$b,[['name'=>'Duplicate','email'=>'FACTORY@example.test'],['name'=>'Logistics','email'=>'logistics@example.test']]],
        ];
        foreach ($rows as [$user,$contacts]) {
            DB::table('user_ui_preferences')->insert(['user_id'=>$user->id,'namespace'=>'mail.contacts.v1',
                'value'=>json_encode(['sealed'=>Crypt::encryptString(json_encode($contacts))]),'created_at'=>now(),'updated_at'=>now()]);
        }
        $migration=require database_path('migrations/2026_12_23_023000_create_mail_shared_contacts.php');
        $migration->down();
        $migration->up();
        $this->actingAs($a)->getJson('/mail/contacts')->assertOk()->assertJsonCount(2,'contacts')
            ->assertJsonPath('contacts.0.name','Factory')->assertJsonPath('contacts.1.name','Logistics');
        $this->actingAs($b)->getJson('/mail/contacts')->assertOk()->assertJsonCount(2,'contacts');
        $this->assertSame(2,DB::table('user_ui_preferences')->where('namespace','mail.contacts.v1')->count());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Preserve populated shared contacts');
        $migration->down();
    }

    public function test_mail_access_and_contact_validation(): void
    {
        $this->getJson('/mail/contacts')->assertUnauthorized();
        $u=User::factory()->create(['is_active'=>true]);
        $this->actingAs($u);
        $rev=$this->getJson('/mail/contacts')->assertOk()->json('revision');
        $this->putJson('/mail/contacts',['contacts'=>[['name'=>'bad','email'=>'not-email']],'revision'=>$rev])->assertUnprocessable();
        $this->putJson('/mail/contacts',['contacts'=>[['name'=>'x','email'=>'a@example.test'],['name'=>'y','email'=>'A@example.test']],'revision'=>$rev])->assertUnprocessable();
        $this->putJson('/mail/contacts',['contacts'=>array_fill(0,201,['name'=>'','email'=>'a@example.test']),'revision'=>$rev])->assertUnprocessable();
        config(['byl_mail_center.workspace_pilot'=>false]);
        $this->getJson('/mail/contacts')->assertForbidden();
        $this->putJson('/mail/contacts',['contacts'=>[],'revision'=>$rev])->assertForbidden();
        config(['byl_mail_center.workspace_pilot'=>true]);
        $external=User::factory()->create(['is_active'=>true]);
        $role=Role::firstOrCreate(['key'=>'dealer_external'],['label'=>'Dealer']);
        $external->roles()->attach($role);
        $this->actingAs($external)->getJson('/mail/contacts')->assertForbidden();
        $this->putJson('/mail/contacts',['contacts'=>[],'revision'=>$rev])->assertForbidden();
        $inactive=User::factory()->create(['is_active'=>false]);
        $this->actingAs($inactive)->getJson('/mail/contacts')->assertRedirect();
    }
}
