<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Application\MailNativeDrafts;
use App\Modules\Identity\Application\MailNativeReadProjection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class MailNativeReplyAllTest extends TestCase
{
    use RefreshDatabase;

    public function test_generic_reply_all_stays_within_exact_verified_original_and_preserves_existing_draft(): void
    {
        $actor = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        $mb = str_repeat('a', 32);
        $source = str_repeat('b', 32);
        $native = $mb.'~'.$source.'~inbox';
        config(['byl_mail_center.pilot' => true, 'byl_mail_center.workspace_pilot' => true,
            'byl_mail_center.endpoint' => 'http://127.0.0.1:19876',
            'byl_mail_center.signing_key' => base64_encode(str_repeat('x', 32)),
            'mail-native.send_enabled' => true, 'mail-native.generic_send_enabled' => true,
            'support_triage.mailbox' => str_repeat('f', 32)]);
        $sourceAvailable = true;
        $sendAllowed = true;
        Http::preventStrayRequests();
        Http::fake(function ($r) use ($actor, $mb, $source, &$sourceAvailable, &$sendAllowed) {
            if (! $r->hasHeader('X-BYL-Actor', 'erp-'.$actor->id)) {
                return Http::response([], 403);
            }
            if (str_ends_with($r->url(), '/settings')) {
                return Http::response(['mailboxes' => [['id' => $mb, 'address' => 'personal@example.invalid', 'read' => true, 'send' => $sendAllowed, 'enabled' => true]]]);
            }
            if (str_ends_with($r->url(), '/outbox/operations')) {
                return Http::response(['operation_receipt' => true, 'version' => 1, 'items' => []]);
            }
            if (str_ends_with($r->url(), '/messages/'.$source) && $sourceAvailable) {
                return Http::response(['id' => $source, 'folder' => 'inbox', 'from' => 'relay@example.invalid', 'subject' => 'Synthetic',
                    'reply_target' => 'buyer@example.invalid', 'reply_target_error' => null,
                    'reply_all_addresses' => ['buyer@example.invalid', 'personal@example.invalid', 'CC@example.invalid', 'cc@example.invalid'], 'text' => 'Original']);
            }

            return Http::response([], 404);
        });
        $reader = app(MailNativeReadProjection::class);
        $drafts = app(MailNativeDrafts::class);
        $detail = $reader->detail($actor, $native)['email'];
        $this->assertSame('buyer@example.invalid', $detail['bylReplyTarget']);
        $this->assertSame(['buyer@example.invalid', 'cc@example.invalid'], $detail['bylReplyAll']);
        $account = $reader->accounts($actor)[0];
        $this->assertTrue($account['bylComposeCapabilities']['multipleRecipients']);

        $normal = ['accountId' => $mb, 'sourceNativeId' => $native, 'kind' => 'reply', 'to' => 'buyer@example.invalid',
            'subject' => 'Re: Synthetic', 'bodyText' => 'Original draft', 'cc' => '', 'bcc' => ''];
        $first = $drafts->save($actor, $normal)['draft'];
        $all = array_replace($normal, ['cc' => 'cc@example.invalid']);
        $duplicate = $drafts->save($actor, $all)['draft'];
        $this->assertSame($first['id'], $duplicate['id']);
        $this->assertSame('', $duplicate['cc']); // existing draft never overwritten by initial POST
        $this->assertSame('Original draft', $duplicate['bodyText']);
        $all['revision'] = $first['revision'];
        $updated = $drafts->save($actor, $all, $first['id'])['draft'];
        $this->assertSame('cc@example.invalid', $updated['cc']);
        $this->assertSame('', $updated['bcc']);
        $this->assertSame('Original draft', $updated['bodyText']);

        foreach ([
            ['cc' => 'forged@example.invalid'],
            ['cc' => 'personal@example.invalid'],
            ['to' => 'relay@example.invalid'],
            ['sourceNativeId' => $mb.'~'.str_repeat('d', 32).'~inbox'],
            ['sourceNativeId' => $mb.'~'.$source.'~sent'],
        ] as $forged) {
            try {
                $drafts->save($actor, array_replace($all, ['revision' => $updated['revision']], $forged), $updated['id']);
                $this->fail('forged reply-all scope accepted');
            } catch (ValidationException $e) {
                $this->assertSame(422, $e->status);
            } catch (HttpExceptionInterface $e) {
                $this->assertContains($e->getStatusCode(), [403, 404, 422, 503]);
            }
        }
        $sourceAvailable = false;
        try {
            $drafts->dispatch($actor, $updated['id'], $updated['revision']);
            $this->fail('expired source dispatched');
        } catch (HttpExceptionInterface $e) {
            $this->assertContains($e->getStatusCode(), [403, 404, 503]);
        }
        $sourceAvailable = true;
        $sendAllowed = false;
        try {
            $drafts->save($actor, $all);
            $this->fail('revoked sender created draft');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        Http::assertNotSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/outbox'));
    }
}
