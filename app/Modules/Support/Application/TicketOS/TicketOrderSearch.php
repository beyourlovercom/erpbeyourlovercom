<?php

namespace App\Modules\Support\Application\TicketOS;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Orders\Application\KolOrderAccessScope;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class TicketOrderSearch
{
    public static function visible(User $actor): Builder
    {
        return Order::query()->where(KolOrderAccessScope::scopeFilters($actor, []))
            ->where(fn ($q) => $q->where(fn ($root) => $root->whereNull('fulfillment_parent_id')->where('order_kind', 'customer'))
                ->orWhereHas('fulfillmentParent', fn ($root) => $root->where('order_kind', 'customer')
                    ->when(!$actor->can('system.permissions.manage'), fn ($x) => $x->whereNull('archived_at'))))
            ->when(!$actor->can('system.permissions.manage'), fn ($q) => $q->whereNull('archived_at'));
    }

    public static function family(Builder $orders): Builder
    {
        return $orders->selectRaw('COALESCE(fulfillment_parent_id, id)');
    }

    public static function number(Order $order): string
    {
        return (string) ($order->external_order_number ?: ($order->erp_order_id ?: $order->internal_order_number));
    }

    public static function matching(Builder $orders, string $term, bool $contact = false): Builder
    {
        $term = mb_strtolower(ltrim(trim($term), '#'));
        $like = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        return $orders->where(function ($q) use ($like, $contact) {
            foreach (['external_order_number','erp_order_id','internal_order_number'] as $col) {
                $q->orWhereRaw("LOWER($col) LIKE ? ESCAPE '!'", [$like]);
            }
            if ($contact) {
                $tracking = fn ($s) => $s->whereRaw("LOWER(tracking_number) LIKE ? ESCAPE '!'", [$like]);
                $q->orWhereHas('customer', fn ($c) => $c->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("LOWER(email) LIKE ? ESCAPE '!'", [$like]))
                    ->orWhereHas('address', fn ($a) => $a->whereRaw("LOWER(email) LIKE ? ESCAPE '!'", [$like]))
                    ->orWhereHas('shipment', $tracking)->orWhereHas('shipmentAttempts', $tracking);
            }
        });
    }

    public static function linkedTickets(User $actor, Builder $family)
    {
        return DB::table('support_ticket_order_links')->whereIn('order_id',
            self::visible($actor)->whereIn(DB::raw('COALESCE(fulfillment_parent_id, id)'), self::family($family))->select('id'))
            ->select('support_ticket_id');
    }

    public static function candidates(User $actor, string $term, bool $includeChildren = false): array
    {
        abort_if(mb_strlen(ltrim(trim($term), '#')) < 3, 422, '请输入至少3个字符。');
        $matches = self::matching(self::visible($actor), $term, true);
        return self::visible($actor)->when(!$includeChildren,fn($q)=>$q->whereNull('fulfillment_parent_id'))->whereNull('archived_at')
            ->whereIn(DB::raw('COALESCE(fulfillment_parent_id, id)'), self::family($matches))->with('customer:id,name')
            ->latest('order_date')->orderByDesc('id')->limit(20)->get()
            ->map(fn (Order $o) => ['id'=>(int)$o->id,'number'=>self::number($o),'customer'=>$o->customer?->name,
                'date'=>$o->order_date?->format('Y-m-d'),'status'=>$o->order_status->value])->values()->all();
    }
}
