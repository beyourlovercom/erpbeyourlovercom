<?php

namespace App\Modules\B2b\Application\Wallet;

use App\Modules\B2b\Application\PriceBookService;
use App\Modules\Finance\Application\AccountingFxSnapshotBridgeService;
use App\Modules\Finance\Application\ShipmentFreightEvidenceReader;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Kol\Application\RecipientCustomsPolicy;
use App\Modules\Logistics\Application\Wlwy\CanadaOutboundBatch;
use App\Modules\Logistics\Application\Xlwms\UsNyOutboundBatch;
use App\Modules\Orders\Application\OrderContactPolicy;
use App\Modules\Orders\Application\OrderService;
use App\Modules\Orders\Application\OrderStatus;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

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
        $holds = DB::table('b2b_wallet_orders')->where('account_id', $account)->whereIn('state', ['reserved', 'partial']);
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

            return ['account' => ['id' => $a->id, 'currency' => $a->currency, 'portal_active' => $a->portal_digest !== null && $a->portal_expires_at > now('UTC')->format('Y-m-d H:i:s'), 'portal_expires_at' => $a->portal_expires_at], 'balances' => $this->balances((int) $a->id), 'entries' => $entries, 'orders' => $orders];
        });
    }

    private function entry(int $account, ?int $order, string $kind, int $amount, string $key, array $evidence, ?int $actor): int
    {
        return DB::table('b2b_wallet_entries')->insertGetId(['account_id' => $account, 'wallet_order_id' => $order, 'kind' => $kind, 'amount_cents' => $amount, 'event_key' => hash('sha256', $key), 'evidence' => json_encode($evidence, JSON_THROW_ON_ERROR), 'actor_id' => $actor, 'created_at' => now('UTC')]);
    }

    /** Bank receipt is a financial fact, not a payment provider call. Global duplicate reference guard. */
    public function recharge(User $actor, int $account, string $amount, string $bankAccount, string $reference, string $receivedOn, string $note, ?UploadedFile $receipt = null): int
    {
        $this->finance($actor);
        abort_unless(config('b2b_wallet.enabled') && (app()->environment('testing') || config('b2b_wallet.dispatch_enabled')), 409, '预存款尚未启用。');
        abort_unless(preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $amount), 422);
        $cents = self::cents($amount);
        $bankAccount = strtoupper(trim($bankAccount));
        $reference = strtoupper(trim($reference));
        abort_unless($cents > 0 && $cents <= 100000000 && preg_match('/^[A-Z0-9._-]{1,60}$/D', $bankAccount) && preg_match('/^[A-Z0-9._-]{1,128}$/D', $reference) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $receivedOn) && $receivedOn <= now('UTC')->format('Y-m-d') && checkdate((int) substr($receivedOn, 5, 2), (int) substr($receivedOn, 8, 2), (int) substr($receivedOn, 0, 4)) && trim($note) !== '' && mb_strlen($note) <= 500, 422, '请确认实际到账金额、日期、银行流水及凭证说明。');
        $key = 'bank:'.$bankAccount.':'.$reference;

        return DB::transaction(function () use ($actor, $account, $cents, $bankAccount, $reference, $receivedOn, $note, $key, $receipt) {
            $a = $this->account($account);
            $this->view($actor, $this->bookForCompany((int) $a->company_id));
            $old = DB::table('b2b_wallet_entries')->where('event_key', hash('sha256', $key))->lockForUpdate()->first();
            if ($old) {
                $e = json_decode($old->evidence, true, flags: JSON_THROW_ON_ERROR);
                abort_unless((int) $old->account_id === $account && (int) $old->amount_cents === $cents && $e['received_on'] === $receivedOn, 409, '该银行流水已经登记，禁止重复充值。');

                return (int) $old->id;
            }

            $proof = null;
            if ($receipt) {
                $ext = match ($receipt->getMimeType()) {
                    'application/pdf' => 'pdf','image/jpeg' => 'jpg','image/png' => 'png',default => abort(422, '回单仅支持 PDF/JPG/PNG。')
                };
                abort_unless($receipt->isValid() && $receipt->getSize() <= 8 * 1024 * 1024, 422);
                $sha = hash_file('sha256', $receipt->getRealPath());
                $path = 'b2b-wallet-receipts/'.$sha.'/receipt.'.$ext;
                $disk = Storage::disk('local');
                if (! $disk->exists($path)) {
                    abort_unless($disk->putFileAs(dirname($path), $receipt, basename($path)), 503, '回单保存失败，未充值。');
                }
                abort_unless(hash_equals($sha, hash_file('sha256', $disk->path($path))), 409, '回单校验失败。');
                $proof = ['sha256' => $sha, 'extension' => $ext, 'bytes' => $receipt->getSize()];
            }
            $entry = $this->entry($account, null, 'recharge', $cents, $key, ['bank_account_code' => $bankAccount, 'bank_reference' => $reference, 'received_on' => $receivedOn, 'note' => $note, 'receipt' => $proof], $actor->id);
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
            $country = RecipientCustomsPolicy::code($fields['country']);
            abort_unless($country !== null, 422, '收件国家无效。');
            abort_if(RecipientCustomsPolicy::requiresRecipientId($country) && blank($fields['recipient_customs_id'] ?? null), 422, '该国家需要收件人清关税号。');
            $order = $this->orders->create([...$fields, 'external_order_number' => $external, 'order_date' => now()->toDateString(), 'source_type' => 'manual', 'order_kind' => 'customer', 'currency' => 'USD', 'owner_id' => $actor->id, 'contact_user_id' => OrderContactPolicy::operationsDefault((int) $actor->id)], array_map(fn ($r) => array_intersect_key($r, array_flip(['product_id', 'quantity', 'unit_price'])), array_values($lines)), $actor);
            $estimate = $qty * (int) config('b2b_wallet.estimated_freight_cents_per_item');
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

    private function exactItems(object $w, Order $o, bool $lock = false): bool
    {
        $expected = collect(json_decode($w->price_snapshot, true, flags: JSON_THROW_ON_ERROR))->map(fn ($r) => [(int) $r['product_id'], $r['sku'], (int) $r['quantity'], (int) $r['unit_cents']])->sortBy(fn ($r) => $r[0])->values()->all();
        $actual = $o->items()->when($lock, fn ($q) => $q->lockForUpdate())->get()->map(fn ($r) => [(int) $r->fulfillmentSourceProductId(), $r->source_sku ?: $r->sku, (int) $r->quantity, self::cents((string) $r->unit_price)])->sortBy(fn ($r) => $r[0])->values()->all();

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

    public static function linked(Order $order): bool
    {
        return Schema::hasTable('b2b_wallet_orders')
            && DB::table('b2b_wallet_orders')->where('order_id', $order->fulfillment_parent_id ?? $order->id)->exists();
    }

    /** Read-only gate. Batch lookup does not query each unrelated order. */
    public function dispatchDecisions(iterable $orders): array
    {
        $orders = collect($orders);
        $roots = $orders->map(fn ($o) => (int) ($o->fulfillment_parent_id ?? $o->id))->unique()->values();
        if ($roots->isEmpty()) {
            return [];
        }
        $links = DB::table('b2b_wallet_orders')->whereIn('order_id', $roots)->get()->keyBy('order_id');
        $out = [];
        foreach ($orders as $o) {
            $w = $links->get($o->fulfillment_parent_id ?? $o->id);
            if (! $w) {
                continue;
            }
            $out[$o->id] = $this->decisionFor($o, $w);
        }

        return $out;
    }

    public function dispatchDecision(Order $o): ?array
    {
        return $this->dispatchDecisions([$o])[$o->id] ?? null;
    }

    private function decisionFor(Order $o, object $w, bool $locked = false): array
    {
        $ok = false;
        if (config('b2b_wallet.enabled') && config('b2b_wallet.dispatch_enabled') && $o->order_status === OrderStatus::PendingShipment && ! $o->trashed() && $o->archived_at === null && ! $o->isOperationallyArchived() && in_array($w->state, ['reserved', 'partial'], true) && $w->reserved_cents > 0 && $this->balances((int) $w->account_id, $locked)['available_cents'] >= 0) {
            try {
                $root = $o->fulfillment_parent_id ? Order::query()->whereKey($o->fulfillment_parent_id)->when($locked, fn ($q) => $q->lockForUpdate())->firstOrFail() : $o;
                $plan = $this->packagePlan($w, $root, $locked);
                $part = $plan[$o->id] ?? null;
                $ok = $part && ! DB::table('b2b_wallet_packages')->where('fulfillment_order_id', $o->id)->exists() && (int) $w->reserved_cents >= $part['product_cents'] + $part['quantity'] * (int) config('b2b_wallet.estimated_freight_cents_per_item');
            } catch (HttpException $e) {
                $ok = false;
            }
        }

        return ['allowed' => (bool) $ok, 'state' => $ok ? 'wallet_reserved' : 'wallet_hold', 'reason_code' => $ok ? 'wallet_reserved' : 'wallet_dispatch_hold', 'reason_label' => $ok ? '预存款已预占。' : '代发预存款未满足发货条件或履约入口尚未启用。'];
    }

    /** Serialize the final single-order admission with other account mutations.
     * A later cost correction cannot retract a dispatch already admitted.
     */
    public function admitDispatch(Order $order): array
    {
        $rootId = (int) ($order->fulfillment_parent_id ?? $order->id);
        $pointer = DB::table('b2b_wallet_orders')->where('order_id', $rootId)->first() ?? abort(409);

        return DB::transaction(function () use ($pointer, $order) {
            $a = $this->account((int) $pointer->account_id);
            $w = DB::table('b2b_wallet_orders')->where('id', $pointer->id)->lockForUpdate()->firstOrFail();
            $fresh = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $decision = $this->decisionFor($fresh, $w, true);
            if ($this->balances((int) $a->id)['available_cents'] < 0) {
                $decision = ['allowed' => false, 'state' => 'wallet_hold', 'reason_code' => 'wallet_dispatch_hold', 'reason_label' => '代发预存账户存在欠款，暂停新发货。'];
            }

            return $decision;
        }, 3);
    }

    /** Confirmation is a physical fact, not a new dispatch. A previously funded
     * package remains accountable even if another shipment later creates debt.
     * Unfunded orders, replacements and changed identities remain blocked.
     */
    public function confirmationDecision(Order $o): ?array
    {
        $w = DB::table('b2b_wallet_orders')->where('order_id', $o->fulfillment_parent_id ?? $o->id)->first();
        if (! $w) {
            return null;
        }
        $ok = false;
        if (config('b2b_wallet.enabled') && config('b2b_wallet.dispatch_enabled') && $o->order_status === OrderStatus::PendingShipment && ! $o->trashed() && $o->archived_at === null && ! $o->isOperationallyArchived() && in_array($w->state, ['reserved', 'partial'], true)) {
            try {
                $root = $o->fulfillment_parent_id ? Order::findOrFail($o->fulfillment_parent_id) : $o;
                $part = $this->packagePlan($w, $root, false)[$o->id] ?? null;
                $ok = $part && ! DB::table('b2b_wallet_packages')->where('fulfillment_order_id', $o->id)->exists() && (int) $w->reserved_cents >= $part['product_cents'] + $part['quantity'] * (int) config('b2b_wallet.estimated_freight_cents_per_item');
            } catch (HttpException $e) {
                $ok = false;
            }
        }

        return ['allowed' => (bool) $ok, 'state' => $ok ? 'wallet_reserved' : 'wallet_hold', 'reason_code' => $ok ? 'wallet_reserved' : 'wallet_confirmation_hold', 'reason_label' => $ok ? '已预占包裹可登记真实出库。' : '无有效预占或商品身份不一致，禁止确认。'];
    }

    /** After a committed physical shipment, settle without replaying logistics. */
    public function afterShipmentConfirmed(Order $order): void
    {
        if (! config('b2b_wallet.enabled') || ! config('b2b_wallet.dispatch_enabled')) {
            return;
        }
        $id = DB::table('b2b_wallet_orders')->where('order_id', $order->fulfillment_parent_id ?? $order->id)->value('id');
        if (! $id) {
            return;
        }
        DB::afterCommit(function () use ($id) {
            try {
                $this->settle((int) $id);
            } catch (\Throwable $e) {
                Log::warning('B2B wallet settlement requires review', ['wallet_order_id' => $id, 'exception_class' => get_class($e)]);
            }
        });
    }

    /** Exact already-recorded shipment can be reread, not changed or dispatched again. */
    public function canReplayShipment(Order $order, array $attributes): bool
    {
        if (! self::linked($order)) {
            return false;
        }
        $root = $order->fulfillment_parent_id ?? $order->id;
        $w = DB::table('b2b_wallet_orders')->where('order_id', $root)->first();
        $s = $order->shipment()->first();

        return $w && in_array($w->state, ['reserved', 'partial', 'charged', 'refunded'], true) && $s && $s->shipped_at
            && in_array($s->shipment_status, ['shipped', 'completed', 'exception'], true)
            && filled($s->tracking_number) && trim((string) ($attributes['tracking_number'] ?? '')) === trim((string) $s->tracking_number)
            && (! isset($attributes['warehouse_id']) || (int) $attributes['warehouse_id'] === (int) $s->warehouse_id)
            && (! filled($attributes['carrier'] ?? null) || strcasecmp(trim($attributes['carrier']), trim((string) $s->carrier)) === 0);
    }

    /** Validate the full active original partition before charging any package.
     * Replacement and superseded history is not new billable merchandise.
     */
    private function packagePlan(object $w, Order $root, bool $lock = true): array
    {
        abort_unless($this->exactItems($w, $root, $lock), 409, '原订单商品与价格快照不一致。');
        $children = $root->originalFulfillmentChildren()->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $orders = $children->isEmpty() ? collect([$root]) : $children;
        abort_if($children->isNotEmpty() && $root->shipment()->whereNotNull('shipped_at')->exists(), 409, '母单与子单均存在出库记录。');
        $snapshot = collect(json_decode($w->price_snapshot, true, flags: JSON_THROW_ON_ERROR))->keyBy('product_id');
        $totals = [];
        $out = [];
        foreach ($orders as $o) {
            abort_if($o->order_status === OrderStatus::Cancelled || $o->archived_at !== null, 409, '子单取消或归档需要核对。');
            $lines = [];
            $goods = $qty = 0;
            foreach ($o->items()->when($lock, fn ($q) => $q->lockForUpdate())->get() as $item) {
                $id = (int) $item->fulfillmentSourceProductId();
                $p = $snapshot->get($id);
                $n = (int) $item->quantity;
                abort_unless($p && $n > 0 && ($item->source_sku ?: $item->sku) === $p['sku'] && self::cents((string) $item->unit_price) === (int) $p['unit_cents'], 409, '包裹商品身份或价格发生变化。');
                $totals[$id] = ($totals[$id] ?? 0) + $n;
                $lines[$id] = ($lines[$id] ?? 0) + $n;
                $goods += $n * (int) $p['unit_cents'];
                $qty += $n;
            }
            abort_unless($qty > 0, 409);
            ksort($lines);
            $out[(int) $o->id] = ['order' => $o, 'quantity' => $qty, 'product_cents' => $goods, 'items_hash' => hash('sha256', json_encode($lines, JSON_THROW_ON_ERROR))];
        }
        foreach ($snapshot as $id => $p) {
            abort_unless(($totals[$id] ?? 0) === (int) $p['quantity'], 409, '拆单数量与原订单不一致。');
        }

        return $out;
    }

    /** Provider evidence only; never charge operation/packing on top of customer price. */
    private function fee(array $fees, object $shipment, int $qty, Order $order, ?object $old): array
    {
        $matches = collect($fees)->where('shipment_id', $shipment->id)->values();
        $fee = $matches->count() === 1 ? $matches->first() : null;
        if ($fee && $fee['shipping'] !== null && in_array($fee['source'], ['confirmed_bill', 'moreplus_api_provisional'], true)) {
            $currency = strtoupper((string) $fee['currency']);
            $evidence = array_intersect_key($fee, array_flip(['shipment_id', 'tracking', 'shipping', 'currency', 'source', 'observed_at', 'run_id', 'final_invoice']));
            if ($currency === 'USD') {
                return [self::cents((string) $fee['shipping']), $fee['source'], $evidence];
            }
            if ($fee['source'] === 'confirmed_bill') {
                // Freeze the first verified conversion for this package/currency.
                // Later corrections use the same rate; daily FX changes never debit a customer.
                $prior = json_decode($old->freight_evidence ?? 'null', true);
                $fx = ($prior['currency'] ?? null) === $currency ? ($prior['fx'] ?? null) : null;
                if (! $fx) {
                    $ref = app(AccountingFxSnapshotBridgeService::class)->preview($order, $currency, true);
                    if (($ref['available'] ?? false) && ! ($ref['stale'] ?? true)) {
                        $fx = array_intersect_key($ref, array_flip(['source_to_usd_rate', 'source_exchange_rate_date', 'source_exchange_rate_source']));
                    }
                }
                if ($fx && isset($fx['source_to_usd_rate'],$fx['source_exchange_rate_date'],$fx['source_exchange_rate_source']) && bccomp((string) $fx['source_to_usd_rate'], '0', 8) > 0) {
                    $evidence['fx'] = $fx;

                    return [self::cents(bcmul((string) $fee['shipping'], (string) $fx['source_to_usd_rate'], 4)), $fee['source'], $evidence];
                }
            }
        }

        return [$qty * (int) config('b2b_wallet.estimated_freight_cents_per_item'), 'estimated', null];
    }

    /** Append-only per-package debit and delta; preserve actual shipment even if later debt occurs. */
    public function settle(int $id): array
    {
        abort_unless(app()->environment('testing') || config('b2b_wallet.dispatch_enabled'), 409);

        return DB::transaction(function () use ($id) {
            [$a, $w, $root] = $this->lockedOrder($id);
            abort_unless(in_array($w->state, ['reserved', 'partial', 'charged'], true), 409, '尚未预占或订单已取消。');
            $plan = $this->packagePlan($w, $root);
            $existing = DB::table('b2b_wallet_packages')->where('wallet_order_id', $id)->lockForUpdate()->get()->keyBy('fulfillment_order_id');
            foreach ($existing as $orderId => $p) {
                abort_unless(isset($plan[$orderId]) && $p->items_hash === $plan[$orderId]['items_hash'], 409, '已扣款包裹身份发生变化。');
            }
            $fees = $this->freight->forOrder($root);
            $seen = 0;
            foreach ($plan as $orderId => $package) {
                $s = $package['order']->shipment()->lockForUpdate()->first();
                $old = $existing->get($orderId);
                if (! $s || ! in_array($s->shipment_status, ['shipped', 'completed', 'exception'], true) || ! $s->shipped_at || blank($s->tracking_number) || blank($s->carrier)) {
                    abort_if($old, 409, '已扣款包裹出库证据发生变化。');

                    continue;
                }
                $seen++;
                abort_unless(DB::table('shipments')->where('tracking_number', $s->tracking_number)->count() === 1, 409, '物流单号重复待核。');
                [$cents,$source,$evidence] = $this->fee($fees, $s, $package['quantity'], $root, $old);
                if ($old) {
                    abort_unless((int) $old->shipment_id === (int) $s->id, 409, '已扣款包裹运单身份变化。');
                    $rank = ['estimated' => 0, 'moreplus_api_provisional' => 1, 'confirmed_bill' => 2];
                    $prior = json_decode($old->freight_evidence ?? 'null', true);
                    if ($rank[$source] < $rank[$old->freight_source] || ($source === $old->freight_source && $source !== 'estimated' && ($evidence['observed_at'] ?? '') < ($prior['observed_at'] ?? ''))) {
                        continue;
                    }
                    $delta = (int) $old->freight_cents - $cents;
                    if ($delta === 0 && $source === $old->freight_source && $evidence === $prior) {
                        continue;
                    }
                    if ($delta !== 0) {
                        $seq = DB::table('b2b_wallet_entries')->where('wallet_order_id', $id)->count() + 1;
                        $this->entry((int) $a->id, $id, 'freight_adjustment', $delta, 'adjust:'.$id.':'.$seq, ['shipment_id' => $s->id, 'old_cents' => (int) $old->freight_cents, 'new_cents' => $cents, 'source' => $source, 'fee' => $evidence], null);
                    }
                    DB::table('b2b_wallet_packages')->where('id', $old->id)->update(['freight_cents' => $cents, 'freight_source' => $source, 'freight_evidence' => json_encode($evidence, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
                } else {
                    DB::table('b2b_wallet_packages')->insert(['wallet_order_id' => $id, 'shipment_id' => $s->id, 'fulfillment_order_id' => $orderId, 'quantity' => $package['quantity'], 'product_cents' => $package['product_cents'], 'items_hash' => $package['items_hash'], 'freight_cents' => $cents, 'freight_source' => $source, 'freight_evidence' => json_encode($evidence, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
                    $this->entry((int) $a->id, $id, 'shipment_charge', -($package['product_cents'] + $cents), 'shipment:'.$s->id, ['shipment_id' => $s->id, 'product_cents' => $package['product_cents'], 'freight_cents' => $cents, 'source' => $source, 'fee' => $evidence], null);
                }
            }
            abort_unless($seen > 0, 409, '尚无真实发货确认。');
            $posted = DB::table('b2b_wallet_packages')->where('wallet_order_id', $id)->lockForUpdate()->get();
            $qty = (int) $posted->sum('quantity');
            $goods = (int) $posted->sum('product_cents');
            $remaining = (int) $w->quantity - $qty;
            abort_unless($remaining >= 0 && $goods <= (int) $w->product_cents, 409);
            $reserve = (int) $w->product_cents - $goods + $remaining * (int) config('b2b_wallet.estimated_freight_cents_per_item');
            $source = $posted->pluck('freight_source')->unique()->count() === 1 && $remaining === 0 ? $posted->first()->freight_source : 'mixed';
            DB::table('b2b_wallet_orders')->where('id', $id)->update(['state' => $remaining === 0 ? 'charged' : 'partial', 'reserved_cents' => $reserve, 'shipment_id' => $posted->count() === 1 && count($plan) === 1 ? $posted->first()->shipment_id : null, 'freight_cents' => (int) $posted->sum('freight_cents') + $remaining * (int) config('b2b_wallet.estimated_freight_cents_per_item'), 'freight_source' => $source, 'updated_at' => now()]);

            $this->resumeWaiting((int) $a->id);

            return $this->balances((int) $a->id);
        }, 3);
    }

    /** Receipt bytes never appear in quotation sharing or the customer portal. */
    public function receipt(User $actor, int $bookId, int $entryId): array
    {
        $this->finance($actor);
        $book = $this->prices->book($bookId);
        $this->view($actor, $book);
        $e = DB::table('b2b_wallet_entries as e')->join('b2b_wallet_accounts as a', 'a.id', '=', 'e.account_id')->where('a.company_id', $book->company_id)->where('e.id', $entryId)->where('e.kind', 'recharge')->first(['e.evidence']);
        abort_unless($e, 404);
        $p = json_decode($e->evidence, true, flags: JSON_THROW_ON_ERROR)['receipt'] ?? null;
        abort_unless($p && preg_match('/^[a-f0-9]{64}$/D', $p['sha256']) && in_array($p['extension'], ['pdf', 'jpg', 'png'], true), 404);
        $path = 'b2b-wallet-receipts/'.$p['sha256'].'/receipt.'.$p['extension'];
        $disk = Storage::disk('local');
        abort_unless($disk->exists($path) && hash_equals($p['sha256'], hash_file('sha256', $disk->path($path))), 409);

        return [$path, 'bank-receipt-'.$entryId.'.'.$p['extension']];
    }

    /** Separate revocable 256-bit customer credential, never the public quote password. */
    public function issuePortal(User $actor, int $bookId, bool $revoke = false): array
    {
        $this->finance($actor);
        abort_unless(config('b2b_wallet.enabled') && (app()->environment('testing') || config('b2b_wallet.dispatch_enabled')), 409);
        $book = $this->prices->book($bookId);
        $this->view($actor, $book);

        return DB::transaction(function () use ($actor, $book, $revoke) {
            $a = DB::table('b2b_wallet_accounts')->where('company_id', $book->company_id)->lockForUpdate()->first() ?? abort(404);
            $secret = $revoke ? null : bin2hex(random_bytes(32));
            $expires = $revoke ? null : now('UTC')->addDays(90)->format('Y-m-d H:i:s');
            DB::table('b2b_wallet_accounts')->where('id', $a->id)->update(['portal_digest' => $secret ? hash('sha256', $secret) : null, 'portal_expires_at' => $expires, 'portal_issued_by' => $actor->id, 'portal_issued_at' => now('UTC'), 'updated_at' => now()]);
            $this->entry((int) $a->id, null, $revoke ? 'portal_revoked' : 'portal_issued', 0, 'portal:'.$a->id.':'.bin2hex(random_bytes(16)), ['expires_at' => $expires], $actor->id);

            return ['code' => $secret, 'expires_at' => $expires];
        }, 3);
    }

    public function portalLogin(string $code): ?object
    {
        if (! preg_match('/^[a-f0-9]{64}$/D', $code)) {
            return null;
        }

        return DB::table('b2b_wallet_accounts as a')->join('companies as c', 'c.id', '=', 'a.company_id')->whereNull('c.archived_at')->where('a.portal_digest', hash('sha256', $code))->where('a.portal_expires_at', '>', now('UTC'))->first(['a.id', 'a.portal_digest', 'a.portal_expires_at']);
    }

    public function portalData(int $id, string $digest): ?array
    {
        return DB::transaction(function () use ($id, $digest) {
            $a = DB::table('b2b_wallet_accounts')->where('id', $id)->lockForUpdate()->first();
            if (! $a || ! $a->portal_digest || ! hash_equals($a->portal_digest, $digest) || $a->portal_expires_at <= now('UTC')->format('Y-m-d H:i:s')) {
                return null;
            }
            $name = DB::table('companies')->where('id', $a->company_id)->whereNull('archived_at')->value('name');
            if (! $name) {
                return null;
            }
            $orders = DB::table('b2b_wallet_orders as w')->join('orders as o', 'o.id', '=', 'w.order_id')->where('w.account_id', $id)->orderByDesc('w.id')->limit(100)->get(['o.erp_order_id', 'o.external_order_number', 'w.state', 'w.quantity', 'w.product_cents', 'w.freight_cents', 'w.freight_source', 'w.reserved_cents', 'w.created_at'])->map(function ($r) use ($id) {
                $r->external_order_number = str_starts_with((string) $r->external_order_number, 'DS-'.$id.'-') ? substr($r->external_order_number, strlen('DS-'.$id.'-')) : '';

                return $r;
            });
            $entries = DB::table('b2b_wallet_entries as e')->leftJoin('b2b_wallet_orders as w', 'w.id', '=', 'e.wallet_order_id')->leftJoin('orders as o', 'o.id', '=', 'w.order_id')->where('e.account_id', $id)->whereNotIn('e.kind', ['portal_issued', 'portal_revoked'])->orderByDesc('e.id')->limit(100)->get(['e.kind', 'e.amount_cents', 'e.created_at', 'o.erp_order_id']);

            return ['company' => $name, 'balances' => $this->balances($id), 'orders' => $orders, 'entries' => $entries];
        });
    }

    public function staffStatement(User $actor, int $bookId): array
    {
        $book = $this->prices->book($bookId);
        $this->view($actor, $book);

        return DB::transaction(function () use ($book) {
            $a = DB::table('b2b_wallet_accounts')->where('company_id', $book->company_id)->lockForUpdate()->first() ?? abort(404);

            return $this->statementForAccount($a);
        }, 3);
    }

    public function customerStatement(int $id, string $digest): array
    {
        return DB::transaction(function () use ($id, $digest) {
            $a = DB::table('b2b_wallet_accounts')->where('id', $id)->lockForUpdate()->first();
            abort_unless($a && $a->portal_digest && hash_equals($a->portal_digest, $digest) && $a->portal_expires_at > now('UTC')->format('Y-m-d H:i:s'), 403);

            return $this->statementForAccount($a);
        }, 3);
    }

    private function statementForAccount(object $a): array
    {
        $name = DB::table('companies')->where('id', $a->company_id)->whereNull('archived_at')->value('name');
        abort_unless($name, 404);
        $id = (int) $a->id;
        $entries = DB::table('b2b_wallet_entries as e')->leftJoin('b2b_wallet_orders as w', 'w.id', '=', 'e.wallet_order_id')->leftJoin('orders as o', 'o.id', '=', 'w.order_id')
            ->where('e.account_id', $id)->whereNotIn('e.kind', ['portal_issued', 'portal_revoked'])->orderBy('e.id')->get(['e.id', 'e.kind', 'e.amount_cents', 'e.created_at', 'o.erp_order_id']);
        $orders = DB::table('b2b_wallet_orders as w')->join('orders as o', 'o.id', '=', 'w.order_id')->where('w.account_id', $id)->orderBy('w.id')->get(['o.erp_order_id', 'o.external_order_number', 'w.state', 'w.quantity', 'w.product_cents', 'w.freight_cents', 'w.freight_source', 'w.reserved_cents', 'w.created_at'])->map(function ($r) use ($id) {
            $r->external_order_number = str_starts_with((string) $r->external_order_number, 'DS-'.$id.'-') ? substr($r->external_order_number, strlen('DS-'.$id.'-')) : '';

            return $r;
        });
        $packages = DB::table('b2b_wallet_packages as p')->join('b2b_wallet_orders as w', 'w.id', '=', 'p.wallet_order_id')->join('orders as o', 'o.id', '=', 'w.order_id')->join('orders as f', 'f.id', '=', 'p.fulfillment_order_id')->join('shipments as s', 's.id', '=', 'p.shipment_id')
            ->where('w.account_id', $id)->orderBy('p.id')->get(['o.erp_order_id', 'f.erp_order_id as fulfillment_order', 's.tracking_number', 's.shipped_at', 'p.quantity', 'p.product_cents', 'p.freight_cents', 'p.freight_source', 'p.freight_evidence']);

        return ['company' => $name, 'as_of' => now('UTC')->toDateTimeString(), 'balances' => $this->balances($id), 'orders' => $orders, 'entries' => $entries, 'packages' => $packages];
    }

    public function reverseRecharge(User $actor, int $bookId, int $entryId, string $reason): array
    {
        $this->finance($actor);
        abort_unless(config('b2b_wallet.enabled') && (app()->environment('testing') || config('b2b_wallet.dispatch_enabled')), 409);
        abort_unless(mb_strlen(trim($reason)) >= 3 && mb_strlen($reason) <= 500, 422);

        return DB::transaction(function () use ($actor, $bookId, $entryId, $reason) {
            $original = DB::table('b2b_wallet_entries')->where('id', $entryId)->where('kind', 'recharge')->first() ?? abort(404);
            $a = $this->account((int) $original->account_id);
            $b = $this->bookForCompany((int) $a->company_id);
            abort_unless((int) $b->id === $bookId, 404);
            $key = 'reverse-recharge:'.$entryId;
            if (DB::table('b2b_wallet_entries')->where('event_key', hash('sha256', $key))->lockForUpdate()->exists()) {
                return $this->balances((int) $a->id);
            }
            abort_unless($this->balances((int) $a->id)['available_cents'] >= (int) $original->amount_cents, 409, '该充值已用于订单或预占，请先完成独立财务核对。');
            $this->entry((int) $a->id, null, 'recharge_reversal', -(int) $original->amount_cents, $key, ['original_entry_id' => $entryId, 'reason' => $reason], $actor->id);

            return $this->balances((int) $a->id);
        }, 3);
    }

    /** Explicit finance approval, not a bank refund. Full return to the customer's prepaid balance. */
    public function refund(User $actor, int $bookId, int $id, string $reason): array
    {
        $this->finance($actor);
        abort_unless(config('b2b_wallet.enabled') && (app()->environment('testing') || config('b2b_wallet.dispatch_enabled')), 409);
        abort_unless(mb_strlen(trim($reason)) >= 3 && mb_strlen($reason) <= 500, 422);

        return DB::transaction(function () use ($actor, $bookId, $id, $reason) {
            [$a,$w,$o] = $this->lockedOrder($id);
            abort_unless((int) $this->bookForCompany((int) $a->company_id)->id === $bookId, 404);
            if ($w->state === 'refunded') {
                return $this->balances((int) $a->id);
            }
            abort_unless($w->state === 'charged', 409, '仅完整结算订单可申请全额退回余额。');
            $amount = -(int) DB::table('b2b_wallet_entries')->where('wallet_order_id', $id)->lockForUpdate()->get(['amount_cents'])->sum('amount_cents');
            abort_unless($amount > 0, 409);
            $this->entry((int) $a->id, $id, 'order_refund', $amount, 'refund:'.$id, ['reason' => $reason], $actor->id);
            DB::table('b2b_wallet_orders')->where('id', $id)->update(['state' => 'refunded', 'reserved_cents' => 0, 'updated_at' => now()]);
            $this->resumeWaiting((int) $a->id);

            return $this->balances((int) $a->id);
        }, 3);
    }

    /** Safe cancellation only before any allocation or external dispatch evidence. */
    public function cancel(User $actor, int $bookId, int $id, string $reason): array
    {
        abort_unless(config('b2b_wallet.enabled') && (app()->environment('testing') || config('b2b_wallet.dispatch_enabled')), 409);
        abort_unless(trim($reason) !== '' && mb_strlen($reason) <= 500, 422);

        return DB::transaction(function () use ($actor, $bookId, $id, $reason) {
            [$a,$w,$o] = $this->lockedOrder($id);
            $b = $this->bookForCompany((int) $a->company_id);
            abort_unless($actor->is_active && (int) $b->id === $bookId && $this->prices->canEdit($actor, $b), 403);
            if ($w->state === 'cancelled') {
                return $this->balances((int) $a->id);
            }
            abort_unless(in_array($w->state, ['waiting', 'reserved'], true) && $o->order_status === OrderStatus::PendingShipment && ! $o->shipment()->exists() && ! $o->fulfillmentChildren()->withTrashed()->exists() && ! $o->fulfillmentAllocation()->exists() && ! $o->shipmentAttempts()->exists(), 409, '已经分仓或发货的订单不能直接取消。');
            foreach (['shipout_dispatch_attempts', 'xlwms_dispatch_attempts', 'warehouse_dispatch_states'] as $table) {
                abort_if(DB::table($table)->where('order_id', $o->id)->exists(), 409, '已有仓库发货证据。');
            }
            abort_if(UsNyOutboundBatch::guarded((int) $o->id) || CanadaOutboundBatch::guarded((int) $o->id), 409, '已有待执行的仓库批次。');
            $o->forceFill(['order_status' => OrderStatus::Cancelled, 'workflow_status' => null, 'workflow_revision' => (int) $o->workflow_revision + 1])->save();
            DB::table('b2b_wallet_orders')->where('id', $id)->update(['state' => 'cancelled', 'reserved_cents' => 0, 'updated_at' => now()]);
            $this->entry((int) $a->id,$id,'order_cancelled',0,'cancel:'.$id,['reason' => $reason],$actor->id);
            $this->resumeWaiting((int) $a->id);

            return $this->balances((int) $a->id);
        }, 3);
    }
}
