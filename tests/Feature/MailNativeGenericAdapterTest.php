<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Application\MailNativeCanonicalSender;
use App\Modules\Identity\Application\MailNativeDrafts;
use App\Modules\Identity\Application\MailNativeReadProjection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class MailNativeGenericAdapterTest extends TestCase
{
    use RefreshDatabase;

    public function test_exact_existing_generic_grant_and_operation_receipt_without_widening_vita(): void
    {
        $actor = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        $other = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        $mb = str_repeat('a', 32);
        $support = str_repeat('b', 32);
        $job = str_repeat('c', 32);
        config(['byl_mail_center.pilot' => true, 'byl_mail_center.workspace_pilot' => true, 'byl_mail_center.endpoint' => 'http://127.0.0.1:19876',
            'byl_mail_center.signing_key' => base64_encode(str_repeat('x', 32)), 'byl_mail_center.inline_images_enabled' => true,
            'mail-native.send_enabled' => true, 'mail-native.generic_send_enabled' => false, 'support_triage.mailbox' => $support]);
        $marker = true;
        $grant = true;
        $jobs = [];
        $submits = 0;
        $lookups = 0;
        $acceptedAt = 1800000000;
        Http::preventStrayRequests();
        Http::fake(function ($r) use ($actor, $mb, $job, &$marker, &$grant, &$jobs, &$submits, &$lookups, &$acceptedAt) {
            if (! $r->hasHeader('X-BYL-Actor', 'erp-'.$actor->id)) {
                return str_ends_with($r->url(), '/settings') ? Http::response(['mailboxes' => []]) : Http::response([], 403);
            }
            if (str_ends_with($r->url(), '/settings')) {
                return Http::response(['mailboxes' => [['id' => $mb, 'address' => 'personal@example.invalid', 'read' => true, 'send' => $grant, 'enabled' => true]]]);
            }
            if (str_ends_with($r->url(), '/outbox/operations')) {
                return $marker ? Http::response(['operation_receipt' => true, 'version' => 1, 'items' => []]) : Http::response([], 404);
            }
            if ($r->method() === 'POST' && str_ends_with($r->url(), '/outbox')) {
                $submits++;
                $data = $r->data();
                $jobs[$data['idempotency_key']] = $data; // simulated response loss after enqueue; no network/SMTP
                throw new \RuntimeException('synthetic lost POST response');
            }
            if (preg_match('~/outbox/operations/([a-f0-9]{64})$~D', $r->url(), $match)) {
                $lookups++;

                return isset($jobs[$match[1]]) ? Http::response(['id' => $job, 'state' => 'accepted', 'accepted_at' => $acceptedAt]) : Http::response([], 404);
            }

            return Http::response([], 403);
        });
        $sender = app(MailNativeCanonicalSender::class);
        $reader = app(MailNativeReadProjection::class);
        $drafts = app(MailNativeDrafts::class);
        $this->assertFalse($sender->allowed($actor, $mb));
        config(['mail-native.generic_send_enabled' => true]);
        $marker = false;
        $this->assertFalse($sender->allowed($actor, $mb));
        $marker = true;
        $grant = false;
        $this->assertFalse($sender->allowed($actor, $mb));
        $grant = true;
        $this->assertTrue($sender->allowed($actor, $mb));
        $this->assertFalse($sender->allowed($actor, $support));
        $this->assertFalse($sender->allowed($other, $mb));
        $account = $reader->accounts($actor)[0];
        $this->assertSame('personal@example.invalid', $account['bylSenderAddress']);
        $this->assertTrue($account['bylComposeCapabilities']['attachments']);
        $this->assertFalse($account['access']['canWrite']);
        $cid = 'byl-'.str_repeat('d', 32).'@inline.local';
        $file = str_repeat('e', 32);
        $image = str_repeat('f', 32);
        $raw = "\x89PNG\r\n\x1a\n".'synthetic'; // MIME magic only; exact bytes, no real image or provider
        $payload = ['accountId' => $mb, 'kind' => 'compose', 'to' => 'buyer@example.invalid', 'cc' => 'cc@example.invalid', 'bcc' => 'bcc@example.invalid',
            'subject' => 'Synthetic generic attachments', 'bodyText' => 'Synthetic body', 'bodyHtml' => '<p>Test</p><img src="cid:'.$cid.'">',
            'attachments' => [['id' => $file, 'filename' => 'fixture.txt', 'contentBase64' => base64_encode('abc'), 'contentType' => 'text/plain', 'size' => 3],
                ['id' => $image, 'filename' => 'fixture.png', 'contentBase64' => base64_encode($raw), 'contentType' => 'image/png', 'size' => strlen($raw), 'cid' => $cid, 'inline' => true]]];
        $draft = $drafts->save($actor, $payload)['draft'];
        $id = $draft['id'];
        $this->assertSame([$file, $image], array_column($draft['attachments'], 'id'));
        $this->assertArrayNotHasKey('data', $draft['attachments'][1]);
        $this->assertStringNotContainsString(base64_encode($raw), DB::table('mail_native_drafts')->where('id', $id)->value('sealed'));
        $this->assertSame($raw, $drafts->inline($actor, $id, $image)->getContent());
        try {
            $drafts->inline($other, $id, $image);
            $this->fail('cross-actor draft attachment');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(404, $e->getStatusCode());
        }
        $patch = array_replace($payload, ['attachments' => [], 'draftAttachmentIds' => [$file, $image], 'revision' => 0]);
        $saved = $drafts->save($actor, $patch, $id)['draft'];
        $this->assertCount(2, $saved['attachments']);
        try {
            $drafts->save($actor, array_replace($payload, ['attachments' => [], 'draftAttachmentIds' => [$image]]));
            $this->fail('cross-draft attachment');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        $acceptedAt = null;
        $this->assertSame('uncertain', $drafts->dispatch($actor, $id, 1)['draft']['sendState']);
        $this->assertSame(1, $submits);
        $this->assertSame(1, $lookups);
        $submitted = reset($jobs)['message'];
        $this->assertSame(['buyer@example.invalid'], $submitted['to']);
        $this->assertSame(['cc@example.invalid'], $submitted['cc']);
        $this->assertSame(['bcc@example.invalid'], $submitted['bcc']);
        $this->assertSame('abc', base64_decode($submitted['attachments'][0]['data']));
        $this->assertSame($cid, $submitted['attachments'][1]['cid']);
        $this->assertSame($raw, base64_decode($submitted['attachments'][1]['data']));
        $acceptedAt = 1800000000;
        $this->assertSame('accepted', $drafts->recover($actor, $id)['draft']['sendState']);
        $this->assertSame(1, $submits);
        $this->assertSame(2, $lookups);
        $this->assertSame([], $drafts->read($actor, $id)['draft']['attachments']);
        $grant = false;
        try {
            $drafts->save($actor, $payload);
            $this->fail('revoked generic send');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame(1, $submits);
    }

    public function test_draft_profile_distinguishes_temporary_provider_failure_from_exact_denial(): void
    {
        $actor = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        $mb = str_repeat('a', 32);
        config(['byl_mail_center.pilot' => true, 'byl_mail_center.workspace_pilot' => true,
            'byl_mail_center.endpoint' => 'http://127.0.0.1:19876', 'byl_mail_center.signing_key' => base64_encode(str_repeat('x', 32)),
            'mail-native.send_enabled' => true, 'mail-native.generic_send_enabled' => true, 'support_triage.mailbox' => str_repeat('b', 32)]);
        $settings = 200;
        $receipt = 200;
        $grant = true;
        $validMarker = true;
        $calls = [];
        Http::preventStrayRequests();
        Http::fake(function ($r) use ($mb, &$settings, &$receipt, &$grant, &$validMarker, &$calls) {
            $calls[] = $r->method();
            if (str_ends_with($r->url(), '/settings')) {
                return Http::response(['mailboxes' => [['id' => $mb, 'address' => 'personal@example.invalid', 'read' => true, 'send' => $grant, 'enabled' => true]]], $settings);
            }
            if (str_ends_with($r->url(), '/outbox/operations')) {
                return Http::response(['operation_receipt' => $validMarker, 'version' => 1, 'items' => []], $receipt);
            }

            return Http::response([], 403);
        });
        $sender = app(MailNativeCanonicalSender::class);
        $unavailable = function () use ($sender, $actor, $mb): void {
            try {
                $sender->genericProfile($actor, $mb, true);
                $this->fail('temporary unavailable profile must not be described as permission denial');
            } catch (HttpExceptionInterface $e) {
                $this->assertSame(503, $e->getStatusCode());
            }
            $this->assertFalse($sender->allowed($actor, $mb));
        };
        $this->assertNotNull($sender->genericProfile($actor, $mb, true));
        $settings = 503;
        $unavailable();
        $settings = 403;
        $this->assertNull($sender->genericProfile($actor, $mb, true));
        $settings = 200;
        $grant = false;
        $this->assertNull($sender->genericProfile($actor, $mb, true));
        $grant = true;
        $receipt = 503;
        $unavailable();
        $receipt = 404;
        $unavailable();
        $receipt = 403;
        $this->assertNull($sender->genericProfile($actor, $mb, true));
        $receipt = 200;
        $validMarker = false;
        $unavailable();
        $validMarker = true;
        $this->assertNotNull($sender->genericProfile($actor, $mb, true));
        $drafts = app(MailNativeDrafts::class);
        $payload = ['accountId' => $mb, 'kind' => 'compose', 'to' => '', 'subject' => 'Synthetic draft', 'bodyText' => 'Only local draft'];
        $before = count($calls);
        $draft = $drafts->save($actor, $payload)['draft'];
        $this->assertCount($before + 3, $calls, 'One exact read directory + one settings/receipt profile, no duplicate profile');
        $before = count($calls);
        $updated = $drafts->save($actor, array_replace($payload, ['revision' => 0, 'bodyText' => 'Updated draft']), $draft['id'])['draft'];
        $this->assertSame(1, $updated['revision']);
        $this->assertCount($before + 3, $calls, 'Existing exact mailbox save does not repeat remote authority under row lock');
        $receipt = 503;
        try {
            $drafts->save($actor, $payload);
            $this->fail('unavailable receipt is not a permanent draft denial');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(503, $e->getStatusCode());
        }
        $this->assertSame(['GET'], array_values(array_unique($calls)));
    }
}
