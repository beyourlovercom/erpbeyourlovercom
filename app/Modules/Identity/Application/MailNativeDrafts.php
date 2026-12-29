<?php

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Encrypted, actor-bound UI drafts. Operation metadata fences one call to the authoritative sender. */
final class MailNativeDrafts
{
    public function __construct(private readonly MailNativeReadProjection $reader, private readonly MailNativeCanonicalSender $sender) {}

    private function authorized(User $actor, string $mailbox): void
    {
        $this->reader->account($actor, $mailbox);
        abort_unless($this->sender->allowed($actor, $mailbox), 403);
    }

    private function scope(User $actor, string $mailbox, ?string $source, string $kind = 'reply'): string
    {
        return hash('sha256', $actor->id.'|'.$mailbox.'|'.($source === null ? bin2hex(random_bytes(24)) : ($kind === 'forward' ? 'forward:'.$source : $source)));
    }

    private function row(User $actor, string $id, bool $lock = false): object
    {
        abort_unless(preg_match('/\A[a-f0-9]{32}\z/D', $id), 404);
        $q = DB::table('mail_native_drafts')->where('id', $id)->where('actor_id', $actor->id);
        $row = ($lock ? $q->lockForUpdate() : $q)->first();
        abort_unless($row, 404);
        $this->authorized($actor, $row->mailbox);

        return $row;
    }

    private function payload(object $row): array
    {
        $decoded = json_decode(Crypt::decryptString($row->sealed), true, 512, JSON_THROW_ON_ERROR);
        abort_unless(is_array($decoded) && ($decoded['draftId'] ?? null) === $row->id && (string) ($decoded['actorId'] ?? '') === (string) $row->actor_id
            && ($decoded['mailbox'] ?? null) === $row->mailbox && ($decoded['sourceId'] ?? null) === $row->source_id, 503);

        return $decoded['content'];
    }

