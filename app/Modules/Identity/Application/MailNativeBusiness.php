<?php

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Experience\Controllers\MailboxWorkspaceController;
use App\Modules\Identity\Experience\Controllers\SupportMailTriageController;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Orders\Application\MailOrderLinks;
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

    public function perform(User $actor, string $nativeId, string $object, array $payload): Response
    {
        [$account,$message,$folder] = $this->reader->exact($actor, $nativeId);
        $m = $account['id'];
        abort_unless(self::allowed($actor, $m) && $folder === 'inbox', 403);
        abort_unless(DB::table('support_mail_index')->where('id', $message)->where('direction', 'inbox')->exists(), 404);
        // Canonical read, including current source grant. No stale/guessable native ID.
        $this->reader->detail($actor, $nativeId);
        $op = $payload['op'] ?? null;
        if ($object === 'orders') {
            abort_unless($actor->can('orders.view'), 403);
            if ($op === 'recommend') {
                $mail = $this->reader->json($this->workspace->message($this->reader->request($actor, $m), $m, $message));

                return response()->json(['orders' => $this->orders->run($actor, $m, $message, ['op' => 'recommend'], true, $mail)]);
            }
            if (in_array($op, ['add', 'remove'], true)) {
                abort_unless($actor->hasPermission('customers.operate'), 403);
            }

            return $this->triage->order($this->reader->request($actor, $m, $payload), $message, $this->orders);
        }
        abort_unless($object === 'tickets', 404);
        if (! in_array($op, ['list', 'search', 'search_orders', 'preview'], true)) {
            abort_unless($actor->hasPermission('customers.operate'), 403);
        }

        return $this->triage->ticket($this->reader->request($actor,$m,$payload),$message,$this->tickets);
    }
}
