<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Application\MailNativeCanonicalSender;
use App\Modules\Identity\Application\MailNativeDrafts;
use App\Modules\Identity\Application\MailNativeSession;
use App\Modules\Identity\Application\SupportTriageAccess;
use App\Modules\Identity\Experience\Controllers\MailNativeGatewayController;
use App\Modules\Identity\Infrastructure\Models\User as Actor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class MailNativeDraftTest extends TestCase
{
    use RefreshDatabase;

    public function test_actor_bound_encrypted_draft_and_one_canonical_submission_with_exact_recovery(): void
    {
        $vita = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        $other = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        $box = str_repeat('a', 32);
        $msg = str_repeat('b', 32);
        $source = $box.'~'.$msg.'~inbox';
        config(['session.driver' => 'database', 'session.domain' => null, 'mail-native.enabled' => true, 'mail-native.transport_verified' => true, 'mail-native.cache_store' => 'array',
            'mail-native.public_origin' => 'https://mail.beyourlover.com', 'mail-native.send_enabled' => true,
            'mail-native.bindings' => ['vita' => ['erp_user_id' => $vita->id, 'password_hash' => password_hash('password', PASSWORD_DEFAULT)], 'other' => ['erp_user_id' => $other->id, 'password_hash' => password_hash('password', PASSWORD_DEFAULT)]],
            'support_triage.enabled' => true, 'support_triage.mailbox' => $box, 'support_triage.vita_actor_id' => $vita->id,
            'byl_mail_center.pilot' => true, 'byl_mail_center.workspace_pilot' => true, 'byl_mail_center.support_workspace' => true,
            'byl_mail_center.endpoint' => 'http://127.0.0.1:19876', 'byl_mail_center.signing_key' => base64_encode(str_repeat('x', 32))]);
        Http::preventStrayRequests();
        Http::fake(function ($r) use ($box, $msg, $vita) {
            if (! $r->hasHeader('X-BYL-Actor', 'erp-'.$vita->id)) {
                return str_ends_with($r->url(), '/settings') ? Http::response(['mailboxes' => []]) : Http::response([], 403);
            }
            if (str_ends_with($r->url(), '/settings')) {
                return Http::response(['mailboxes' => [['id' => $box, 'address' => 'support@beyourlover.com', 'enabled' => true, 'read' => true]]]);
            }
            if (str_ends_with($r->url(), '/messages/'.$msg)) {
                return Http::response(['id' => $msg, 'subject' => 'Shipping #58241', 'from' => 'relay@example.invalid', 'reply_target' => 'buyer@example.invalid', 'reply_target_error' => null, 'text' => 'Synthetic', 'html_not_rendered' => false, 'body_html' => '<table><tr><td><img src="data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j0u0AAAAASUVORK5CYII="></td></tr></table>']);
            }

            return Http::response([], 403);
        });
        // Synthetic canonical transport only: no provider URL, credentials, SMTP, or live delivery.
        $fake = new class extends MailNativeCanonicalSender
        {
            public array $submits = [];

            public array $recoveries = [];

            public string $mode = 'uncertain';

            public bool $sourceQuoteEnabled = false;

            public function sourceQuoteImages(Actor $actor, string $mailbox): bool
            {
                return $this->sourceQuoteEnabled && $this->allowed($actor, $mailbox);
            }

            public function __construct() {}

            public function allowed(Actor $actor, string $mailbox): bool
            {
                return config('mail-native.send_enabled') === true && SupportTriageAccess::allows($actor) && SupportTriageAccess::mailbox() === $mailbox;
            }

            public function signature(Actor $actor, string $mailbox): array
            {
                return ['html' => '<div>Fixture signature<img src="https://www.beyourlover.com/wp-content/uploads/2025/08/email-icon01.png"><img src="https://tracker.example.invalid/pixel"><script>bad()</script></div>', 'text' => 'Fixture signature'];
            }

            public function submit(Actor $actor, string $mailbox, array $data): array
            {
                $this->submits[] = $data;
                throw new \RuntimeException('Simulated response loss after acceptance');
            }

            public function recover(Actor $actor, string $mailbox, array $data): array
            {
                $this->recoveries[] = $data;

                return ['status' => 200, 'data' => ['state' => $this->mode, 'id' => str_repeat('c', 32), 'accepted_at' => 1766400000]];
            }
        };
        app()->instance(MailNativeCanonicalSender::class, $fake);
        $session = app(MailNativeSession::class);
        $tokens = ['vita' => $session->login('vita', 'password'), 'other' => $session->login('other', 'password')];
        $g = app(MailNativeGatewayController::class);
        $call = function ($uri, $method = 'GET', $body = [], $user = 'vita') use ($g, $tokens) {
            $request = Request::create('https://mail.beyourlover.com/internal/mail-native/gateway', $method, $body, [MailNativeSession::COOKIE => $tokens[$user]], [], ['ANDY_MAIL_ORIGINAL_URI' => $uri, 'HTTP_ORIGIN' => 'https://mail.beyourlover.com']);
            $res = $g->gateway($request);

            return [$res->getStatusCode(), json_decode($res->getContent(), true)];
        };
        $input = ['accountId' => $box, 'sourceNativeId' => $source, 'to' => 'buyer@example.invalid', 'subject' => 'Re: Shipping #58241', 'bodyText' => 'Synthetic draft private text', 'includeSignature' => true];
        $this->assertSame(422, $call('/api/drafts', 'POST', array_replace($input, ['to' => 'relay@example.invalid']))[0]);
        $this->assertSame(422, $call('/api/drafts', 'POST', $input + ['attachments' => [['filename' => 'unsafe.sh']]])[0]);
        // Actual Vita provider cannot send arbitrary quoted raster yet. Preserve
        // the draft and reject BEFORE durable intent, with no SMTP submission.
        [$blockedStatus,$blocked] = $call('/api/drafts', 'POST', $input + ['quoteHtml' => '<p>Original</p><img src="data:image/png;base64,iVBORw0KGgo=">']);
        $this->assertSame(200, $blockedStatus);
        $blockedId = $blocked['draft']['id'];
        $this->assertSame(422, $call('/api/drafts/'.$blockedId.'/send', 'POST', ['revision' => 0])[0]);
        $this->assertSame('draft', DB::table('mail_native_drafts')->where('id', $blockedId)->value('state'));
        $this->assertNull(DB::table('mail_native_drafts')->where('id', $blockedId)->value('operation_key'));
        $this->assertSame([], $fake->submits);
        $this->assertSame(200, $call('/api/drafts/'.$blockedId, 'DELETE', ['revision' => 0])[0]);
        [$status,$res] = $call('/api/drafts', 'POST', $input);
        $this->assertSame(200, $status);
        $draft = $res['draft'];
        $id = $draft['id'];
        $this->assertStringNotContainsString('Synthetic draft private text', DB::table('mail_native_drafts')->where('id', $id)->value('sealed'));
        $this->assertSame('Synthetic draft private text', $call('/api/drafts/'.$id)[1]['draft']['bodyText']);
        $this->assertSame(404, $call('/api/drafts/'.$id, 'GET', [], 'other')[0]);
        $this->assertSame([], $call('/api/drafts', 'GET', [], 'other')[1]['drafts']);
        $this->assertSame(409, $call('/api/drafts/'.$id, 'PATCH', $input + ['revision' => 999])[0]);
        $this->assertSame(200, $call('/api/drafts/'.$id, 'PATCH', array_replace($input, ['revision' => 0, 'bodyText' => 'Saved final reply']))[0]);
        [$status,$res] = $call('/api/drafts/'.$id.'/send', 'POST', ['revision' => 1]);
        $this->assertSame(200, $status);
        $this->assertSame('uncertain', $res['draft']['sendState']);
        $this->assertCount(1, $fake->submits);
        $this->assertSame($msg, $fake->submits[0]['reply_to']);
        $this->assertSame(['buyer@example.invalid'], $fake->submits[0]['message']['to']);
        $this->assertStringContainsString('data-byl-signature="v1"', $fake->submits[0]['message']['body_html']);
        $this->assertStringContainsString('email-icon01.png', $fake->submits[0]['message']['body_html']);
        $this->assertStringNotContainsString('tracker.example.invalid', $fake->submits[0]['message']['body_html']);
        $this->assertStringNotContainsString('<script>', $fake->submits[0]['message']['body_html']);
        $key = $fake->submits[0]['idempotency_key'];
        $this->assertSame($key, $fake->recoveries[0]['idempotency_key']);
        $this->assertSame('uncertain', $call('/api/drafts/'.$id.'/send', 'POST', ['revision' => 1])[1]['draft']['sendState']);
        $this->assertSame(409, $call('/api/drafts/'.$id, 'DELETE', ['revision' => 2])[0]);
        // Different application service object (process restart equivalent) retains original DB operation.
        app()->forgetInstance(MailNativeDrafts::class);
        $fake->mode = 'accepted';
        $this->assertSame('accepted', $call('/api/drafts/'.$id.'/recover', 'POST')[1]['draft']['sendState']);
        $this->assertCount(1, $fake->submits);
        $this->assertSame($key, $fake->recoveries[1]['idempotency_key']);
        $this->assertSame('', $call('/api/drafts/'.$id)[1]['draft']['bodyText']);
        $this->assertSame('accepted', $call('/api/drafts/'.$id.'/send', 'POST', ['revision' => 1])[1]['draft']['sendState']);
        $this->assertCount(1, $fake->submits);
        $this->assertSame('accepted', $call('/api/drafts', 'POST', $input)[1]['draft']['sendState']);
        $this->assertSame(422, $call('/api/drafts/'.$id.'/new', 'POST', ['revision' => 2, 'confirmed' => false])[0]);
        $new = $call('/api/drafts/'.$id.'/new', 'POST', ['revision' => 2, 'confirmed' => true]);
        $this->assertSame(200, $new[0]);
        $this->assertNotSame($id, $new[1]['draft']['id']);
        $this->assertSame('draft', $new[1]['draft']['sendState']);
        $this->assertCount(1, $fake->submits);
        // Forward is an independent, explicitly recipient-confirmed operation.
        $forward = array_replace($input, ['kind' => 'forward', 'to' => 'other@example.invalid', 'subject' => 'Fwd: Shipping', 'bodyText' => '', 'bodyHtml' => '',
            'quoteText' => 'Original table', 'quoteHtml' => '<table><tr><td>Original table</td></tr></table>', 'includeSignature' => false]);
        $result = $call('/api/drafts', 'POST', $forward);
        $this->assertSame(200, $result[0]);
        $f = $result[1]['draft'];
        $this->assertNotSame($new[1]['draft']['id'], $f['id']);
        $this->assertSame('forward', $f['kind']);
        $this->assertSame($forward['quoteHtml'], $call('/api/drafts/'.$f['id'])[1]['draft']['quoteHtml']);
        $this->assertSame(409, $call('/api/drafts/'.$f['id'], 'PATCH', array_replace($forward, ['kind' => 'reply', 'to' => 'buyer@example.invalid', 'revision' => 0]))[0]);
        $this->assertSame(422, $call('/api/drafts', 'POST', array_replace($forward, ['cc' => 'third@example.invalid']))[0]);
        $this->assertSame('accepted', $call('/api/drafts/'.$f['id'].'/send', 'POST', ['revision' => 0])[1]['draft']['sendState']);
        $this->assertCount(2, $fake->submits);
        $this->assertSame($msg, $fake->submits[1]['forward_source']);
        $this->assertArrayNotHasKey('reply_to', $fake->submits[1]);
        $this->assertSame(['other@example.invalid'], $fake->submits[1]['message']['to']);
        $this->assertStringContainsString('<table>', $fake->submits[1]['message']['body_html']);
        $this->assertSame('forward', end($fake->recoveries)['kind']);
        $this->assertSame('accepted', $call('/api/drafts/'.$f['id'].'/send', 'POST', ['revision' => 0])[1]['draft']['sendState']);
        $this->assertCount(2, $fake->submits);
        // Stable compose token fences response-loss replay; never overwrite a concurrent editor.
        $compose = ['accountId' => $box, 'kind' => 'compose', 'composeToken' => str_repeat('d', 32), 'to' => 'buyer@example.invalid', 'subject' => 'Token fixture', 'bodyText' => 'First snapshot'];
        $first = $call('/api/drafts', 'POST', $compose);
        $this->assertSame(200, $first[0]);
        $replayed = $call('/api/drafts', 'POST', array_replace($compose, ['bodyText' => 'New unsaved input']));
        $this->assertSame($first[1]['draft']['id'], $replayed[1]['draft']['id']);
        $this->assertSame('First snapshot', $replayed[1]['draft']['bodyText']);
        $this->assertSame(0, $replayed[1]['draft']['revision']);
        $tokenPath = '/api/drafts/compose-token/'.$box.'/'.$compose['composeToken'];
        $this->assertSame($first[1]['draft']['id'], $call($tokenPath)[1]['draft']['id']);
        $this->assertSame(403, $call($tokenPath, 'GET', [], 'other')[0]);
        $this->assertSame(404, $call('/api/drafts/compose-token/'.$box.'/'.str_repeat('0', 32))[0]);
        $this->assertSame(1, DB::table('mail_native_drafts')->where('id', $first[1]['draft']['id'])->count());
        $this->assertSame(403, $call('/api/drafts', 'POST', $compose, 'other')[0]);
        $this->assertSame(422, $call('/api/drafts', 'POST', array_replace($compose, ['composeToken' => 'invalid']))[0]);
        $this->assertSame(422, $call('/api/drafts/'.$first[1]['draft']['id'], 'PATCH', $compose + ['revision' => 0])[0]);
        $this->assertSame(200, $call('/api/drafts/'.$first[1]['draft']['id'], 'PATCH', array_replace(array_diff_key($compose, ['composeToken' => true]), ['revision' => 0, 'bodyText' => 'New unsaved input']))[0]);
        $second = $call('/api/drafts', 'POST', array_replace($compose, ['composeToken' => str_repeat('e', 32)]));
        $this->assertNotSame($first[1]['draft']['id'], $second[1]['draft']['id']);
        $this->assertCount(2, $fake->submits);
        // Shared contacts are a single canonical revision, not Koi-local contacts.
        $contacts = $call('/api/byl-contacts');
        $this->assertSame(200, $contacts[0]);
        $this->assertTrue($contacts[1]['canEdit']);
        $rev = $contacts[1]['revision'];
        $saved = $call('/api/byl-contacts', 'PUT', ['contacts' => [['name' => 'Synthetic shared', 'email' => 'shared@example.invalid']], 'revision' => $rev]);
        $this->assertSame(200, $saved[0]);
        $this->assertSame('shared@example.invalid', $call('/api/contacts')[1]['contacts'][0]['email']);
        $this->assertSame(409, $call('/api/byl-contacts', 'PUT', ['contacts' => [], 'revision' => $rev])[0]);
        $this->assertSame(403, $call('/api/byl-contacts', 'PUT', ['contacts' => [], 'revision' => $saved[1]['revision']], 'other')[0]);
        // Signed capability is independently gated. Source-bound image marker
        // derives only from the freshly verified exact original, never upload.
        $fake->sourceQuoteEnabled = true;
        $qInput = array_replace($input, ['includeSignature' => false, 'bodyText' => 'Bound quote', 'quoteText' => 'Original',
            'quoteHtml' => '<table><tr><td><img src="data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j0u0AAAAASUVORK5CYII="></td></tr></table>']);
        $qId = $new[1]['draft']['id'];
        $wrong = array_replace($qInput, ['quoteHtml' => '<img src="data:image/png;base64,iVBORw0KGgo=">']);
        $this->assertSame(200, $call('/api/drafts/'.$qId, 'PATCH', $wrong + ['revision' => 0])[0]);
        $this->assertSame(422, $call('/api/drafts/'.$qId.'/send', 'POST', ['revision' => 1])[0]);
        $this->assertNull(DB::table('mail_native_drafts')->where('id', $qId)->value('operation_key'));
        $this->assertCount(2, $fake->submits);
        $this->assertSame(200, $call('/api/drafts/'.$qId, 'PATCH', $qInput + ['revision' => 1])[0]);
        $this->assertSame('accepted', $call('/api/drafts/'.$qId.'/send', 'POST', ['revision' => 2])[1]['draft']['sendState']);
        $this->assertCount(3, $fake->submits);
        $bound = $fake->submits[2];
        $this->assertSame($msg, $bound['quote_source']);
        $this->assertSame($msg, $bound['reply_to']);
        $this->assertStringContainsString('cid:byl-quote-', $bound['message']['body_html']);
        $this->assertStringNotContainsString('data:image', $bound['message']['body_html']);
        $this->assertArrayNotHasKey('attachments', $bound['message']);
        $this->assertStringContainsString('<table>', $bound['message']['body_html']);
        config(['mail-native.send_enabled' => false]);
        $this->assertSame(403, $call('/api/drafts', 'GET')[0]);
        $this->assertSame(403, $call('/api/send', 'POST', [])[0]);
    }
}
