<?php

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Encrypted, actor-bound UI drafts. Operation metadata fences one call to the authoritative sender. */
final class MailNativeDrafts
{
    public function __construct(private readonly MailNativeReadProjection $reader, private readonly MailNativeCanonicalSender $sender) {}

    /** Fresh request-scoped draft grant. Reuse the same verified generic profile
     * for payload validation; no cross-request capability cache or send bypass. */
    private function authorized(User $actor, string $mailbox): ?array
    {
        $this->reader->account($actor, $mailbox, false);
        if ($mailbox !== SupportTriageAccess::mailbox() && $mailbox !== MailNativeGretaAliasScope::mailbox()) {
            $profile = $this->sender->genericProfile($actor, $mailbox, true);
            abort_unless($profile !== null, 403);

            return $profile;
        }
        abort_unless($this->sender->allowed($actor, $mailbox), 403);

        return null;
    }

    private function scope(User $actor, string $mailbox, ?string $source, string $kind = 'reply', ?string $composeToken = null): string
    {
        return hash('sha256', $actor->id.'|'.$mailbox.'|'.($source === null ? ($composeToken === null ? bin2hex(random_bytes(24)) : 'compose:'.$composeToken) : ($kind === 'forward' ? 'forward:'.$source : $source)));
    }

    private function row(User $actor, string $id, bool $lock = false, ?string $verifiedMailbox = null): object
    {
        abort_unless(preg_match('/\A[a-f0-9]{32}\z/D', $id), 404);
        $q = DB::table('mail_native_drafts')->where('id', $id)->where('actor_id', $actor->id);
        $row = ($lock ? $q->lockForUpdate() : $q)->first();
        abort_unless($row, 404);
        // A save has already freshly verified its exact actor/mailbox before
        // entering the transaction. Do not repeat remote reads under a row lock.
        if ($verifiedMailbox !== $row->mailbox) {
            $this->authorized($actor, $row->mailbox);
        }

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
        $content['attachments'] = array_map(fn ($a) => ['id' => $a['id'], 'filename' => $a['name'], 'contentType' => $a['mime'] ?? 'application/octet-stream', 'size' => $a['size'],
            'status' => 'saved', 'cid' => $a['cid'] ?? null, 'inline' => isset($a['cid'])], $content['attachments'] ?? []);

        return $content + ['id' => $row->id, 'accountId' => $row->mailbox, 'sourceId' => $row->source_id, 'sourceNativeId' => $row->source_id ? $row->mailbox.'~'.$row->source_id.'~inbox' : null,
            'revision' => (int) $row->revision, 'sendState' => $row->state, 'attachments' => [], 'createdAt' => $row->created_at, 'updatedAt' => $row->updated_at];
    }

    private function validatePayload(array $input, bool $generic, bool $alias = false): array
    {
        $v = Validator::make($input, [
            'accountId' => 'required|string|regex:/^[a-f0-9]{32}$/D',
            'sourceNativeId' => 'nullable|string|regex:/^[a-f0-9]{32}~[a-f0-9]{32}~inbox$/D',
            'kind' => 'sometimes|in:compose,reply,forward',
            'revision' => 'nullable|integer|min:0',
            'composeToken' => 'nullable|string|regex:/^[a-f0-9]{32}$/D',
            'to' => ($generic || $alias) ? 'present|nullable|string|max:5200' : 'present|nullable|string|max:254',
            'subject' => 'present|nullable|string|max:250',
            'bodyText' => 'present|nullable|string|max:250000',
            'bodyHtml' => 'nullable|string|max:250000',
            'quoteHtml' => 'nullable|string|max:250000',
            'quoteText' => 'nullable|string|max:250000',
            'includeSignature' => 'sometimes|boolean',
            // Vita's existing canonical transport explicitly prohibits these.
            'cc' => $generic ? 'nullable|string|max:5200' : 'prohibited', 'bcc' => $generic ? 'nullable|string|max:5200' : 'prohibited',
            'attachments' => $generic ? 'sometimes|array|list|max:8' : 'prohibited', 'draftAttachmentIds' => $generic ? 'sometimes|array|list|max:8' : 'prohibited',
            'attachments.*' => 'array:id,filename,contentBase64,contentType,size,cid,inline',
            'attachments.*.id' => 'required|string|regex:/^[a-f0-9]{32}$/D',
            'attachments.*.filename' => 'required|string|max:200', 'attachments.*.contentBase64' => 'required|string|max:6990512',
            'attachments.*.contentType' => 'required|string|max:120', 'attachments.*.size' => 'required|integer|min:1|max:5242880',
            'attachments.*.cid' => 'nullable|string|regex:/^byl-[a-f0-9]{32}@inline\\.local$/D',
            'attachments.*.inline' => 'sometimes|boolean', 'draftAttachmentIds.*' => 'string|distinct|regex:/^[a-f0-9]{32}$/D',
            'scheduledAt' => 'prohibited', 'followUpAt' => 'prohibited', 'from' => 'prohibited', 'sender' => 'prohibited',
        ])->validate();
        if ($generic || $alias) {
            $this->addresses($v);
        } elseif (! empty($v['to'])) {
            abort_unless(filter_var(trim($v['to']), FILTER_VALIDATE_EMAIL), 422);
        }

        return $v;
    }

