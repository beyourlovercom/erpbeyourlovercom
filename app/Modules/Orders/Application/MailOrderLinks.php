<?php

namespace App\Modules\Orders\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Support\Facades\DB;

final class MailOrderLinks
{
    public function run(User $user, string $mailbox, string $message, array $input, bool $customerOnly = false, ?array $verifiedMail = null): array
    {
        abort_unless($user->can('orders.view'), 403);
        $orders = Order::query()->whereNull('archived_at')->whereNull('fulfillment_parent_id')
            ->whereIn('order_kind', $customerOnly ? [OrderKind::Customer->value] : [OrderKind::Customer->value, OrderKind::KolFulfillment->value])
            ->whereNotNull('external_order_number')->where('external_order_number', '<>', '')
            ->where(KolOrderAccessScope::scopeFilters($user, []))->with('customer:id,name');
        $scope = compact('mailbox', 'message') + ['object_type' => 'order'];
        $links = DB::table('mail_business_links')->where($scope)->whereNull('removed_at');
        $op = $input['op'];
        if ($op === 'recommend') {
            // Trusted source is the same mailbox-authorized read already required by this route.
            // Recommendations never mutate links, and both criteria are exact and bounded.
            $from = trim((string) ($verifiedMail['from'] ?? ''));
            if (preg_match('/^[^<>]*<([^<>]+)>$/D', $from, $matched)) $from = trim($matched[1]);
            if (!filter_var($from, FILTER_VALIDATE_EMAIL)) return [];
            $email = mb_strtolower($from);
            $text = mb_substr((string) ($verifiedMail['subject'] ?? '')."\n".(string) ($verifiedMail['text'] ?? ''), 0, 64000);
            preg_match_all('/(?<![\pL\pN])(?:#)?([0-9]{4,12})(?![\pL\pN])/u', $text, $numbers);
            $tokens = array_slice(array_values(array_unique($numbers[1] ?? [])), 0, 20);
            if (!$tokens) return [];
            $orders->where(fn ($q) => $q
                    ->whereHas('customer', fn ($c) => $c->whereRaw('LOWER(email) = ?', [$email]))
                    ->orWhereHas('address', fn ($a) => $a->whereRaw('LOWER(email) = ?', [$email])))
                ->where(function ($q) use ($tokens) {
                    foreach ($tokens as $token) {
                        $q->orWhere('external_order_number', $token)
                            ->orWhereRaw("external_order_number LIKE ?", ['%-'.$token])
                            ->orWhereRaw("external_order_number LIKE ?", [$token.'-%'])
                            ->orWhereRaw("external_order_number LIKE ?", ['%-'.$token.'-%']);
                    }
                })->whereNotIn('id', (clone $links)->select('object_id'))->limit(20);
        } elseif ($op === 'search') {
            // Keep the existing linkable parent-order scope. Match literal fragments
            // across the public number, both email sources and actual shipment history.
            $term = ltrim(trim((string) $input['query']), '#');
            abort_if(trim($term) === '', 422, '请输入邮箱、订单号或物流单号。');
            $term = mb_strtolower(trim($term));
            $like = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $tracking = static fn ($q) => $q->whereRaw("LOWER(tracking_number) LIKE ? ESCAPE '!'", [$like]);
            $orders->where(fn ($q) => $q
                ->whereRaw("LOWER(external_order_number) LIKE ? ESCAPE '!'", [$like])
                ->orWhereHas('customer', fn ($c) => $c
                    ->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("LOWER(email) LIKE ? ESCAPE '!'", [$like]))
                ->orWhereHas('address', fn ($a) => $a->whereRaw("LOWER(email) LIKE ? ESCAPE '!'", [$like]))
                ->orWhereHas('shipment', $tracking)
                ->orWhereHas('shipmentAttempts', $tracking)
                ->orWhereHas('fulfillmentChildren', fn ($c) => $c
                    ->whereNull('archived_at')->where(KolOrderAccessScope::scopeFilters($user, []))
                    ->where(fn ($child) => $child->whereHas('shipment', $tracking)
                        ->orWhereHas('shipmentAttempts', $tracking))))
                ->orderByRaw('CASE WHEN LOWER(external_order_number) = ? THEN 0 ELSE 1 END', [$term])
                ->limit(20);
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
        return $orders->latest('order_date')->orderByDesc('id')->get()->map(function (Order $order) use ($user, $op) {
            KolOrderAccessScope::authorize($user, $order);
            return ['id' => $order->id, 'number' => $order->external_order_number,
                'customer' => $order->customer?->name, 'date' => $order->order_date?->format('Y-m-d'),
                'status' => $order->order_status->value, 'url' => route('orders.show', $order)] + ($op === 'recommend' ? ['match' => 'exact_order_and_sender'] : []);
        })->all();
    }
}
