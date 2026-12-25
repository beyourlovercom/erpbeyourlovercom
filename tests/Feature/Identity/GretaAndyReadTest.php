<?php
namespace Tests\Feature\Identity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;
final class GretaAndyReadTest extends TestCase
{
    use RefreshDatabase;
    public function test_exact_identity_only_and_default_off(): void
    {
        $this->withoutVite();
        Http::preventStrayRequests();
        $greta=User::factory()->create(['email'=>'greta@beyourlover.com','is_active'=>true]);
        $other=User::factory()->create(['is_active'=>true]);
        config(['byl_mail_center.greta_alias_enabled'=>true,
            'byl_mail_center.greta_alias_user_id'=>(string)$greta->id,
            'byl_mail_center.production_address'=>'andy@beyourlover.com']);
        $this->actingAs($greta)->get('/exmail/greta/andy-read')->assertNotFound();
        config(['greta_andy_read.enabled'=>true]);
        $this->actingAs($other)->get('/exmail/greta/andy-read')->assertNotFound();
        $this->get('/exmail/greta/andy-read/inbox')->assertNotFound();
        $this->actingAs($greta)->get('/mail')->assertRedirect('/exmail/greta/andy-read');
        $this->get('/exmail/greta/andy-read')->assertOk()->assertHeaderContains('Cache-Control','no-store')
            ->assertInertia(fn(Assert $p)=>$p->component('Identity/Account/GretaAndyReadWorkspace'));
        $this->post('/exmail/greta/andy-read/inbox')->assertStatus(405);
        $this->get('/exmail/greta/andy-read/outbox')->assertNotFound();
        config(['byl_mail_center.greta_alias_user_id'=>(string)$other->id]);
        $this->get('/exmail/greta/andy-read')->assertNotFound();
        $this->actingAs($other)->get('/exmail/greta/andy-read')->assertNotFound();
    }
}