    private function addresses(array $v): array
    {
        $out = [];
        $seen = [];
        foreach (['to', 'cc', 'bcc'] as $field) {
            $values = array_values(array_filter(array_map('trim', preg_split('/[,;]/', (string) ($v[$field] ?? '')) ?: []), fn ($x) => $x !== ''));
            foreach ($values as $val) {
                abort_unless(strlen($val) <= 254 && filter_var($val, FILTER_VALIDATE_EMAIL) && ! isset($seen[strtolower($val)]), 422);
                $seen[strtolower($val)] = true;
            }
            $out[$field] = $values;
        }
        abort_if(count($seen) > 20, 422);

        return $out;
    }

    /** Only opaque attachment identities from this exact encrypted draft are
     * accepted for retained files; no native upload store or parallel queue. */
    private function attachments(array $input, array $previous, bool $inlineAllowed): array
    {
        $old = array_column($previous, null, 'id');
        $items = [];
        foreach ($input['draftAttachmentIds'] ?? [] as $id) {
            abort_unless(isset($old[$id]) && ! isset($items[$id]), 422);
            $items[$id] = $old[$id];
        }
        foreach ($input['attachments'] ?? [] as $a) {
            $id = $a['id'];
            $name = $a['filename'];
            $raw = base64_decode($a['contentBase64'], true);
            abort_unless(! isset($items[$id]) && ! isset($old[$id]) && $raw !== false && strlen($raw) === $a['size']
                && strlen($name) <= 200 && ! preg_match('~[[:cntrl:]/\\\\]~u', $name) && ! in_array($name, ['.', '..'], true), 422);
            $item = ['id' => $id, 'name' => $name, 'data' => base64_encode($raw), 'size' => strlen($raw)];
            if (($a['inline'] ?? false) === true || isset($a['cid'])) {
                $magic = ['image/png' => "\x89PNG\r\n\x1a\n", 'image/jpeg' => "\xff\xd8\xff", 'image/gif' => 'GIF8'];
                $mime = $a['contentType'];
                $cid = $a['cid'] ?? null;
                abort_unless($inlineAllowed && is_string($cid) && preg_match('/^byl-[a-f0-9]{32}@inline\.local$/D', $cid) && isset($magic[$mime]) && str_starts_with($raw, $magic[$mime]), 422);
                $item += ['cid' => $cid, 'mime' => $mime];
            }
            $items[$id] = $item;
        }
        $cids = array_column($items, 'cid');
        abort_unless(count($items) <= 8 && array_sum(array_column($items, 'size')) <= 5242880 && count($cids) === count(array_unique($cids)) && ($inlineAllowed || ! $cids), 422);

        return array_values($items);
    }

