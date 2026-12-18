<?php

namespace App\Modules\Support\Application;

use App\Modules\Identity\Application\SupportTriageAccess;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Support\Application\TicketOS\TicketWorkbenchAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Read-only projection of active links to the existing Support inbox index. */
final class SupportMailTimeline
{
    public function availableTo(User $actor): bool
    {
        return config('ticket_os.support_mail_integration_enabled')
            && TicketWorkbenchAccess::allows($actor)
            && SupportTriageAccess::allows($actor)
            && Schema::hasTable('support_mail_index')
            && Schema::hasTable('mail_business_links');
    }

    private function active(string $mailbox): Builder
    {
        return DB::table('mail_business_links as links')
            ->join('support_mail_index as mail', 'mail.id', '=', 'links.message')
            ->where('links.mailbox', $mailbox)->where('links.object_type', 'support_ticket')
            ->whereNull('links.removed_at')->where('mail.direction', 'inbox');
    }

    public function viewableTicketIds(User $actor, array $ids): array
    {
        if ($ids === [] || !$this->availableTo($actor) || !Schema::hasTable('support_ticket_order_links')) return [];
        $links = DB::table('support_ticket_order_links')->whereIn('support_ticket_id', $ids)
            ->get(['support_ticket_id', 'order_id'])->groupBy('support_ticket_id');
        $orders = Order::query()->with('fulfillmentParent')->whereIn('id', $links->flatten(1)->pluck('order_id')->unique())
            ->get()->keyBy('id');
        return $links->filter(fn ($group) => $group->every(fn ($link) => isset($orders[$link->order_id])
            && TicketWorkbenchAccess::orderAllowed($actor, $orders[$link->order_id])))
            ->keys()->map(fn ($id) => (int) $id)->all();
    }

    public function counts(User $actor, string $mailbox, array $tickets): array
    {
        if ($tickets === [] || !$this->availableTo($actor) || $mailbox !== SupportTriageAccess::mailbox()) return [];
        return $this->active($mailbox)->whereIn('links.object_id', $tickets)->groupBy('links.object_id')
            ->selectRaw('links.object_id, count(distinct mail.id) as count')->pluck('count', 'object_id')->all();
    }

    public function detail(User $actor, int $ticket, bool $hasVisibleOrder): ?array
    {
        if (!$hasVisibleOrder || !$this->availableTo($actor)) return null;
        $mailbox = SupportTriageAccess::mailbox();
        $query = $this->active($mailbox)->where('links.object_id', $ticket);
        return [
            'total' => (clone $query)->distinct()->count('mail.id'),
            'entries' => $query->select(['mail.id', 'mail.subject', 'mail.received_at', 'mail.direction'])
                ->distinct()->orderByDesc('mail.received_at')->orderByDesc('mail.id')->limit(50)
                ->get()->map(fn ($row) => ['id' => $row->id, 'subject' => $row->subject,
                    'receivedAt' => (int) $row->received_at, 'direction' => $row->direction])->all(),
        ];
    }
}

