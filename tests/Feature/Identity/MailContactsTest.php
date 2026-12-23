<?php

namespace Tests\Feature\Identity;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    public function test_contacts_are_private_encrypted_and_versioned(): void
    {
        $a = User::factory()->create(['is_active'=>true]);
        $b = User::factory()->create(['is_active'=>true]);
        $url='/mail/contacts';
        $rev=$this->actingAs($a)->getJson($url)->assertOk()->assertJsonCount(0,'contacts')->json('revision');
        $one=[['name'=>'Factory','email'=>'factory@example.test']];
        $saved=$this->putJson($url,['contacts'=>$one,'revision'=>$rev])->assertOk()->assertJsonPath('contacts.0.email','factory@example.test')->json('revision');
        $this->assertNotSame($rev,$saved);
        $sealed=DB::table('user_ui_preferences')->where('user_id',$a->id)->where('namespace','mail.contacts.v1')->value('value');
        $this->assertStringNotContainsString('factory@example.test',(string)$sealed);
        $this->actingAs($b)->getJson($url)->assertOk()->assertJsonCount(0,'contacts');
        $this->actingAs($b)->putJson($url,['contacts'=>$one,'revision'=>$saved])->assertConflict();
        $this->actingAs($a)->putJson($url,['contacts'=>[],'revision'=>$rev])->assertConflict();
        $this->getJson($url)->assertOk()->assertJsonPath('contacts.0.name','Factory');
        $edited=[['name'=>'Updated factory','email'=>'new-factory@example.test']];
        $next=$this->putJson($url,['contacts'=>$edited,'revision'=>$saved])->assertOk()->assertJsonPath('contacts.0.name','Updated factory')->json('revision');
        $this->putJson($url,['contacts'=>[],'revision'=>$next])->assertOk()->assertJsonCount(0,'contacts');
        $this->getJson('/ui/preferences/mail.contacts.v1')->assertForbidden();
        $this->putJson('/ui/preferences/mail.contacts.v1',['value'=>['sealed'=>'forged']])->assertForbidden();
    }

    public function test_mail_access_and_contact_validation(): void
    {
        $this->getJson('/mail/contacts')->assertUnauthorized();
        $u=User::factory()->create(['is_active'=>true]);
        $this->actingAs($u);
        $rev=$this->getJson('/mail/contacts')->assertOk()->json('revision');
        $this->putJson('/mail/contacts',['contacts'=>[['name'=>'bad','email'=>'not-email']],'revision'=>$rev])->assertUnprocessable();
        $this->putJson('/mail/contacts',['contacts'=>[['name'=>'x','email'=>'a@example.test'],['name'=>'y','email'=>'A@example.test']],'revision'=>$rev])->assertUnprocessable();
        $this->putJson('/mail/contacts',['contacts'=>array_fill(0,51,['name'=>'','email'=>'a@example.test']),'revision'=>$rev])->assertUnprocessable();
        config(['byl_mail_center.workspace_pilot'=>false]);
        $this->getJson('/mail/contacts')->assertForbidden();
        $this->putJson('/mail/contacts',['contacts'=>[],'revision'=>$rev])->assertForbidden();
        config(['byl_mail_center.workspace_pilot'=>true]);
        $external=User::factory()->create(['is_active'=>true]);
        $role=Role::firstOrCreate(['key'=>'dealer_external'],['label'=>'Dealer']);
        $external->roles()->attach($role);
        $this->actingAs($external)->getJson('/mail/contacts')->assertForbidden();
    }
}
