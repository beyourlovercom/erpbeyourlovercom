<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\User;
use App\Modules\Identity\Application\MailNativeCanonicalSender;
use App\Modules\Identity\Application\MailNativeReadProjection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class MailNativeAccountProjectionLatencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_single_directory_projection_and_exact_read_avoid_duplicate_remote_acl_round_trips(): void
    {
        $actor = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        $other = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        $actor->customPermissions()->attach(Permission::firstOrCreate(['key' => 'system.permissions.manage'], ['label' => 'Manage']));
        $personal = str_repeat('a', 32);
        $support = str_repeat('b', 32);
        $message = str_repeat('c', 32);
        config(['byl_mail_center.pilot' => true, 'byl_mail_center.workspace_pilot' => true,
            'byl_mail_center.endpoint' => 'http://127.0.0.1:19876', 'byl_mail_center.signing_key' => base64_encode(str_repeat('x', 32)),
            'byl_mail_center.support_workspace' => true, 'byl_mail_center.support_read.admin_actor' => 'erp-'.$actor->id,
            'support_triage.enabled' => true, 'support_triage.mailbox' => $support, 'support_triage.vita_actor_id' => $other->id,
            'mail-native.send_enabled' => true, 'mail-native.generic_send_enabled' => true,
            'mail-native.greta_alias_send_enabled' => false]);
        $settings = 0;
        $marker = 0;
        $detail = 0;
        $grant = true;
        $failSecond = false;
        Http::preventStrayRequests();
        Http::fake(function ($req) use ($actor, $personal, $support, $message, &$settings, &$marker, &$detail, &$grant, &$failSecond) {
            if (! $req->hasHeader('X-BYL-Actor', 'erp-'.$actor->id)) {
                return Http::response([], 403);
            }
            if (str_ends_with($req->url(), '/settings')) {
                $settings++;
                if ($failSecond && $settings === 2) {
                    return Http::response([], 503);
                }

                return Http::response(['mailboxes' => [
                    ['id' => $personal, 'address' => 'personal@example.invalid', 'read' => $grant, 'send' => $grant, 'enabled' => true],
                    ['id' => $support, 'address' => 'support@beyourlover.com', 'read' => true, 'send' => false, 'enabled' => true],
                ]]);
            }
            if (str_ends_with($req->url(), '/outbox/operations')) {
                $marker++;

                return $grant ? Http::response(['operation_receipt' => true, 'version' => 1, 'items' => []]) : Http::response([], 403);
            }
            if (str_ends_with($req->url(), '/messages/'.$message)) {
                $detail++;

                return $grant ? Http::response(['id' => $message, 'subject' => 'Synthetic message', 'from' => 'buyer@example.invalid', 'text' => 'Synthetic']) : Http::response([], 403);
            }

            return Http::response([], 403);
        });
        $reader = app(MailNativeReadProjection::class);
        $reader->beginRequest();
        $accounts = $reader->accounts($actor);
        $this->assertCount(2, $accounts);
        $this->assertTrue($accounts[0]['access']['canSend']);
        $this->assertFalse($accounts[1]['access']['canSend']);
        $this->assertSame(2, $settings);
        $this->assertSame(1, $marker); // old path performed 4 sender-profile calls rather than this one
        $this->assertSame($accounts, $reader->accounts($actor));
        $this->assertSame(2, $settings);
        $this->assertSame(1, $marker);
        $reader->endRequest();

        $settings = $marker = $detail = 0;
        $reader->beginRequest();
        $id = $personal.'~'.$message.'~inbox';
        $this->assertSame($id, $reader->detail($actor, $id)['email']['id']);
        $this->assertSame($id, $reader->detail($actor, $id)['email']['id']);
        $this->assertSame(1, $settings); // exact mailbox only, request-scoped reuse
        $this->assertSame(0, $marker); // reading does not calculate compose affordances
        $this->assertSame(2, $detail); // original ACL still checked per exact detail
        $grant = false;
        // Actual sender still performs fresh signed grant validation, even within
        // a request that projected accounts when the grant was active.
        $this->assertFalse(app(MailNativeCanonicalSender::class)->allowed($actor, $personal));
        $this->assertSame(2, $settings);
        $reader->endRequest();
        $reader->beginRequest();
        try {
            $reader->detail($actor, $id);
            $this->fail('revoked read');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(403, $e->getStatusCode());
        } finally {
            $reader->endRequest();
        }
        $this->assertSame(2, $detail); // no original read after revoked directory
        $grant = true;
        $settings = $marker = 0;
        $failSecond = true;
        try {
            $reader->accounts($actor);
            $this->fail('partial directory must not appear as complete');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(503, $e->getStatusCode());
        }
        $this->assertSame(0, $marker);
    }
}
