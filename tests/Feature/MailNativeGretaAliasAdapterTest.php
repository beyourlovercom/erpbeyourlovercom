<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Application\MailNativeCanonicalSender;
use App\Modules\Identity\Application\MailNativeDrafts;
use App\Modules\Identity\Application\MailNativeGretaAliasScope;
use App\Modules\Identity\Application\MailNativeReadProjection;
use App\Modules\Identity\Application\MailSignatureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

/** Frozen synthetic authority equivalent to the audited runtime gate; no runtime overlay/secrets stored here. */
final class SyntheticGretaLegacyAuthority
{
    public function composeEnabled(Request $r): bool
    {
        $actor = $r->user();

        return $actor instanceof User && $actor->is_active && config('byl_mail_center.greta_alias_enabled') === true
            && config('byl_mail_center.greta_compose_enabled') === true && (string) $actor->getKey() === (string) config('byl_mail_center.greta_alias_user_id')
            && strcasecmp($actor->email, MailNativeGretaAliasScope::ADDRESS) === 0;
    }
}

final class MailNativeGretaAliasAdapterTest extends TestCase
{
    use RefreshDatabase;

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_alias_exact_scope_and_one_operation_without_delegated_sender(): void
    {
        $this->assertTrue(class_alias(SyntheticGretaLegacyAuthority::class, 'App\\Modules\\Identity\\Experience\\Controllers\\GretaAliasController'));
        $actor = User::factory()->create(['email' => MailNativeGretaAliasScope::ADDRESS, 'is_active' => true, 'permission_mode' => 'custom']);
        $other = User::factory()->create(['is_active' => true, 'permission_mode' => 'custom']);
        $dir = realpath(sys_get_temp_dir()).'/alias-fixture-'.bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        file_put_contents($dir.'/key', str_repeat('x', 32));
        chmod($dir.'/key', 0600);
        file_put_contents($dir.'/ca', 'synthetic certificate fixture; HTTP never connects');
        chmod($dir.'/ca', 0600);
        try {
            config(['mail-native.send_enabled' => true, 'mail-native.generic_send_enabled' => false, 'mail-native.greta_alias_send_enabled' => false,
                'byl_mail_center.greta_alias_enabled' => true, 'byl_mail_center.greta_alias_user_id' => $actor->id, 'byl_mail_center.greta_compose_enabled' => true,
                'byl_mail_center.endpoint' => 'https://100.100.100.100:443', 'byl_mail_center.private_peer' => '100.100.100.100',
                'byl_mail_center.transport' => 'private_tls', 'byl_mail_center.private_ca' => $dir.'/ca',
                'byl_mail_center.signing_key_file' => $dir.'/key', 'byl_mail_center.signing_key' => '',
                'byl_mail_center.pilot' => false, 'byl_mail_center.workspace_pilot' => false,
                'byl_mail_center.workspace_mailbox' => str_repeat('a', 32)]);
            $mb = MailNativeGretaAliasScope::mailbox();
            $source = str_repeat('b', 32);
            $job = str_repeat('c', 32);
            $marker = true;
            $eligible = true;
            $jobs = [];
            $submits = 0;
            $stamp = null;
            Http::preventStrayRequests();
            Http::fake(function ($r) use ($actor, $source, $job, &$marker, &$eligible, &$jobs, &$submits, &$stamp) {
                if (! $r->hasHeader('X-BYL-Actor', 'erp-'.$actor->id)) {
                    return Http::response([], 403);
                }
                if (str_ends_with($r->url(), '/alias/greta/operations')) {
                    return $marker ? Http::response(['operation_receipt' => true, 'version' => 1, 'items' => []]) : Http::response([], 404);
                }
                if (str_ends_with($r->url(), '/alias/greta/inbox')) {
                    return Http::response(['folder' => 'inbox', 'address' => MailNativeGretaAliasScope::ADDRESS, 'items' => [['id' => $source, 'subject' => 'Synthetic order', 'from' => 'buyer@example.invalid', 'snippet' => 'Synthetic original']], 'next' => null]);
                }
                if (str_ends_with($r->url(), '/alias/greta/messages/'.$source)) {
                    return $eligible ? Http::response(['id' => $source, 'subject' => 'Synthetic order', 'from' => 'buyer@example.invalid', 'text' => 'Synthetic original']) : Http::response([], 404);
                }
                if (str_ends_with($r->url(), '/alias/greta/reply-target/'.$source)) {
                    return $eligible ? Http::response(['id' => $source, 'recipient' => 'reply@example.invalid', 'subject' => 'Re: Synthetic order']) : Http::response([], 404);
                }
                if (str_ends_with($r->url(), '/alias/greta/send') && $r->method() === 'POST') {
                    $submits++;
                    $data = $r->data();
                    $jobs[$data['idempotency_key']] = $data;
                    throw new \RuntimeException('synthetic lost POST');
                }
                if (preg_match('~/operations/([a-f0-9]{64})$~D', $r->url(), $m)) {
                    return isset($jobs[$m[1]]) ? Http::response(['id' => $job, 'state' => 'accepted', 'accepted_at' => $stamp]) : Http::response([], 404);
                }

                return Http::response([], 403);
            });
            $sender = app(MailNativeCanonicalSender::class);
            $reader = app(MailNativeReadProjection::class);
            $drafts = app(MailNativeDrafts::class);
            $this->assertFalse($sender->allowed($actor, $mb));
            config(['mail-native.greta_alias_send_enabled' => true]);
            $marker = false;
            $this->assertFalse($sender->allowed($actor, $mb));
            $marker = true;
            $this->assertTrue($sender->allowed($actor, $mb));
            $this->assertFalse($sender->allowed($other, $mb));
            $this->assertFalse($sender->allowed($actor, str_repeat('a', 32)));
            $account = $reader->account($actor, $mb);
            $this->assertTrue($account['bylComposeCapabilities']['multipleTo']);
            $this->assertFalse($account['bylComposeCapabilities']['multipleRecipients']);
            $this->assertFalse($account['access']['canWrite']);
            $list = $reader->list($actor, ['accountId' => $mb, 'view' => 'all']);
            $id = $mb.'~'.$source.'~inbox';
            $this->assertSame($id, $list['emails'][0]['id']);
            $this->assertSame('reply@example.invalid', $reader->detail($actor, $id)['email']['bylReplyTarget']);
            $base = ['accountId' => $mb, 'kind' => 'compose', 'to' => 'one@example.invalid, two@example.invalid', 'subject' => 'Synthetic new', 'bodyText' => 'Plain text', 'bodyHtml' => '<p>Native editor content</p>'];
            $draft = $drafts->save($actor, $base)['draft'];
            $sent = $drafts->dispatch($actor, $draft['id'], $draft['revision'])['draft'];
            $this->assertSame('uncertain', $sent['sendState']);
            $this->assertSame(1, $submits);
            $payload = reset($jobs);
            $this->assertSame(['one@example.invalid', 'two@example.invalid'], $payload['to']);
            $this->assertArrayNotHasKey('body_html', $payload);
            $stamp = 1800000000;
            $this->assertSame('accepted', $drafts->recover($actor, $draft['id'])['draft']['sendState']);
            $this->assertSame(1, $submits);
            $reply = $drafts->save($actor, array_replace($base, ['kind' => 'reply', 'sourceNativeId' => $id, 'to' => 'reply@example.invalid', 'subject' => 'Re: Synthetic order']))['draft'];
            $eligible = false;
            try {
                $drafts->dispatch($actor, $reply['id'], $reply['revision']);
                $this->fail('revoked source');
            } catch (HttpExceptionInterface $e) {
                $this->assertSame(404, $e->getStatusCode());
            }
            $eligible = true;
            $this->assertSame('accepted', $drafts->dispatch($actor, $reply['id'], $reply['revision'])['draft']['sendState']);
            $this->assertSame(2, $submits);
            $replyPayload = end($jobs);
            $this->assertSame($source, $replyPayload['reply_to']);
            $this->assertArrayNotHasKey('to', $replyPayload);
            try {
                $drafts->save($actor, array_replace($base, ['kind' => 'forward', 'sourceNativeId' => $id]));
                $this->fail('alias forward');
            } catch (HttpExceptionInterface $e) {
                $this->assertSame(422, $e->getStatusCode());
            }
            $signatures = app(MailSignatureService::class);
            $target = $signatures->current($actor, 'greta');
            $signatures->save($actor, $target['key'], '<p>Synthetic alias signature</p>', 'Synthetic alias signature', $target['revision']);
            $signedDraft = $drafts->save($actor, array_replace($base, ['includeSignature' => true]))['draft'];
            $this->assertSame('accepted', $drafts->dispatch($actor, $signedDraft['id'], $signedDraft['revision'])['draft']['sendState']);
            $signedPayload = end($jobs);
            $this->assertTrue($signedPayload['erp_signature']);
            $this->assertStringContainsString('Synthetic alias signature', $signedPayload['body_html']);
            $this->assertStringContainsString('Synthetic alias signature', $signedPayload['body']);
            config(['byl_mail_center.greta_compose_enabled' => false]);
            $this->assertFalse($sender->allowed($actor, $mb));
            $this->assertSame(3, $submits);
        } finally {
            unlink($dir.'/key');
            unlink($dir.'/ca');
            rmdir($dir);
        }
    }
}