    private function seal(object $row, array $contents): string
    {
        return Crypt::encryptString(json_encode(['draftId' => $row->id, 'actorId' => (string) $row->actor_id, 'mailbox' => $row->mailbox, 'sourceId' => $row->source_id, 'content' => $contents], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function projection(object $row): array
    {
        $content = $this->payload($row);

        return $content + ['id' => $row->id, 'accountId' => $row->mailbox, 'sourceId' => $row->source_id, 'sourceNativeId' => $row->source_id ? $row->mailbox.'~'.$row->source_id.'~inbox' : null,
            'revision' => (int) $row->revision, 'sendState' => $row->state, 'attachments' => [], 'createdAt' => $row->created_at, 'updatedAt' => $row->updated_at];
    }

    private function validatePayload(array $input): array
    {
        $v = Validator::make($input, [
            'accountId' => 'required|string|regex:/^[a-f0-9]{32}$/D',
            'sourceNativeId' => 'nullable|string|regex:/^[a-f0-9]{32}~[a-f0-9]{32}~inbox$/D',
            'kind' => 'sometimes|in:compose,reply,forward',
            'revision' => 'nullable|integer|min:0',
            'to' => 'present|nullable|string|max:254',
            'subject' => 'present|nullable|string|max:250',
            'bodyText' => 'present|nullable|string|max:250000',
            'bodyHtml' => 'nullable|string|max:250000',
            'quoteHtml' => 'nullable|string|max:250000',
            'quoteText' => 'nullable|string|max:250000',
            'includeSignature' => 'sometimes|boolean',
            // Vita's existing canonical transport explicitly prohibits these.
            'cc' => 'prohibited', 'bcc' => 'prohibited', 'attachments' => 'prohibited', 'draftAttachmentIds' => 'prohibited',
            'scheduledAt' => 'prohibited', 'followUpAt' => 'prohibited', 'from' => 'prohibited', 'sender' => 'prohibited',
        ])->validate();
        if (! empty($v['to'])) {
            abort_unless(filter_var(trim($v['to']), FILTER_VALIDATE_EMAIL), 422);
        }

        return $v;
    }

    public function listing(User $actor): array
    {
        $drafts = [];
        foreach (DB::table('mail_native_drafts')->where('actor_id', $actor->id)->whereIn('state', ['draft', 'pending', 'uncertain', 'failed', 'accepted'])->whereNotNull('active_scope')->orderByRaw("CASE WHEN state = 'accepted' THEN 1 ELSE 0 END")->latest('updated_at')->limit(30)->get() as $row) {
            try {
                $this->authorized($actor, $row->mailbox);
                $drafts[] = $this->projection($row);
            } catch (HttpExceptionInterface $e) {
                if ($e->getStatusCode() !== 403) {
                    throw $e;
                }
            }
        }

        return ['drafts' => $drafts];
    }

    public function save(User $actor, array $input, ?string $id = null): array
    {
        $v = $this->validatePayload($input);
        $mailbox = $v['accountId'];
        $native = $v['sourceNativeId'] ?? null;
        $this->authorized($actor, $mailbox);
        $source = null;
        $target = null;
        $kind = $v['kind'] ?? ($native ? 'reply' : 'compose');
        abort_unless(($kind === 'compose') === ($native === null), 422);
        if ($native) {
            [$account,$source,$folder] = $this->reader->exact($actor, $native);
            abort_unless($account['id'] === $mailbox && $folder === 'inbox', 403);
            $target = $this->reader->detail($actor, $native)['email']['bylReplyTarget'];
        }
        $to = trim((string) ($v['to'] ?? ''));
        // Reply target is canonical even for incomplete drafts; no fallback to From.
        if ($source && $kind === 'reply') {
            abort_unless($target && ($to === '' || strcasecmp($target, $to) === 0), 422);
            $to = $target;
        }
        $contents = ['kind' => $kind, 'to' => $to, 'subject' => (string) ($v['subject'] ?? ''), 'bodyText' => (string) ($v['bodyText'] ?? ''),
            'bodyHtml' => (string) ($v['bodyHtml'] ?? ''),
            'quoteHtml' => $source ? (string) ($v['quoteHtml'] ?? '') : '', 'quoteText' => $source ? (string) ($v['quoteText'] ?? '') : '', 'includeSignature' => (bool) ($v['includeSignature'] ?? false), 'cc' => '', 'bcc' => ''];
        $scope = $this->scope($actor, $mailbox, $source, $kind);

        return DB::transaction(function () use ($actor, $id, $mailbox, $source, $scope, $v, $contents) {
            $row = $id ? $this->row($actor, $id, true) : ($source ? DB::table('mail_native_drafts')->where('active_scope', $scope)->lockForUpdate()->first() : null);
            if ($row) {
                abort_unless($row->mailbox === $mailbox && $row->source_id === $source && ($this->payload($row)['kind'] ?? ($source ? 'reply' : 'compose')) === $contents['kind'], 409);
                // An initial POST after a navigation or response loss cannot overwrite another editor.
                if (! $id) {
                    return ['draft' => $this->projection($row)];
                }
                abort_unless($row->state === 'draft', 409);
                abort_unless(isset($v['revision']) && (int) $v['revision'] === (int) $row->revision, 409);
                DB::table('mail_native_drafts')->where('id', $row->id)->update(['sealed' => $this->seal($row, $contents), 'revision' => $row->revision + 1, 'updated_at' => now()]);
            } else {
                abort_if($id !== null, 404);
                User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
                abort_if(DB::table('mail_native_drafts')->where('actor_id', $actor->id)->whereIn('state', ['draft', 'pending', 'uncertain', 'failed'])->whereNotNull('active_scope')->count() >= 30, 409);
                $row = (object) ['id' => bin2hex(random_bytes(16)), 'actor_id' => $actor->id, 'mailbox' => $mailbox, 'source_id' => $source, 'active_scope' => $scope, 'state' => 'draft', 'revision' => 0];
                try {
                    DB::table('mail_native_drafts')->insert((array) $row + ['sealed' => $this->seal($row, $contents), 'created_at' => now(), 'updated_at' => now()]);
                } catch (QueryException $e) {
                    abort(409);
                }
            }

            return ['draft' => $this->projection($this->row($actor, $row->id))];
        }, 3);
    }

    public function read(User $actor, string $id): array
    {
        return ['draft' => $this->projection($this->row($actor, $id))];
    }

    public function remove(User $actor, string $id, int $revision): array
    {
        return DB::transaction(function () use ($actor, $id, $revision) {
            $row = $this->row($actor, $id, true);
            abort_unless(in_array($row->state, ['draft', 'failed'], true) && (int) $row->revision === $revision, 409);
            DB::table('mail_native_drafts')->where('id', $id)->delete();

            return ['ok' => true];
        });
    }

    public function startNew(User $actor, string $id, int $revision, bool $confirmed): array
    {
        abort_unless($confirmed, 422);

        return DB::transaction(function () use ($actor, $id, $revision) {
            $old = $this->row($actor, $id, true);
            abort_unless(in_array($old->state, ['accepted', 'failed'], true) && (int) $old->revision === $revision && $old->active_scope, 409);
            User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            abort_if($old->state === 'accepted' && DB::table('mail_native_drafts')->where('actor_id', $actor->id)->whereIn('state', ['draft', 'pending', 'uncertain', 'failed'])->whereNotNull('active_scope')->count() >= 30, 409);
            $content = $this->payload($old);
            if ($old->state === 'accepted' && $old->source_id && ($content['kind'] ?? 'reply') === 'reply') {
                $source = $this->reader->detail($actor, $old->mailbox.'~'.$old->source_id.'~inbox')['email'];
                abort_unless($source['bylReplyTarget'], 422);
                $content['to'] = $source['bylReplyTarget'];
                $content['subject'] = str_starts_with(mb_strtolower($source['subject']), 're:') ? $source['subject'] : 'Re: '.$source['subject'];
            }
            DB::table('mail_native_drafts')->where('id', $id)->update(['active_scope' => null]);
            $row = (object) ['id' => bin2hex(random_bytes(16)), 'actor_id' => $actor->id, 'mailbox' => $old->mailbox, 'source_id' => $old->source_id, 'active_scope' => $old->active_scope, 'state' => 'draft', 'revision' => 0];
            DB::table('mail_native_drafts')->insert((array) $row + ['sealed' => $this->seal($row, $content), 'created_at' => now(), 'updated_at' => now()]);

            return ['draft' => $this->projection($this->row($actor, $row->id))];
        }, 3);
    }

    public function dispatch(User $actor, string $id, int $revision): array
    {
        $row = DB::transaction(function () use ($actor, $id, $revision) {
            $row = $this->row($actor, $id, true);
            // No second call even after browser reload, lost response, double click, or process failure.
            if ($row->state !== 'draft') {
                return null;
            }
            abort_unless((int) $row->revision === $revision, 409);
            $content = $this->payload($row);
            abort_unless(filter_var($content['to'], FILTER_VALIDATE_EMAIL) && trim($content['subject']) !== '' && trim($content['bodyText'].$content['bodyHtml'].($content['quoteText'] ?? '').($content['quoteHtml'] ?? '')) !== '', 422);
            if ($row->source_id) {
                $detail = $this->reader->detail($actor, $row->mailbox.'~'.$row->source_id.'~inbox')['email'];
                if (($content['kind'] ?? 'reply') === 'reply') {
                    abort_unless($detail['bylReplyTarget'] && strcasecmp($detail['bylReplyTarget'], $content['to']) === 0, 422);
                }
            }
            if (($content['includeSignature'] ?? false) === true) {
                $signature = $this->sender->signature($actor, $row->mailbox);
                $safe = app(MailSignatureMarkup::class)->canonical((string) ($signature['html'] ?? ''), (string) ($signature['text'] ?? ''));
                $content['bodyText'] .= "\n\n".$safe['text'];
                if ($safe['html'] !== '') {
                    $html = $content['bodyHtml'] !== '' ? $content['bodyHtml'] : '<div>'.nl2br(e($this->payload($row)['bodyText'])).'</div>';
                    $content['bodyHtml'] = $html.'<hr><div data-byl-signature="v1">'.$safe['html'].'</div>';
                }
            }
            // Preserve the original-format quoted fragment separately from the
            // native rich editor schema (which may flatten tables). The existing
            // canonical sender validates the complete HTML and MIME limits.
            if ($row->source_id && (($content['quoteHtml'] ?? '') !== '' || ($content['quoteText'] ?? '') !== '')) {
                $base = $content['bodyHtml'] !== '' ? $content['bodyHtml'] : '<div>'.nl2br(e($content['bodyText'])).'</div>';
                $content['bodyHtml'] = $base.'<blockquote>'.(($content['quoteHtml'] ?? '') !== '' ? $content['quoteHtml'] : nl2br(e($content['quoteText']))).'</blockquote>';
                $content['bodyText'] .= "\n\n".($content['quoteText'] ?? '');
            }
            abort_unless(strlen($content['bodyHtml']) <= 250000 && strlen($content['bodyText']) <= 250000, 422);
            $key = bin2hex(random_bytes(32));
            DB::table('mail_native_drafts')->where('id', $id)->update(['state' => 'pending', 'operation_key' => $key, 'revision' => $row->revision + 1, 'updated_at' => now()]);
            $row->operation_key = $key;
            $row->state = 'pending';
            $row->content = $content;

            return $row;
        }, 3);
        if (! $row) {
            return $this->read($actor, $id);
        }
        $c = $row->content;
        $body = ['idempotency_key' => $row->operation_key, 'message' => ['to' => [$c['to']], 'subject' => $c['subject'], 'body' => $c['bodyText']]];
        if ($c['bodyHtml'] !== '') {
            $body['message']['body_html'] = $c['bodyHtml'];
        }
        if ($row->source_id) {
            $body[($c['kind'] ?? 'reply') === 'forward' ? 'forward_source' : 'reply_to'] = $row->source_id;
        }
        try {
            // Once fenced, transport timeout remains pending/uncertain. Never issue a replacement POST.
            $this->sender->submit($actor, $row->mailbox, $body);
        } catch (\Throwable) {
        }

        return $this->recover($actor, $id);
    }

    public function recover(User $actor, string $id): array
    {
        $row = $this->row($actor, $id);
        if (! in_array($row->state, ['pending', 'uncertain'], true)) {
            return ['draft' => $this->projection($row)];
        }
        $state = 'uncertain';
        try {
            $result = $this->sender->recover($actor, $row->mailbox, ['idempotency_key' => $row->operation_key, 'kind' => $this->payload($row)['kind'] ?? ($row->source_id ? 'reply' : 'compose'), 'source_message_id' => $row->source_id]);
            if (($result['status'] ?? 0) === 200) {
                $receipt = $result['data'] ?? [];
                if (($receipt['state'] ?? null) === 'accepted' && preg_match('/\A[a-f0-9]{32}\z/D', (string) ($receipt['id'] ?? '')) && is_int($receipt['accepted_at'] ?? null) && $receipt['accepted_at'] > 0) {
                    $state = 'accepted';
                } elseif (($receipt['state'] ?? null) === 'failed') {
                    $state = 'failed';
                } elseif (in_array($receipt['state'] ?? null, ['pending', 'queued', 'sending'], true)) {
                    $state = 'pending';
                }
            }
        } catch (\Throwable) {
        }
        $updates = ['state' => $state, 'updated_at' => now()];
        if ($state === 'accepted') {
            $updates += ['sealed' => $this->seal($row, ['kind' => $this->payload($row)['kind'] ?? ($row->source_id ? 'reply' : 'compose'), 'to' => '', 'subject' => '', 'bodyText' => '', 'bodyHtml' => '', 'cc' => '', 'bcc' => ''])];
        }
        DB::table('mail_native_drafts')->where('id', $id)->whereIn('state', ['pending', 'uncertain'])->where('operation_key', $row->operation_key)->update($updates);

        return $this->read($actor, $id);
    }
}
