<?php

namespace App\Modules\B2b\Application\Wallet;

use App\Models\User;
use App\Modules\B2b\Application\PriceBookService;
use App\Modules\Finance\Application\ShipmentFreightEvidenceReader;
use App\Modules\Orders\Application\OrderService;
use App\Modules\Orders\Application\OrderStatus;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class DropshippingWallet
{
    public function __construct(private readonly PriceBookService $prices, private readonly OrderService $orders, private readonly ShipmentFreightEvidenceReader $freight) {}

    public static function cents(string $value): int
    {
        if (! preg_match('/^\d{1,8}(?:\.\d{1,4})?$/D', $value)) {
            throw ValidationException::withMessages(['amount' => '金额格式无效。']);
        }

        // Round positive warehouse evidence to cents; no floating point arithmetic.
        return (int) bcmul(bcadd($value, '0.005', 2), '100', 0);
    }

    private function account(int $id): object
    {
        return DB::table('b2b_wallet_accounts')->where('id', $id)->lockForUpdate()->first() ?? abort(404);
    }

    private function bookForCompany(int $company): object
    {
        return DB::table('b2b_price_books')->where('kind', 'dealer')->where('company_id', $company)->first() ?? abort(404);
    }

    private function finance(User $actor): void
    {
        abort_unless($actor->is_active && $actor->can('b2b.wallet.finance') && $actor->can('accounting.view'), 403);
    }

    private function view(User $actor, object $book): void
    {
        abort_unless($actor->is_active && ($this->prices->canView($actor, $book) || ($actor->can('b2b.wallet.finance') && $actor->can('accounting.view'))), 403);
        abort_unless($book->kind === 'dealer' && $this->prices->available($book), 404);
    }

    public function open(User $actor, int $bookId): int
    {
        $this->finance($actor);
        abort_unless(config('b2b_wallet.enabled') && (app()->environment('testing') || config('b2b_wallet.dispatch_enabled')), 409, '预存款尚未启用。');

        return DB::transaction(function () use ($actor, $bookId) {
            $book = DB::table('b2b_price_books')->where('id', $bookId)->lockForUpdate()->first() ?? abort(404);
            $this->view($actor, $book);
            $rev = $this->prices->revision($book);
            abort_unless($rev && ($rev->payload['policy']['price_mode'] ?? null) === 'dropshipping' && ($rev->payload['currency'] ?? null) === 'USD', 422, '需要已发布的 USD 代发报价。');
            $existing = DB::table('b2b_wallet_accounts')->where('company_id', $book->company_id)->first();
            if ($existing) {
                return (int) $existing->id;
            }

            return DB::table('b2b_wallet_accounts')->insertGetId(['company_id' => $book->company_id, 'currency' => 'USD', 'opened_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
        }, 3);
    }

    private function balances(int $account, bool $locked = true): array
    {
        $entries = DB::table('b2b_wallet_entries')->where('account_id', $account);
        $holds = DB::table('b2b_wallet_orders')->where('account_id', $account)->where('state', 'reserved');
        // Current locking reads inside a transaction, including MySQL REPEATABLE READ.
        $posted = $locked ? (int) $entries->lockForUpdate()->get(['amount_cents'])->sum('amount_cents') : (int) $entries->sum('amount_cents');
        $held = $locked ? (int) $holds->lockForUpdate()->get(['reserved_cents'])->sum('reserved_cents') : (int) $holds->sum('reserved_cents');

        return ['posted_cents' => $posted, 'reserved_cents' => $held, 'available_cents' => $posted - $held];
    }

    public function summary(User $actor, int $bookId): array
    {
        $book = $this->prices->book($bookId);
        $this->view($actor, $book);

        return DB::transaction(function () use ($book, $actor) {
            $a = DB::table('b2b_wallet_accounts')->where('company_id', $book->company_id)->lockForUpdate()->first();
            if (! $a) {
                return ['account' => null, 'balances' => null, 'entries' => [], 'orders' => []];
            }
            $columns = ['id', 'kind', 'amount_cents', 'wallet_order_id', 'created_at'];
            if ($actor->can('b2b.wallet.finance') && $actor->can('accounting.view')) {
                $columns = [...$columns, 'actor_id', 'evidence'];
            }
            $entries = DB::table('b2b_wallet_entries')->where('account_id', $a->id)->orderByDesc('id')->limit(100)->get($columns)->map(function ($r) {
                if (isset($r->evidence)) {
                    $r->evidence = json_decode($r->evidence, true, flags: JSON_THROW_ON_ERROR);
                }

                return $r;
            });
            $orders = DB::table('b2b_wallet_orders as w')->join('orders as o', 'o.id', '=', 'w.order_id')->where('w.account_id', $a->id)->orderByDesc('w.id')->limit(100)->get(['w.id', 'w.order_id', 'o.erp_order_id', 'w.state', 'w.quantity', 'w.product_cents', 'w.freight_cents', 'w.freight_source', 'w.reserved_cents', 'w.created_at']);

            return ['account' => ['id' => $a->id, 'currency' => $a->currency], 'balances' => $this->balances((int) $a->id), 'entries' => $entries, 'orders' => $orders];
        });
    }

    private function entry(int $account, ?int $order, string $kind, int $amount, string $key, array $evidence, ?int $actor): int
    {
        return DB::table('b2b_wallet_entries')->insertGetId(['account_id' => $account, 'wallet_order_id' => $order, 'kind' => $kind, 'amount_cents' => $amount, 'event_key' => hash('sha256', $key), 'evidence' => json_encode($evidence, JSON_THROW_ON_ERROR), 'actor_id' => $actor, 'created_at' => now('UTC')]);
    }

    /** Bank receipt is a financial fact, not a payment provider call. Global duplicate reference guard. */
    public function recharge(User $actor, int $account, string $amount, string $bankAccount, string $reference, string $receivedOn, string $note): int
    {
        $this->finance($actor);
        abort_unless(config('b2b_wallet.enabled') && (app()->environment('testing') || config('b2b_wallet.dispatch_enabled')), 409, '预存款尚未启用。');
        abort_unless(preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $amount), 422);
        $cents = self::cents($amount);
        $bankAccount = strtoupper(trim($bankAccount));
        $reference = strtoupper(trim($reference));
        abort_unless($cents > 0 && $cents <= 100000000 && preg_match('/^[A-Z0-9._-]{1,60}$/D', $bankAccount) && preg_match('/^[A-Z0-9._-]{1,128}$/D', $reference) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $receivedOn) && $receivedOn <= now('UTC')->format('Y-m-d') && checkdate((int) substr($receivedOn, 5, 2), (int) substr($receivedOn, 8, 2), (int) substr($receivedOn, 0, 4)) && trim($note) !== '' && mb_strlen($note) <= 500, 422, '请确认实际到账金额、日期、银行流水及凭证说明。');
        $key = 'bank:'.$bankAccount.':'.$reference;

        return DB::transaction(function () use ($actor, $account, $cents, $bankAccount, $reference, $receivedOn, $note, $key) {
            $a = $this->account($account);
            $this->view($actor, $this->bookForCompany((int) $a->company_id));
            $old = DB::table('b2b_wallet_entries')->where('event_key', hash('sha256', $key))->lockForUpdate()->first();
            if ($old) {
                $e = json_decode($old->evidence, true, flags: JSON_THROW_ON_ERROR);
                abort_unless((int) $old->account_id === $account && (int) $old->amount_cents === $cents && $e['received_on'] === $receivedOn, 409, '该银行流水已经登记，禁止重复充值。');

                return (int) $old->id;
            }

            $entry = $this->entry($account, null, 'recharge', $cents, $key, ['bank_account_code' => $bankAccount, 'bank_reference' => $reference, 'received_on' => $receivedOn, 'note' => $note], $actor->id);
            $this->resumeWaiting($account);

            return $entry;
        }, 3);
    }

    /** Account already locked. Restore funding eligibility only; never submit a shipment. */
    private function resumeWaiting(int $account): void
    {
        $available = $this->balances($account)['available_cents'];
        $waiting = DB::table('b2b_wallet_orders')->where('account_id', $account)->where('state', 'waiting')->orderBy('id')->lockForUpdate()->get();
        foreach ($waiting as $w) {
            $order = Order::query()->whereKey($w->order_id)->lockForUpdate()->first();
            if (! $order || $order->order_status !== OrderStatus::PendingShipment || ! $this->exactItems($w, $order) || $order->shipment()->exists() || $order->fulfillmentChildren()->withTrashed()->exists()) {
                continue;
            }
            $need = (int) $w->product_cents + (int) $w->freight_cents;
            if ($available < $need) {
                break;
            }
            DB::table('b2b_wallet_orders')->where('id', $w->id)->update(['state' => 'reserved', 'reserved_cents' => $need, 'updated_at' => now()]);
            $available -= $need;
        }
    }

    /** Private foundation: order creation remains unexposed until all outbound guards are certified. */
    public function createOrder(User $actor, int $bookId, array $address, array $requested, string $externalReference): object
    {
        abort_unless(config('b2b_wallet.enabled') && (app()->environment('testing') || config('b2b_wallet.dispatch_enabled')) && $actor->is_active, 409, '代发账户订单功能未启用。');

        return DB::transaction(function () use ($actor, $bookId, $address, $requested, $externalReference) {
            // Lock current published standard and dealer revisions while freezing prices.
            $standard = DB::table('b2b_price_books')->where('kind', 'standard')->lockForUpdate()->firstOrFail();
            $book = DB::table('b2b_price_books')->where('id', $bookId)->lockForUpdate()->first() ?? abort(404);
            abort_unless($this->prices->canEdit($actor, $book) && $book->kind === 'dealer', 403);
            $rev = $this->prices->revision($book);
            abort_unless($rev && ($rev->payload['policy']['price_mode'] ?? null) === 'dropshipping' && ($rev->payload['currency'] ?? null) === 'USD', 422, '未发布 USD 代发报价。');
            $account = DB::table('b2b_wallet_accounts')->where('company_id', $book->company_id)->lockForUpdate()->first() ?? abort(409, '请财务先开通预存账户。');
            $payload = $this->prices->effectivePayload($book, $rev);
            $rows = collect($payload['rows'])->keyBy('product_id');
            abort_unless(count($requested) > 0 && count($requested) <= 50 && preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $externalReference), 422);
            $external = 'DS-'.$account->id.'-'.$externalReference;
            abort_if(Order::withTrashed()->where('external_order_number', $external)->exists(), 409, '客户订单号已存在。');
            $lines = [];
            $goods = 0;
            $qty = 0;
            foreach ($requested as $r) {
                $id = filter_var($r['product_id'] ?? null, FILTER_VALIDATE_INT);
                $n = filter_var($r['quantity'] ?? null, FILTER_VALIDATE_INT);
                $p = $rows->get($id);
                abort_unless($p && $n >= 1 && $n <= 1000 && ! isset($lines[$id]), 422, '商品不在已发布报价内或数量无效。');
                $price = self::cents((string) $p['unit_price']);
                abort_unless($price > 0, 422);
                $qty += $n;
                $goods += $n * $price;
                $lines[$id] = ['product_id' => $id, 'sku' => $p['sku'], 'quantity' => $n, 'unit_price' => $p['unit_price'], 'unit_cents' => $price, 'standard_revision_id' => (int) $standard->published_revision_id];
            }
            abort_unless($qty <= 1000 && $goods <= 100000000, 422);
            $fields = array_intersect_key($address, array_flip(['recipient_name', 'phone', 'email', 'country', 'province_state', 'city', 'address_line_1', 'address_line_2', 'postal_code', 'recipient_customs_id']));
            foreach (['recipient_name', 'phone', 'country', 'province_state', 'city', 'address_line_1', 'postal_code'] as $k) {
                abort_unless(is_string($fields[$k] ?? null) && trim($fields[$k]) !== '', 422, '收件地址不完整。');
            }
            $order = $this->orders->create([...$fields, 'external_order_number' => $external, 'order_date' => now()->toDateString(), 'source_type' => 'manual', 'order_kind' => 'customer', 'currency' => 'USD', 'owner_id' => $actor->id], array_map(fn ($r) => array_intersect_key($r, array_flip(['product_id', 'quantity', 'unit_price'])), array_values($lines)), $actor);
            $estimate = $qty * 1200;
            $hold = $goods + $estimate;
            $available = $this->balances((int) $account->id)['available_cents'];
            $id = DB::table('b2b_wallet_orders')->insertGetId(['account_id' => $account->id, 'order_id' => $order->id, 'book_revision_id' => $rev->id, 'price_snapshot' => json_encode(array_values($lines), JSON_THROW_ON_ERROR), 'product_cents' => $goods, 'quantity' => $qty, 'freight_cents' => $estimate, 'freight_source' => 'estimated', 'reserved_cents' => $available >= $hold ? $hold : 0, 'state' => $available >= $hold ? 'reserved' : 'waiting', 'created_at' => now(), 'updated_at' => now()]);

            return DB::table('b2b_wallet_orders')->where('id', $id)->first();
        }, 3);
    }

    private function lockedOrder(int $id): array
    {
        $pointer = DB::table('b2b_wallet_orders')->where('id', $id)->first() ?? abort(404);
        $a = $this->account((int) $pointer->account_id);
        $w = DB::table('b2b_wallet_orders')->where('id', $id)->lockForUpdate()->firstOrFail();
        $o = Order::query()->whereKey($w->order_id)->lockForUpdate()->firstOrFail();

        return [$a, $w, $o];
    }

    private function exactItems(object $w, Order $o): bool
    {
        $expected = collect(json_decode($w->price_snapshot, true, flags: JSON_THROW_ON_ERROR))->map(fn ($r) => [(int) $r['product_id'], $r['sku'], (int) $r['quantity'], (int) $r['unit_cents']])->sortBy(fn ($r) => $r[0])->values()->all();
        $actual = $o->items()->get()->map(fn ($r) => [(int) $r->product_id, $r->sku, (int) $r->quantity, self::cents((string) $r->unit_price)])->sortBy(fn ($r) => $r[0])->values()->all();

        return $o->currency === 'USD' && $expected === $actual;
    }

    public function reserve(User $actor, int $id): array
    {
        abort_unless(config('b2b_wallet.enabled') && (app()->environment('testing') || config('b2b_wallet.dispatch_enabled')) && $actor->is_active, 409);

        return DB::transaction(function () use ($actor, $id) {
            [$a,$w,$o] = $this->lockedOrder($id);
            abort_unless($this->prices->canEdit($actor, $this->bookForCompany((int) $a->company_id)), 403);
            abort_unless(in_array($w->state, ['waiting', 'reserved'], true) && $o->order_status === OrderStatus::PendingShipment && $this->exactItems($w, $o), 409);
            if ($w->state === 'reserved') {
                return ['reserved' => true, ...$this->balances((int) $a->id)];
            }
            $need = (int) $w->product_cents + (int) $w->freight_cents;
            $ok = $this->balances((int) $a->id)['available_cents'] + (int) $w->reserved_cents >= $need;
            DB::table('b2b_wallet_orders')->where('id', $id)->update(['state' => $ok ? 'reserved' : 'waiting', 'reserved_cents' => $ok ? $need : 0, 'updated_at' => now()]);

            return ['reserved' => $ok, ...$this->balances((int) $a->id)];
        }, 3);
    }

    /** Read gate; must not modify funds or make provider calls. Split/replacement not yet certified. */
    public function dispatchDecision(Order $o): ?array
    {
        $root = $o->fulfillment_parent_id ?? $o->id;
        $w = DB::table('b2b_wallet_orders')->where('order_id', $root)->first();
        if (! $w) {
            return null;
        }
        $a = DB::table('b2b_wallet_accounts')->where('id', $w->account_id)->first();
        $ok = config('b2b_wallet.enabled') && config('b2b_wallet.dispatch_enabled') && $a && $o->fulfillment_parent_id === null && $w->state === 'reserved' && (int) $w->reserved_cents === (int) $w->product_cents + (int) $w->freight_cents && $this->exactItems($w, $o) && ! $o->fulfillmentChildren()->exists() && $this->balances((int) $a->id, false)['available_cents'] >= 0;

        return ['allowed' => (bool) $ok, 'state' => $ok ? 'wallet_reserved' : 'wallet_hold', 'reason_code' => $ok ? 'wallet_reserved' : 'wallet_dispatch_hold', 'reason_label' => $ok ? '预存款已预占。' : '代发预存款未满足发货条件或履约入口尚未启用。'];
    }

    /** Only confirmed single-package dispatch. API costs are provisional, formal bills authoritative. */
    public function settle(int $id): array
    {
        abort_unless(app()->environment('testing') || config('b2b_wallet.dispatch_enabled'), 409);

        return DB::transaction(function () use ($id) {
            [$a,$w,$o] = $this->lockedOrder($id);
            abort_unless(in_array($w->state, ['reserved', 'charged'], true) && $this->exactItems($w, $o) && ! $o->fulfillmentChildren()->withTrashed()->exists(), 409, '拆单或订单商品变化需要人工核对。');
            $s = $o->shipment()->lockForUpdate()->first();
            abort_unless($s && in_array($s->shipment_status, ['shipped', 'completed'], true) && $s->shipped_at && filled($s->tracking_number) && filled($s->carrier), 409, '尚无真实发货确认。');
            abort_if($w->shipment_id !== null && (int) $w->shipment_id !== (int) $s->id, 409);
            $fees = collect($this->freight->forOrder($o))->where('shipment_id', $s->id)->values();
            $fee = $fees->count() === 1 ? $fees->first() : null;
            $source = 'estimated';
            $cents = (int) $w->quantity * 1200;
            $evidence = null;
            if ($fee && $fee['currency'] === 'USD' && $fee['shipping'] !== null && in_array($fee['source'], ['confirmed_bill', 'moreplus_api_provisional'], true)) {
                $source = $fee['source'];
                $cents = self::cents((string) $fee['shipping']);
                $evidence = array_intersect_key($fee, array_flip(['shipment_id', 'tracking', 'shipping', 'currency', 'source', 'observed_at', 'run_id', 'final_invoice']));
            }
            // Never replace a higher-quality or previously captured fee with missing evidence.
            if ($w->state === 'charged') {
                $rank = ['estimated' => 0, 'moreplus_api_provisional' => 1, 'confirmed_bill' => 2];
                if ($rank[$source] < $rank[$w->freight_source]) {
                    return $this->balances((int) $a->id);
                }
                $previous = json_decode($w->freight_evidence ?? 'null', true);
                if ($source === $w->freight_source && $source !== 'estimated' && ($evidence['observed_at'] ?? '') < ($previous['observed_at'] ?? '')) {
                    return $this->balances((int) $a->id);
                }
                $delta = (int) $w->freight_cents - $cents;
                if ($delta === 0 && $source === $w->freight_source) {
                    return $this->balances((int) $a->id);
                }
                if ($delta !== 0) {
                    // Account lock + append-only ordinal permit subsequent corrections back to earlier values.
                    $seq = DB::table('b2b_wallet_entries')->where('wallet_order_id', $id)->count() + 1;
                    $this->entry((int) $a->id, $id, 'freight_adjustment', $delta, 'adjust:'.$id.':'.$seq, ['old_cents' => (int) $w->freight_cents, 'new_cents' => $cents, 'source' => $source, 'fee' => $evidence], null);
                }
            } else {
                $this->entry((int) $a->id, $id, 'shipment_charge', -((int) $w->product_cents + $cents), 'shipment:'.$id, ['product_cents' => (int) $w->product_cents, 'freight_cents' => $cents, 'source' => $source, 'fee' => $evidence], null);
            }
            DB::table('b2b_wallet_orders')->where('id', $id)->update(['state' => 'charged', 'reserved_cents' => 0, 'shipment_id' => $s->id, 'freight_cents' => $cents, 'freight_source' => $source, 'freight_evidence' => json_encode($evidence, JSON_THROW_ON_ERROR), 'updated_at' => now()]);

            return $this->balances((int) $a->id);
        }, 3);
    }
}
