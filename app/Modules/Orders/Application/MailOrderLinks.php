<?php

namespace App\Modules\Orders\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Support\Facades\DB;

final class MailOrderLinks
{
    public function run(User $user, string $mailbox, string $message, array $input, bool $customerOnly = false, ?array $verifiedMail = null, bool $nativeRankedUnion = false): array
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
            if ($nativeRankedUnion) {
                return $this->recommend($orders, $links, $user, $verifiedMail ?? []);
            }
            // Frozen legacy endpoint deliberately keeps its original AND semantics.
            // Trusted source is the same mailbox-authorized read already required by this route.
            // Recommendations never mutate links, and both criteria are exact and bounded.
            $from = trim((string) ($verifiedMail['from'] ?? ''));
            if (preg_match('/^[^<>]*<([^<>]+)>$/D', $from, $matched)) {
                $from = trim($matched[1]);
            }
            if (! filter_var($from, FILTER_VALIDATE_EMAIL)) {
                return [];
            }
            $email = mb_strtolower($from);
            $text = mb_substr((string) ($verifiedMail['subject'] ?? '')."\n".(string) ($verifiedMail['text'] ?? ''), 0, 64000);
            preg_match_all('/(?<![\pL\pN])(?:#)?([0-9]{4,12})(?![\pL\pN])/u', $text, $numbers);
            $tokens = array_slice(array_values(array_unique($numbers[1] ?? [])), 0, 20);
            if (! $tokens) {
                return [];
            }
            $orders->where(fn ($q) => $q
                ->whereHas('customer', fn ($c) => $c->whereRaw('LOWER(email) = ?', [$email]))
                ->orWhereHas('address', fn ($a) => $a->whereRaw('LOWER(email) = ?', [$email])))
                ->where(function ($q) use ($tokens) {
                    foreach ($tokens as $token) {
                        $q->orWhere('external_order_number', $token)
                            ->orWhereRaw('external_order_number LIKE ?', ['%-'.$token])
                            ->orWhereRaw('external_order_number LIKE ?', [$token.'-%'])
                            ->orWhereRaw('external_order_number LIKE ?', ['%-'.$token.'-%']);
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
                        } elseif (! $link->exists()) {
                            DB::table('mail_business_links')->insert($scope + [
                                'object_id' => $target->id, 'actor_id' => $user->id, 'linked_at' => now(),
                            ]);
                        }
                    }
                });
            }
            $orders->whereIn('id', $links->select('object_id'));
        }

        return $orders->latest('order_date')->orderByDesc('id')->get()->map(fn (Order $order) => $this->project($order, $user, $op === 'recommend' ? 'exact_order_and_sender' : null))->all();
    }

    private function project(Order $order, User $user, ?string $match = null): array
    {
        KolOrderAccessScope::authorize($user, $order);

        return ['id' => $order->id, 'number' => $order->external_order_number,
            'customer' => $order->customer?->name, 'date' => $order->order_date?->format('Y-m-d'),
            'status' => $order->order_status->value, 'url' => route('orders.show', $order)] + ($match === null ? [] : ['match' => $match]);
    }

    /** Exact source subject and sender are independent evidence. Return a
     * bounded union in rank order, never mutate or authorize outside the
     * existing customer/root-order scope. Internal notifications may use
     * company addresses; do not suggest all orders sharing that address. */
    private function recommend($orders, $links, User $user, array $mail): array
    {
        $from = trim((string) ($mail['from'] ?? ''));
        if (preg_match('/^[^<>]*<([^<>]+)>$/D', $from, $matched)) {
            $from = trim($matched[1]);
        }
        $email = filter_var($from, FILTER_VALIDATE_EMAIL) ? mb_strtolower($from) : null;
        $domain = $email === null ? '' : substr(strrchr($email, '@'), 1);
        if ($domain === 'beyourlover.com' || str_ends_with($domain, '.beyourlover.com')) {
            $email = null;
        }
        // Title, not arbitrary tracking numbers, prices or SKU digits in body.
        $subject = mb_substr((string) ($mail['subject'] ?? ''), 0, 1000);
        preg_match_all('/(?<![\pL\pN])#?([a-z0-9]+(?:-[a-z0-9]+){0,4})(?![\pL\pN])/iu', $subject, $parts);
        $full = [];
        $numbers = [];
        foreach (array_slice($parts[1] ?? [], 0, 100) as $part) {
            if (strlen($part) > 80 || ! preg_match_all('/(?:^|-)[ck]?([0-9]{4,12})(?=-|$)/i', $part, $digits)) {
                continue;
            }
            $full[] = strtolower($part);
            // A prefixed multi-segment number such as 007-0910-40414 uses
            // the longest significant numeric segment (last on a tie).
            $best = '';
            foreach ($digits[1] as $digit) {
                if (strlen($digit) >= strlen($best)) {
                    $best = $digit;
                }
            }
            $numbers[] = $best;
        }
        $full = array_slice(array_values(array_unique($full)), 0, 20);
        $numbers = array_slice(array_values(array_unique($numbers)), 0, 20);
        if (! $numbers && $email === null) {
            return [];
        }
        $base = (clone $orders)->whereNotIn('id', (clone $links)->select('object_id'));
        $numberFilter = static function ($q) use ($full, $numbers) {
            if ($full) {
                $q->whereIn(DB::raw('LOWER(external_order_number)'), $full);
            }
            foreach ($numbers as $token) {
                foreach (['', 'c', 'k'] as $prefix) {
                    $value = $prefix.$token;
                    $q->orWhereRaw('LOWER(external_order_number) = ?', [$value])
                        ->orWhereRaw('LOWER(external_order_number) LIKE ?', [$value.'-%'])
                        ->orWhereRaw('LOWER(external_order_number) LIKE ?', ['%-'.$value])
                        ->orWhereRaw('LOWER(external_order_number) LIKE ?', ['%-'.$value.'-%']);
                }
            }
        };
        $emailFilter = static fn ($q) => $q->whereHas('customer', fn ($c) => $c->whereRaw('LOWER(email) = ?', [$email]))
            ->orWhereHas('address', fn ($a) => $a->whereRaw('LOWER(email) = ?', [$email]));
        $result = [];
        $seen = [];
        $append = function ($query, string $match, bool $rankExact) use (&$result, &$seen, $full, $user) {
            if (count($result) >= 20) {
                return;
            }
            $query->whereNotIn('id', $seen);
            if ($rankExact && $full) {
                $query->orderByRaw('CASE WHEN LOWER(external_order_number) IN ('.implode(',', array_fill(0, count($full), '?')).') THEN 0 ELSE 1 END', $full);
            }
            foreach ($query->latest('order_date')->orderByDesc('id')->limit(20 - count($result))->get() as $order) {
                $seen[] = $order->id;
                $result[] = $this->project($order, $user, $match);
            }
        };
        if ($numbers && $email !== null) {
            $append((clone $base)->where($numberFilter)->where($emailFilter), 'exact_order_and_sender', true);
        }
        if ($numbers) {
            $append((clone $base)->where($numberFilter), 'exact_order_number', true);
        }
        if ($email !== null) {
            $append((clone $base)->where($emailFilter), 'exact_sender_email', false);
        }

        return $result;
    }
}
