<?php

namespace App\Modules\Orders\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Support\Facades\DB;

final class MailOrderLinks
{
    public function run(User $user, string $mailbox, string $message, array $input, bool $customerOnly = false): array
    {
        abort_unless($user->can('orders.view'), 403);
        $orders = Order::query()->whereNull('archived_at')->whereNull('fulfillment_parent_id')
            ->whereIn('order_kind', $customerOnly ? [OrderKind::Customer->value] : [OrderKind::Customer->value, OrderKind::KolFulfillment->value])
            ->whereNotNull('external_order_number')->where('external_order_number', '<>', '')
            ->where(KolOrderAccessScope::scopeFilters($user, []))->with('customer:id,name');
        $scope = compact('mailbox', 'message') + ['object_type' => 'order'];
        $links = DB::table('mail_business_links')->where($scope)->whereNull('removed_at');
        $op = $input['op'];
        if ($op === 'search') {
            $like = '%'.trim($input['query']).'%';
            $orders->where(fn ($q) => $q->where('external_order_number', 'like', $like)
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like)))->limit(20);
        } else {
            if (in_array($op, ['add', 'remove'], true)) {
                DB::transaction(function () use ($orders, $input, $links, $scope, $user, $op) {
                    $ids = $input['ids'];
                    $targets = (clone $orders)->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
                    abort_unless($targets->count() === count($ids), 403);
                    foreach ($targets as $target) {
                        KolOrderAccessScope::authorize($user, $target);
                        $link = (clone $links)->where('object_id', $target->id);
                        if ($op === 'remove') {
                            $link->update(['removed_by' => $user->id, 'removed_at' => now()]);
                        } elseif (!$link->exists()) {
                            DB::table('mail_business_links')->insert($scope + [
                                'object_id' => $target->id, 'actor_id' => $user->id, 'linked_at' => now(),
                            ]);
                        }
                    }
                });
            }
            $orders->whereIn('id', $links->select('object_id'));
        }
        return $orders->latest('order_date')->get()->map(function (Order $order) use ($user) {
            KolOrderAccessScope::authorize($user, $order);
            return ['id' => $order->id, 'number' => $order->external_order_number,
                'customer' => $order->customer?->name, 'date' => $order->order_date?->format('Y-m-d'),
                'status' => $order->order_status->value, 'url' => route('orders.show', $order)];
        })->all();
    }
}
