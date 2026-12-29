<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Application\MailNativeCanonicalSender;
use App\Modules\Identity\Application\MailNativeDrafts;
use App\Modules\Identity\Application\MailNativeReadProjection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class MailNativeReplyActionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_canonical_target_self_and_ambiguous_originals_stay_separate_from_forward_and_new_compose(): void
    {
        $actor = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        $mb = str_repeat('a', 32);
        $buyer = str_repeat('b', 32);
        $self = str_repeat('c', 32);
        $sender = str_repeat('d', 32);
        $unknown = str_repeat('e', 32);
        config(['byl_mail_center.pilot' => true, 'byl_mail_center.workspace_pilot' => true,
            'byl_mail_center.support_workspace' => true,
            'byl_mail_center.endpoint' => 'http://127.0.0.1:19876', 'byl_mail_center.signing_key' => base64_encode(str_repeat('x', 32)),
            'support_triage.enabled' => true, 'support_triage.mailbox' => $mb, 'support_triage.vita_actor_id' => $actor->id]);
        $targets = [$buyer => 'buyer@example.invalid', $self => 'SUPPORT@beyourlover.com', $sender => 'vita@beyourlover.com', $unknown => null];
        Http::preventStrayRequests();
        Http::fake(function ($r) use ($actor, $mb, $targets) {
            if (! $r->hasHeader('X-BYL-Actor', 'erp-'.$actor->id)) {
                return Http::response([], 403);
            }
            if (str_ends_with($r->url(), '/settings')) {
                return Http::response(['mailboxes' => [['id' => $mb, 'address' => 'support@beyourlover.com', 'read' => true, 'send' => false, 'enabled' => true]]]);
            }
            foreach ($targets as $id => $target) {
                if (str_ends_with($r->url(), '/messages/'.$id)) {
                    return Http::response(['id' => $id, 'folder' => 'inbox', 'from' => 'relay@example.invalid', 'subject' => 'Synthetic order #43875',
                        'text' => 'Original', 'body_html' => '<table><tr><td>Original</td></tr></table>', 'html_not_rendered' => false,
                        'reply_target' => $target, 'reply_target_error' => $target === null ? 'reply_target_ambiguous' : null, 'sort_at' => 1]);
                }
            }

            return Http::response([], 403);
        });
        $reader = app(MailNativeReadProjection::class);
        $native = fn ($id) => $mb.'~'.$id.'~inbox';
        $this->assertSame('buyer@example.invalid', $reader->detail($actor, $native($buyer))['email']['bylReplyTarget']);
        foreach ([$self, $sender, $unknown] as $id) {
            $detail = $reader->detail($actor, $native($id))['email'];
            $this->assertNull($detail['bylReplyTarget']);
            $this->assertSame($id === $unknown ? 'reply_target_unverified' : 'reply_target_self', $detail['bylReplyError']);
            $this->assertSame('<table><tr><td>Original</td></tr></table>', $detail['bodyHtml']);
        }
        // Isolate draft rules from the live Vita sender availability check. No dispatch.
        $mock = $this->mock(MailNativeCanonicalSender::class);
        $mock->shouldReceive('allowed')->withArgs(fn ($a, $m) => $a->id === $actor->id && $m === $mb)->andReturnTrue();
        $mock->shouldReceive('genericProfile')->andReturnNull();
        $drafts = app(MailNativeDrafts::class);
        $base = ['accountId' => $mb, 'subject' => 'Re: Synthetic', 'bodyText' => 'Synthetic body', 'bodyHtml' => '', 'to' => 'buyer@example.invalid'];
        $reply = $drafts->save($actor, $base + ['kind' => 'reply', 'sourceNativeId' => $native($buyer)])['draft'];
        $this->assertSame($native($buyer), $reply['sourceNativeId']);
        foreach ([$self, $sender, $unknown] as $id) {
            try {
                $drafts->save($actor, $base + ['kind' => 'reply', 'sourceNativeId' => $native($id)]);
                $this->fail('Unsafe original reply accepted');
            } catch (HttpExceptionInterface $e) {
                $this->assertSame(422, $e->getStatusCode());
            }
        }
        $forward = $drafts->save($actor, array_replace($base, ['to' => '', 'kind' => 'forward', 'sourceNativeId' => $native($self), 'quoteHtml' => '<table><tr><td>Original</td></tr></table>']))['draft'];
        $this->assertSame('forward', $forward['kind']);
        $this->assertSame('', $forward['to']);
        $this->assertSame($native($self), $forward['sourceNativeId']);
        $this->assertStringContainsString('<table>', $forward['quoteHtml']);
        $manual = $drafts->save($actor, array_replace($base, ['to' => '', 'kind' => 'compose']))['draft'];
        $this->assertSame('compose', $manual['kind']);
        $this->assertNull($manual['sourceNativeId']);
        $this->assertSame('', $manual['to']);
        Http::assertNotSent(fn ($r) => $r->method() === 'POST' && str_contains($r->url(), '/outbox'));
    }
}
