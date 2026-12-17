<?php

namespace App\Modules\Support\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Support\Infrastructure\Models\SupportTicket;
use Illuminate\Support\Facades\DB;

/** Associates projected Support mail without editing or exposing email on tickets. */
final class SupportMailTicketLinks
{
    /** Caller authorizes exact Vita and locks the mail index row with a revision check. */
    public function run(User $user, string $mailbox, string $message, array $input): array
    {
        abort_unless($user->hasPermission('customers.view'), 403);
        $targets = SupportTicket::query()->whereHas('customer')->with('customer:id,name,customer_number');
        $scope = compact('mailbox', 'message') + ['object_type' => 'support_ticket'];
        $links = DB::table('mail_business_links')->where($scope)->whereNull('removed_at');
        $op = $input['op'];
        if ($op === 'search') {
            $term = trim($input['query']);
            if ($term === '') {
                return [];
            }
            $number = preg_match('/^(?:TKT-)?([0-9]{1,14})$/iD', $term, $match) ? (int) $match[1] : null;
            $like = '%'.$term.'%';
            $targets->where(function ($query) use ($number, $like) {
                if ($number !== null) {
                    $query->whereKey($number);
                }
                $query->orWhereHas('customer', fn ($customer) => $customer->where('name', 'like', $like)
                    ->orWhere('customer_number', 'like', $like));
            })->limit(20);
        } else {
            if (in_array($op, ['add', 'remove'], true)) {
                abort_unless($user->hasPermission('customers.operate'), 403);
                $ids = $input['ids'];
                $selected = (clone $targets)->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
                abort_unless($selected->count() === count($ids), 404);
                foreach ($selected as $ticket) {
                    $link = (clone $links)->where('object_id', $ticket->id);
                    if ($op === 'remove') {
                        $link->update(['removed_by' => $user->id, 'removed_at' => now()]);
                    } elseif (!$link->exists()) {
                        DB::table('mail_business_links')->insert($scope + [
                            'object_id' => $ticket->id, 'actor_id' => $user->id, 'linked_at' => now(),
                        ]);
                    }
                }
            }
            $targets->whereIn('id', $links->select('object_id'));
        }
        return $targets->orderByDesc('id')->get()->map(fn (SupportTicket $ticket) => [
            'id' => $ticket->id,
            'number' => $ticket->ticket_number,
            'customer' => $ticket->customer->name,
            'date' => $ticket->opened_at?->format('Y-m-d'),
            'status' => $ticket->status,
            'url' => route('customers.support-tickets.show', [$ticket->customer_id, $ticket->id]),
        ])->all();
    }
}
