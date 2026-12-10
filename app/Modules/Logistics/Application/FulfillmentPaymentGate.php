<?php

namespace App\Modules\Logistics\Application;

use App\Modules\B2b\Application\Wallet\DropshippingWallet;
use App\Modules\Orders\Application\PaymentAuthorityService;
use App\Modules\Orders\Application\PaymentAuthorityState;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Sync\Application\WooOrderSyncHealthReader;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

final class FulfillmentPaymentGate
{
    public function __construct(private readonly PaymentAuthorityService $payments) {}

    /** @return array{allowed:bool,state:string,reason_code:string,reason_label:string} */
    public function evaluate(Model $order): array
    {
        $canonical = $order instanceof Order
            ? $order
            : Order::query()->whereKey($order->getKey())->firstOrFail();

        if (Schema::hasTable('b2b_wallet_orders')) {
            $wallet = app(DropshippingWallet::class)->dispatchDecision($canonical);
            if ($wallet !== null) {
                return $wallet;
            }
        }

        return $this->decision($this->payments->state($canonical));
    }

    /** @param iterable<Order> $orders @return array<int,array{allowed:bool,state:string,reason_code:string,reason_label:string}> */
    public function prepare(iterable $orders): array
    {
        $orders = collect($orders);
        $decisions = collect($this->payments->statesFor($orders))->map(fn (PaymentAuthorityState $state): array => $this->decision($state))->all();
        if (Schema::hasTable('b2b_wallet_orders')) {
            foreach (app(DropshippingWallet::class)->dispatchDecisions($orders) as $id => $decision) {
                $decisions[$id] = $decision;
            }
        }

        return $decisions;
    }

    /** New dispatch only: use local synchronized payment and inbound sync health. */
    public function evaluateDispatch(Model $order): array
    {
        $decision = $this->evaluate($order);
        if (str_starts_with($decision['state'], 'wallet_') && $decision['allowed']) {
            $canonical = $order instanceof Order ? $order : Order::query()->whereKey($order->getKey())->firstOrFail();
            $decision = app(DropshippingWallet::class)->admitDispatch($canonical);
        }

        return $this->dispatchDecision($decision);
    }

    /** Evaluate one synchronized snapshot for a batch before enqueue. */
    public function prepareDispatch(iterable $orders): array
    {
        $decisions = $this->prepare($orders);
        $healthy = ! collect($decisions)->contains(fn ($d) => $d['state'] === PaymentAuthorityState::Paid->value)
            || app(WooOrderSyncHealthReader::class)->snapshot()['health'] === 'ok';

        return array_map(fn ($decision) => $this->dispatchDecision($decision, $healthy), $decisions);
    }

    private function dispatchDecision(array $decision, ?bool $healthy = null): array
    {
        if ($decision['state'] === PaymentAuthorityState::Paid->value
            && ! ($healthy ?? (app(WooOrderSyncHealthReader::class)->snapshot()['health'] === 'ok'))) {
            $decision['allowed'] = false;
            $decision['reason_code'] = 'payment_sync_unavailable';
            $decision['reason_label'] = '官网订单同步异常或过期，暂停新发货。';
        }

        return $decision;
    }

    public function assertDispatchAllowed(Model $order): void
    {
        $decision = $this->evaluateDispatch($order);
        abort_unless($decision['allowed'], 409, $decision['reason_label']);
    }

    /** Used only by canonical actual-shipment confirmation, never by allocation/export/send. */
    public function assertConfirmationAllowed(Model $order): void
    {
        $canonical = $order instanceof Order ? $order : Order::query()->whereKey($order->getKey())->firstOrFail();
        $decision = Schema::hasTable('b2b_wallet_orders') ? app(DropshippingWallet::class)->confirmationDecision($canonical) : null;
        $decision ??= $this->decision($this->payments->state($canonical));
        abort_unless($decision['allowed'], 409, $decision['reason_label']);
    }

    public function assertAllowed(Model $order): void
    {
        $decision = $this->evaluate($order);
        abort_unless($decision['allowed'], 409, $decision['reason_label']);
    }

    /** @return array{allowed:bool,state:string,reason_code:string,reason_label:string} */
    private function decision(PaymentAuthorityState $state): array
    {
        return [
            'allowed' => $state->allowsFulfillment(),
            'state' => $state->value,
            'reason_code' => $this->reasonCode($state),
            'reason_label' => $this->reasonLabel($state),
        ];
    }

    private function reasonCode(PaymentAuthorityState $state): string
    {
        return match ($state) {
            PaymentAuthorityState::NotRequired => 'payment_not_required',
            PaymentAuthorityState::Paid => 'payment_paid',
            PaymentAuthorityState::Unconfirmed => 'payment_unconfirmed',
            PaymentAuthorityState::Pending => 'payment_pending',
            PaymentAuthorityState::Hold => 'payment_hold',
            PaymentAuthorityState::Failed => 'payment_failed',
            PaymentAuthorityState::Cancelled => 'payment_cancelled',
            PaymentAuthorityState::Refunded => 'payment_refunded',
        };
    }

    private function reasonLabel(PaymentAuthorityState $state): string
    {
        return match ($state) {
            PaymentAuthorityState::NotRequired => '该订单不要求 WooCommerce 付款门校验。',
            PaymentAuthorityState::Paid => '付款已确认。',
            PaymentAuthorityState::Unconfirmed => '订单缺少可验证的付款证据，已阻止履约。',
            PaymentAuthorityState::Pending => '订单尚未确认付款，已阻止履约。',
            PaymentAuthorityState::Hold => '订单当前处于支付挂起或争议状态，已阻止履约。',
            PaymentAuthorityState::Failed => '订单支付失败，已阻止履约。',
            PaymentAuthorityState::Cancelled => '订单已取消，已阻止履约。',
            PaymentAuthorityState::Refunded => '订单已退款，已阻止履约。',
        };
    }
}
