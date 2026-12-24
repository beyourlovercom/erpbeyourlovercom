<?php

namespace App\Modules\Identity\Experience\Controllers;

use App\Modules\Identity\Application\MailCenterReadSyncIntents;
use App\Modules\Identity\Application\SupportTriageAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MailCenterReadSyncWorkerController
{
    private function authorizeWorker(Request $request): string
    {
        $mailbox = SupportTriageAccess::mailbox();
        $key = (string) config('byl_mail_center.read_sync.key');
        // Dedicated scope; never reuse the index ingestion or mail-reader signing key.
        $old = (string) config('support_triage.push_key');
        abort_unless(config('byl_mail_center.read_sync.enabled') === true && $mailbox !== null && preg_match('/^[a-f0-9]{64}$/D', $key) === 1 && $key !== $old && hash_equals($key, (string) $request->bearerToken()), 403);
        abort_unless($request->isJson() && strlen($request->getContent()) <= 8192, 422);

        return $mailbox;
    }

    public function claim(Request $request, MailCenterReadSyncIntents $intents): JsonResponse
    {
        $mailbox = $this->authorizeWorker($request);
        $data = $request->validate(['mailbox' => ['required', 'string', 'size:32'], 'limit' => ['required', 'integer', 'min:1', 'max:16']]);
        abort_unless(hash_equals($mailbox, $data['mailbox']), 403);

        return response()->json(['items' => $intents->claim($mailbox, (int) $data['limit']), 'observe' => $intents->observationCandidates($mailbox, 4)])->header('Cache-Control', 'no-store, private');
    }

    public function receipt(Request $request, MailCenterReadSyncIntents $intents): JsonResponse
    {
        $mailbox = $this->authorizeWorker($request);
        $data = $request->validate(['mailbox' => ['required', 'string', 'size:32'], 'operation_id' => ['required', 'uuid'], 'generation' => ['required', 'integer', 'min:1'],
            'lease_id' => ['required', 'uuid'], 'status' => ['required', 'in:verified,unknown,conflict'],
            'seen' => ['required_if:status,verified', 'boolean'], 'epoch' => ['required_if:status,verified', 'integer', 'min:1', 'max:4294967295'], 'uid' => ['required_if:status,verified', 'integer', 'min:1', 'max:4294967295']]);
        abort_unless(hash_equals($mailbox, $data['mailbox']), 403);
        if ($data['status'] === 'verified') {
            $data['seen'] = (bool) $data['seen'];
            $data['epoch'] = (int) $data['epoch'];
            $data['uid'] = (int) $data['uid'];
        }
        $ok = $intents->receipt($mailbox, $data['operation_id'], (int) $data['generation'], $data['lease_id'], $data);

        return response()->json(['accepted' => $ok], $ok ? 200 : 409)->header('Cache-Control', 'no-store, private');
    }

    public function observe(Request $request, MailCenterReadSyncIntents $intents): JsonResponse
    {
        $mailbox = $this->authorizeWorker($request);
        $data = $request->validate(['mailbox' => ['required', 'string', 'size:32'], 'message' => ['required', 'regex:/^[a-f0-9]{32}$/D'],
            'generation' => ['required', 'integer', 'min:0'], 'operation_id' => ['present', 'nullable', 'uuid'], 'seen' => ['required', 'boolean'],
            'epoch' => ['required', 'integer', 'min:1', 'max:4294967295'], 'uid' => ['required', 'integer', 'min:1', 'max:4294967295']]);
        abort_unless(hash_equals($mailbox, $data['mailbox']), 403);
        $ok = $intents->observe($mailbox, $data['message'], (int) $data['generation'], $data['operation_id'], (bool) $data['seen'], (int) $data['epoch'], (int) $data['uid']);

        return response()->json(['accepted' => $ok],$ok ? 200 : 409)->header('Cache-Control','no-store, private');
    }
}
