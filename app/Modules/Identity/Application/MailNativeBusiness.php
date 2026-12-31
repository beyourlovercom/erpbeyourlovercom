<?php

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Experience\Controllers\MailboxWorkspaceController;
use App\Modules\Identity\Experience\Controllers\SupportMailTriageController;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Orders\Application\KolOrderAccessScope;
use App\Modules\Orders\Application\MailOrderLinks;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Support\Application\SupportMailTicketLinks;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Adapter only: original mailbox/source IDs, existing ERP ledger, canonical role/revision checks. */
final class MailNativeBusiness
{
    public function __construct(
        private readonly MailNativeReadProjection $reader,
        private readonly MailboxWorkspaceController $workspace,
        private readonly SupportMailTriageController $triage,
        private readonly MailOrderLinks $orders,
        private readonly SupportMailTicketLinks $tickets,
    ) {}

    public static function allowed(User $actor, string $mailbox): bool
    {
        return config('mail-native.business_enabled') === true
            && SupportTriageAccess::allows($actor)
            && $mailbox === SupportTriageAccess::mailbox();
    }

    /** Order-side link list only within the already-authorized Support mailbox; exact original is rechecked on open. */
    public function orderBacklinks(User $actor, int $order): array
    {
        $mailbox = SupportTriageAccess::mailbox();
        if (! $mailbox || ! self::allowed($actor, $mailbox) || ! MailNativeSession::origin() || ! MailNativeSession::permits($actor) || ! $actor->can('orders.view')) {
            return [];
        }
        try {
            $this->reader->account($actor, $mailbox, false);
            $model = Order::query()->whereNull('archived_at')->whereNull('fulfillment_parent_id')->findOrFail($order);
            KolOrderAccessScope::authorize($actor, $model);

            return DB::table('mail_business_links as links')->join('support_mail_index as mail', 'mail.id', '=', 'links.message')
                ->where(['links.mailbox' => $mailbox, 'links.object_type' => 'order', 'links.object_id' => $order, 'mail.direction' => 'inbox'])
                ->whereNull('links.removed_at')->orderByDesc('mail.received_at')->limit(20)
                ->get(['mail.id', 'mail.subject', 'mail.received_at'])->map(fn ($row) => ['id' => $row->id, 'subject' => $row->subject,
                    'url' => route('mail.workspace.show', ['mailbox' => $mailbox, 'message' => $row->id], false)])->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /** Verify the exact authorized original once; no duplicate provider message
     * fetch or read-state change. The canonical controller performs the existing
     * grant and original check (including its scoped hot cache). */
    private function verifiedSource(User $actor, string $nativeId): array
    {
        [$account,$message,$folder] = $this->reader->exact($actor, $nativeId);
        $mailbox = $account['id'];
        abort_unless(self::allowed($actor, $mailbox) && $folder === 'inbox', 403);
        abort_unless(DB::table('support_mail_index')->where('id', $message)->where('direction', 'inbox')->exists(), 404);
        $mail = $this->reader->json($this->workspace->message($this->reader->request($actor, $mailbox, [], 'GET'), $mailbox, $message));
        abort_if(isset($mail['id']) && $mail['id'] !== $message, 503);

        return [$mailbox, $message, $mail];
    }

    /** Independently status each panel from one canonical source read. A
     * failure in orders is never converted into an empty list or denial of
     * an otherwise authorized ticket create affordance (and vice versa). */
    public function overview(User $actor, string $nativeId): array
    {
        [$mailbox,$message,$mail] = $this->verifiedSource($actor, $nativeId);

        return $this->overviewFromVerifiedSource($actor, $mailbox, $message, $mail);
    }

    /** Internal same-request reuse only: the caller already obtained the exact
     * provider-authorized Inbox original. Never pass request-supplied mail. */
    public function overviewFromVerifiedSource(User $actor, string $mailbox, string $message, array $mail): array
    {
        abort_unless(self::allowed($actor, $mailbox), 403);
        abort_unless(DB::table('support_mail_index')->where('id', $message)->where('direction', 'inbox')->exists(), 404);
        abort_if(isset($mail['id']) && $mail['id'] !== $message, 503);
        $orders = ['state' => 'denied', 'canLink' => false];
        $recommend = ['state' => 'denied'];
        $tickets = ['state' => 'unavailable'];
        if ($actor->can('orders.view')) {
            try {
                $data = $this->reader->json($this->triage->order($this->reader->request($actor, $mailbox, ['op' => 'list']), $message, $this->orders));
                $orders = ['state' => 'ready', 'items' => $data['orders'], 'revision' => $data['revision'], 'canLink' => $actor->hasPermission('customers.operate')];
            } catch (\Throwable) {
                $orders = ['state' => 'unavailable', 'canLink' => false];
            }
            try {
                $recommend = ['state' => 'ready', 'items' => $this->orders->run($actor, $mailbox, $message, ['op' => 'recommend'], true, $mail, true)];
            } catch (\Throwable) {
                $recommend = ['state' => 'unavailable'];
            }
        }
        try {
            $data = $this->reader->json($this->triage->ticket($this->reader->request($actor, $mailbox, ['op' => 'list']), $message, $this->tickets));
            $tickets = ['state' => 'ready', 'items' => $data['tickets'], 'revision' => $data['revision'],
                'boundOrders' => $data['boundOrders'] ?? [], 'manualCreateEnabled' => ($data['manualCreateEnabled'] ?? false) === true,
                'manualLinksEnabled' => ($data['manualLinksEnabled'] ?? false) === true];
        } catch (\Throwable) {
            $tickets = ['state' => 'unavailable'];
        }

        return compact('orders', 'recommend', 'tickets');
    }

    public function perform(User $actor, string $nativeId, string $object, array $payload): Response
    {
        [$m,$message,$mail] = $this->verifiedSource($actor, $nativeId);
        $op = $payload['op'] ?? null;
        if ($object === 'orders') {
            abort_unless($actor->can('orders.view'), 403);
            if ($op === 'recommend') {
                return response()->json(['orders' => $this->orders->run($actor, $m, $message, ['op' => 'recommend'], true, $mail, true)]);
            }
            if (in_array($op, ['add', 'remove'], true)) {
                abort_unless($actor->hasPermission('customers.operate'), 403);
            }

            $response = $this->triage->order($this->reader->request($actor, $m, $payload), $message, $this->orders);
            if (in_array($op, ['list', 'search'], true)) {
                return response()->json($this->reader->json($response) + ['canLink' => $actor->hasPermission('customers.operate')]);
            }

            return $response;
        }
        abort_unless($object === 'tickets', 404);
        if (! in_array($op, ['list', 'search', 'search_orders', 'preview'], true)) {
            abort_unless($actor->hasPermission('customers.operate'), 403);
        }

        return $this->triage->ticket($this->reader->request($actor, $m, $payload), $message, $this->tickets);
    }
}