    public function inline(User $actor, string $draft, string $part): Response
    {
        $row = $this->row($actor, $draft);
        abort_unless($this->sender->genericProfile($actor, $row->mailbox) !== null, 403);
        $data = collect($this->payload($row)['attachments'] ?? [])->firstWhere('id', $part);
        abort_unless(is_array($data) && isset($data['cid'],$data['mime']), 404);
        $bytes = base64_decode($data['data'], true);
        abort_unless(is_string($bytes) && strlen($bytes) === $data['size'] && strlen($bytes) <= 5242880, 503);

        return response($bytes, 200, ['Content-Type' => $data['mime'], 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox"]);
    }

    private function boundedSealed(User $actor, object $row, array $contents): string
    {
        $sealed = $this->seal($row, $contents);
        // Bound all opaque draft bytes per actor, including retained files and
        // unrelated unresolved drafts. Serialize with actor lock so concurrent
        // editors cannot overrun the ERP PHP memory / encrypted storage budget.
        $used = (int) DB::table('mail_native_drafts')->where('actor_id', $actor->id)->where('id', '<>', $row->id)
            ->selectRaw('COALESCE(SUM(LENGTH(sealed)),0) as byte_count')->value('byte_count');
        abort_unless($used + strlen($sealed) <= 32 * 1024 * 1024, 409, '草稿总存储已达上限，请先处理旧草稿。');

        return $sealed;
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
        $mailbox = $input['accountId'] ?? null;
        abort_unless(is_string($mailbox) && preg_match('/^[a-f0-9]{32}$/D', $mailbox), 422);
        $generic = $this->authorized($actor, $mailbox);
        $alias = $mailbox === MailNativeGretaAliasScope::mailbox();
        $v = $this->validatePayload($input, $generic !== null, $alias);
        $native = $v['sourceNativeId'] ?? null;
        $source = null;
        $target = null;
        $replyAll = [];
        $kind = $v['kind'] ?? ($native ? 'reply' : 'compose');
        abort_unless(($kind === 'compose') === ($native === null) && (! $alias || $kind !== 'forward'), 422);
        if ($native) {
            [$account,$source,$folder] = $this->reader->exact($actor, $native);
            abort_unless($account['id'] === $mailbox && $folder === 'inbox', 403);
            $detail = $this->reader->detail($actor, $native)['email'];
            $target = $detail['bylReplyTarget'];
            $replyAll = $detail['bylReplyAll'] ?? [];
        }
        $to = trim((string) ($v['to'] ?? ''));
        // Reply target is canonical even for incomplete drafts; no fallback to From.
        if ($source && $kind === 'reply') {
            abort_unless($target, 422);
            if ($generic !== null) {
                $recipients = $this->addresses($v);
                $allowed = array_map('strtolower', array_merge([$target], $replyAll));
                abort_unless((! $recipients['to'] || in_array(strtolower($target), array_map('strtolower', $recipients['to']), true)) && ! array_diff(array_map('strtolower', array_merge($recipients['to'], $recipients['cc'])), $allowed), 422);
                $to = $to === '' ? $target : $to;
            } else {
                abort_unless($to === '' || strcasecmp($target, $to) === 0, 422);
                $to = $target;
            }
        }
        $contents = ['kind' => $kind, 'to' => $to, 'subject' => (string) ($v['subject'] ?? ''), 'bodyText' => (string) ($v['bodyText'] ?? ''),
            'bodyHtml' => (string) ($v['bodyHtml'] ?? ''),
            'quoteHtml' => $source ? (string) ($v['quoteHtml'] ?? '') : '', 'quoteText' => $source ? (string) ($v['quoteText'] ?? '') : '', 'includeSignature' => (bool) ($v['includeSignature'] ?? false), 'cc' => $generic !== null ? (string) ($v['cc'] ?? '') : '', 'bcc' => $generic !== null ? (string) ($v['bcc'] ?? '') : ''];
        $composeToken = $v['composeToken'] ?? null;
        abort_if($composeToken !== null && ($kind !== 'compose' || $id !== null), 422);
        $scope = $this->scope($actor, $mailbox, $source, $kind, $composeToken);

        return DB::transaction(function () use ($actor, $id, $mailbox, $source, $scope, $v, $contents, $generic, $composeToken) {
            User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $row = $id ? $this->row($actor, $id, true, $mailbox) : (($source || $composeToken) ? DB::table('mail_native_drafts')->where('active_scope', $scope)->where('actor_id', $actor->id)->lockForUpdate()->first() : null);
            if ($row) {
                abort_unless($row->mailbox === $mailbox && $row->source_id === $source && ($this->payload($row)['kind'] ?? ($source ? 'reply' : 'compose')) === $contents['kind'], 409);
                // An initial POST after a navigation or response loss cannot overwrite another editor.
                if (! $id) {
                    return ['draft' => $this->projection($row)];
                }
                abort_unless($row->state === 'draft', 409);
                abort_unless(isset($v['revision']) && (int) $v['revision'] === (int) $row->revision, 409);
                if ($generic !== null) {
                    $contents['attachments'] = $this->attachments($v, $this->payload($row)['attachments'] ?? [], $generic['inlineImages']);
                }
                DB::table('mail_native_drafts')->where('id', $row->id)->update(['sealed' => $this->boundedSealed($actor, $row, $contents), 'revision' => $row->revision + 1, 'updated_at' => now()]);
            } else {
                abort_if($id !== null, 404);
                User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
                abort_if(DB::table('mail_native_drafts')->where('actor_id', $actor->id)->whereIn('state', ['draft', 'pending', 'uncertain', 'failed'])->whereNotNull('active_scope')->count() >= 30, 409);
                $row = (object) ['id' => bin2hex(random_bytes(16)), 'actor_id' => $actor->id, 'mailbox' => $mailbox, 'source_id' => $source, 'active_scope' => $scope, 'state' => 'draft', 'revision' => 0];
                if ($generic !== null) {
                    $contents['attachments'] = $this->attachments($v, [], $generic['inlineImages']);
                }
                try {
                    DB::table('mail_native_drafts')->insert((array) $row + ['sealed' => $this->boundedSealed($actor, $row, $contents), 'created_at' => now(), 'updated_at' => now()]);
                } catch (QueryException $e) {
                    abort(409);
                }
            }

            return ['draft' => $this->projection($this->row($actor, $row->id, false, $mailbox))];
        }, 3);
    }

    public function readComposeToken(User $actor, string $mailbox, string $token): array
    {
        abort_unless(preg_match('/^[a-f0-9]{32}$/D', $mailbox) && preg_match('/^[a-f0-9]{32}$/D', $token), 422);
        $this->authorized($actor, $mailbox);
        $scope = $this->scope($actor, $mailbox, null, 'compose', $token);
        $row = DB::table('mail_native_drafts')->where('actor_id', $actor->id)->where('mailbox', $mailbox)->whereNull('source_id')->where('active_scope', $scope)->first();
        abort_unless($row, 404);

        return ['draft' => $this->projection($row)];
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
            DB::table('mail_native_drafts')->insert((array) $row + ['sealed' => $this->boundedSealed($actor, $row, $content), 'created_at' => now(), 'updated_at' => now()]);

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
            $generic = $this->sender->genericProfile($actor, $row->mailbox);
            $alias = $row->mailbox === MailNativeGretaAliasScope::mailbox();
            abort_if($alias && ($content['kind'] ?? '') === 'forward', 422);
            $address = $this->addresses($content);
            abort_unless($address['to'] && trim($content['subject']) !== '' && (trim($content['bodyText'].$content['bodyHtml'].($content['quoteText'] ?? '').($content['quoteHtml'] ?? '')) !== '' || ($generic !== null && ! empty($content['attachments']))), 422);
            if ($generic === null) {
                abort_unless(($alias && ! $row->source_id || count($address['to']) === 1) && ! $address['cc'] && ! $address['bcc'] && empty($content['attachments']), 403);
            }
            if ($row->source_id) {
                $detail = $this->reader->detail($actor, $row->mailbox.'~'.$row->source_id.'~inbox')['email'];
                if (($content['kind'] ?? 'reply') === 'reply') {
                    $target = $detail['bylReplyTarget'];
                    abort_unless($target, 422);
                    if ($generic !== null) {
                        $allowed = array_map('strtolower', array_merge([$target], $detail['bylReplyAll'] ?? []));
                        abort_unless(in_array(strtolower($target), array_map('strtolower', $address['to']), true) && ! array_diff(array_map('strtolower', array_merge($address['to'], $address['cc'])), $allowed), 422);
                    } else {
                        abort_unless(strcasecmp($target, $content['to']) === 0, 422);
                    }
                }
            }
            if ($alias) {
                // Existing alias accepts plain body, with optional ERP canonical HTML signature only.
                abort_unless(trim($content['bodyText']) !== '', 422);
                $content['bodyHtml'] = '';
                $content['quoteHtml'] = '';
            }
            if (($content['includeSignature'] ?? false) === true) {
                $signature = $this->sender->signature($actor, $row->mailbox);
                $safe = app(MailSignatureMarkup::class)->canonical((string) ($signature['html'] ?? ''), (string) ($signature['text'] ?? ''));
                $content['bodyText'] .= "\n\n".$safe['text'];
                if ($alias && $safe['html'] !== '') {
                    $content['erp_signature'] = true;
                }
                if ($safe['html'] !== '') {
                    $html = $content['bodyHtml'] !== '' ? $content['bodyHtml'] : '<div>'.nl2br(e($this->payload($row)['bodyText'])).'</div>';
                    $content['bodyHtml'] = $html.'<hr><div data-byl-signature="v1">'.$safe['html'].'</div>';
                }
            }
            // Require explicit signed source-bound quote capability and freshly
            // verified original raster before durable intent; otherwise reject
            // with the draft intact, never silently strip the image.
            if ($row->mailbox === SupportTriageAccess::mailbox()
                && VitaQuoteCompatibility::requiresSourceBound((string) ($content['quoteHtml'] ?? ''))) {
                abort_unless($row->source_id && isset($detail) && is_string($detail['bodyHtml'] ?? null)
                    && $this->sender->sourceQuoteImages($actor, $row->mailbox), 422, VitaQuoteCompatibility::message());
                $content['quoteHtml'] = VitaQuoteCompatibility::bind((string) $content['quoteHtml'], $detail['bodyHtml']);
                $content['sourceQuoteBound'] = true;
            }
            // Preserve the original-format quoted fragment separately from the
            // native rich editor schema (which may flatten tables). The existing
            // canonical sender validates the complete HTML and MIME limits.
            if ($row->source_id && (($content['quoteHtml'] ?? '') !== '' || ($content['quoteText'] ?? '') !== '')) {
                $base = $content['bodyHtml'] !== '' ? $content['bodyHtml'] : '<div>'.nl2br(e($content['bodyText'])).'</div>';
                $content['bodyHtml'] = $base.'<blockquote>'.(($content['quoteHtml'] ?? '') !== '' ? $content['quoteHtml'] : nl2br(e($content['quoteText']))).'</blockquote>';
                $content['bodyText'] .= "\n\n".($content['quoteText'] ?? '');
            }
            if ($alias && ! ($content['erp_signature'] ?? false)) {
                $content['bodyHtml'] = '';
            }
            abort_unless(strlen($content['bodyHtml']) <= 250000 && strlen($content['bodyText']) <= ($alias ? 245000 : 250000), 422);
            if ($generic !== null) {
                foreach ($content['attachments'] ?? [] as $a) {
                    if (isset($a['cid'])) {
                        abort_unless($generic['inlineImages'] && str_contains($content['bodyHtml'], 'cid:'.$a['cid']), 422);
                    }
                }
            }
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
        $address = $this->addresses($c);
        $body = ['idempotency_key' => $row->operation_key, 'message' => ['to' => $address['to'], 'subject' => $c['subject'], 'body' => $c['bodyText']]];
        foreach (['cc', 'bcc'] as $field) {
            if ($address[$field]) {
                $body['message'][$field] = $address[$field];
            }
        }
        if (! empty($c['attachments'])) {
            $body['message']['attachments'] = array_map(fn ($a) => array_intersect_key($a, array_flip(['name', 'data', 'cid', 'mime'])), $c['attachments']);
        }
        if ($c['bodyHtml'] !== '') {
            $body['message']['body_html'] = $c['bodyHtml'];
        }
        if (($c['erp_signature'] ?? false) === true) {
            $body['message']['erp_signature'] = true;
        }
        if ($row->source_id) {
            $body[($c['kind'] ?? 'reply') === 'forward' ? 'forward_source' : 'reply_to'] = $row->source_id;
        }
        if (($c['sourceQuoteBound'] ?? false) === true) {
            $body['quote_source'] = $row->source_id;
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
