<?php

namespace App\Modules\Orders\Application;

use App\Modules\Logistics\Application\OverseaShipmentCompletion;
use App\Modules\Logistics\Application\OverseaWarehouseReviewService;
use Illuminate\Database\Eloquent\Builder;
use Carbon\CarbonImmutable;

/**
 * R0-R3: shared, read-only operational progress predicates.
 *
 * The supplied Builder is an Order query except overseas* methods,
 * which expect a Shipment query. No mutation or backfill is performed.
 */
final class OrderProgressQuery
{
    public function domesticReview(Builder $orders): Builder
    {
        // Manual "sending" is a work label, never a business approval.
        // Unreviewed factory orders must remain reviewable even after staff
        // changed that label. Exception/stockout holds still take precedence.
        return $this->withoutManualException(\App\Modules\Logistics\Application\AllocationCostReviewHold::exclude($orders))
            ->whereDoesntHave('originalFulfillmentChildren')
            ->where('order_status', 'pending_shipment')
            ->where(fn (Builder $q) => $q->whereNull('workflow_status')->orWhere('workflow_status', '!=', 'out_of_stock'))
            ->whereHas('shipment', fn ($q) => $q->where('shipment_status', 'pending')
                ->whereNull('shipped_at')
                ->whereHas('warehouse', fn ($w) => $w->where('code', 'FACTORY')))
            ->whereDoesntHave('procurementOrder', fn ($q) => $q->where('origin', 'external')->whereNull('released_at'))
            ->whereDoesntHave('operationalMarkers', fn ($q) => $q->whereIn('marker', ['domestic_reviewed', 'domestic_stockout']));
    }

    public function domesticStockout(Builder $orders): Builder
    {
        return $orders->where(function (Builder $q): void {
            $q->where('workflow_status', 'out_of_stock')
                ->orWhere(function (Builder $auto): void {
                    $this->withoutManualPrimary($auto)
                        ->whereHas('shipment', fn ($s) => $s->where('shipment_status', 'pending'))
                        ->whereHas('operationalMarkers', fn ($m) => $m->where('marker', 'domestic_stockout'));
                });
        });
    }

    public function domesticReady(Builder $orders): Builder
    {
        // Newly allocated orders stay in review; an explicit staff "sending"
        // selection remains available for exceptional manual bypasses.
        $orders->where(fn (Builder $q) => $q->whereNull('workflow_status')
            ->orWhere('workflow_status', '!=', 'pending_review'));

        // A manually selected "sending" status cannot bypass real factory
        // allocation, procurement release, stockout or shipment status.
        return $this->withoutManualException(\App\Modules\Logistics\Application\AllocationCostReviewHold::exclude($orders))
            ->whereDoesntHave('originalFulfillmentChildren')
            ->where('order_status', 'pending_shipment')
            ->where(fn (Builder $q) => $q->whereNull('workflow_status')->orWhere('workflow_status', '!=', 'out_of_stock'))
            ->whereHas('shipment', fn ($s) => $s->where('shipment_status', 'pending')
                ->whereNull('shipped_at')
                ->whereHas('warehouse', fn ($w) => $w->where('code', 'FACTORY')))
            ->whereDoesntHave('procurementOrder', fn ($p) => $p->where('origin', 'external')->whereNull('released_at'))
            ->whereDoesntHave('operationalMarkers', fn ($m) => $m->where('marker', 'domestic_stockout'));
    }

    public function domesticTodayProvider(Builder $orders, string $carrier): Builder
    {
        $carrier = strtolower(trim($carrier));

        return $orders->where(function (Builder $daily) use ($carrier): void {
            $this->domesticReady($daily->whereHas('shipment', fn ($q) => $q->whereRaw('LOWER(carrier) = ?', [$carrier])))
                ->orWhereHas('shipment', fn ($q) => $this->domesticShippedToday($q)
                    ->whereRaw('LOWER(carrier) = ?', [$carrier]));
        });
    }

    public function domesticToday(Builder $orders): Builder
    {
        return $orders->where(function (Builder $daily): void {
            $this->domesticReady($daily)
                ->orWhereHas('shipment', fn ($q) => $this->domesticShippedToday($q));
        });
    }

    /** China business day, independent of app or MySQL session timezone.
     * MySQL TIMESTAMP stores an instant but compares session wall time; convert
     * only the bound epochs, leaving the indexed column untouched.
     */
    private function domesticShippedToday(Builder $shipments): Builder
    {
        $start = CarbonImmutable::instance(now('Asia/Shanghai'))->startOfDay();
        $end = $start->addDay();
        if ($shipments->getConnection()->getDriverName() === 'mysql') {
            return $shipments->whereRaw('shipped_at >= FROM_UNIXTIME(?) AND shipped_at < FROM_UNIXTIME(?)',
                [$start->getTimestamp(), $end->getTimestamp()]);
        }

        return $shipments->where('shipped_at', '>=', $start->utc()->toDateTimeString())
            ->where('shipped_at', '<', $end->utc()->toDateTimeString());
    }

    /** Vita queue; never count a submitted split-allocation root. */
    public function pendingAllocation(Builder $orders): Builder
    {
        return $orders->where(fn (Builder $q) => $q->whereNull('fulfillment_parent_id')
                ->orWhere(fn (Builder $replacement) => $replacement->where('fulfillment_role', 'replacement')
                    ->where('order_status', 'pending_shipment')
                    ->whereDoesntHave('shipment', fn ($s) => $s->whereNotNull('warehouse_id')->orWhere('shipment_status', '!=', 'pending')
                        ->orWhere(fn ($t) => $t->whereNotNull('tracking_number')->where('tracking_number', '!=', '')))))
            ->whereDoesntHave('originalFulfillmentChildren')
            ->whereNotIn('order_status', ['shipped', 'completed', 'completed_delivered'])
            ->whereDoesntHave('shipment', fn ($s) => $s->whereIn('shipment_status', ['shipped', 'completed'])->orWhereNotNull('shipped_at'))
            ->where(function (Builder $q): void {
                // A deliberate staff choice does not wait for someone to
                // silently clean old warehouse/approval records first.
                $q->where('workflow_status', 'pending_allocation')
                    ->orWhere(fn (Builder $replacement) => $replacement->where('fulfillment_role', 'replacement')->where('workflow_status', 'sending'))
                    ->orWhere(function (Builder $auto): void {
                        $this->withoutManualPrimary($auto)
                            ->where('order_status', 'pending_shipment')
                            ->whereDoesntHave('operationalMarkers', fn ($m) => $m->whereIn('marker', ['stockout', 'domestic_stockout']))
                            ->where(function (Builder $allocationGate): void {
                                $allocationGate->whereDoesntHave('fulfillmentAllocation', fn ($a) => $a->where('status', 'submitted'))
                                    ->orWhere(function (Builder $returned): void {
                                        $returned->whereHas('overseaWarehouseReview', fn ($review) => $review->where('status', 'rejected'))
                                            ->whereHas('shipment', fn ($shipment) => $shipment
                                                ->where('shipment_status', 'pending')
                                                ->whereNull('warehouse_id')
                                                ->whereNull('shipped_at')
                                                ->where(fn ($tracking) => $tracking->whereNull('tracking_number')
                                                    ->orWhere('tracking_number', '')));
                                    });
                            })
                            ->where(function (Builder $pending): void {
                                $pending->whereDoesntHave('shipment')
                                    ->orWhereHas('shipment', fn ($s) => $s->whereNull('warehouse_id'));
                            });
                    });
            });
    }

    /** Shared operational Sending queue, for customer order listing and segments. */
    public function readyForShipment(Builder $orders): Builder
    {
        return \App\Modules\Logistics\Application\AllocationCostReviewHold::exclude($orders)->whereDoesntHave('originalFulfillmentChildren')
            ->where('order_status', 'pending_shipment')
            ->whereDoesntHave('shipment', fn ($s) => $s->whereIn('shipment_status', ['shipped', 'completed'])->orWhereNotNull('shipped_at'))
            ->where(function (Builder $q): void {
            // Manual classification is not a shipping authorization:
            // actual dispatch endpoints still check warehouse and stockout.
            $q->where(function (Builder $sending): void {
                $sending->where('workflow_status', 'sending')
                    ->where(fn (Builder $ordinary) => $ordinary->whereNull('fulfillment_role')->orWhere('fulfillment_role', '!=', 'replacement')
                        ->orWhereHas('shipment', fn ($s) => $s->whereNotNull('warehouse_id')));
            })
                ->orWhere(function (Builder $auto): void {
                    $this->withoutManualPrimary($auto)->where('order_status', 'pending_shipment')
                        ->whereDoesntHave('operationalMarkers', fn ($m) => $m->where('marker', 'domestic_stockout'))
                        ->where(function (Builder $channels): void {
                            $channels->where(function (Builder $factory): void {
                                $factory->whereHas('shipment.warehouse', fn ($w) => $w->whereRaw('UPPER(code) = ?', ['FACTORY']));
                                $this->domesticReady($factory);
                                // Keep Kaven's existing Sending-stage classification;
                                // this is display-only, never a logistics dispatch gate.
                                $factory->whereHas('operationalMarkers', fn ($m) => $m->where('marker', 'domestic_reviewed'));
                            })->orWhereHas('shipment', fn ($shipment) => $this->overseasReady($shipment)
                                ->whereHas('warehouse', fn ($warehouse) => $warehouse->whereIn('code', array_values(OverseaWarehouseReviewService::WAREHOUSE_CODE_BY_KEY))));
                        });
                });
        });
    }

    /** Exact predicates used by operational progress filtering. */
    public function applyPhase(Builder $orders, string $phase): Builder
    {
        if (DomesticShippingHold::isHeld($phase)) {
            $codes = DomesticShippingHold::canonical($phase) === DomesticShippingHold::MISSING_INFO
                ? [DomesticShippingHold::MISSING_INFO, DomesticShippingHold::LEGACY_MISSING_INFO] : [$phase];

            return $orders->whereIn('workflow_status', $codes)->where('order_status', 'pending_shipment');
        }
        if (! in_array($phase, ['exception', 'cancelled', 'returned_follow_up',
            'pending_allocation', 'sending', 'out_of_stock'], true)) {
            if (in_array($phase, ['partially_shipped', 'allocated', 'sent', 'shipping', 'completed'], true)) {
                $orders->where(function (Builder $q): void {
                    $q->whereHas('originalFulfillmentChildren')
                        ->orWhere(fn (Builder $normal) => $this->withoutManualPrimary($normal))
                        ->orWhere(function (Builder $stale): void {
                            $stale->whereIn('workflow_status', ['sending', 'pending_allocation', 'pending_review'])
                                ->whereHas('shipment', fn ($s) => $s->whereIn('shipment_status', ['shipped', 'completed']));
                        });
                });
            } else {
                $this->withoutManualPrimary($orders);
            }
            $orders->where('order_status', '!=', 'cancelled');
        }

        return match ($phase) {
            'exception' => $orders->where('order_status', '!=', 'cancelled')
                ->where(function (Builder $q): void {
                    $q->whereIn('workflow_status', OrderManualHoldStatus::EXCEPTION_CODES)
                        ->orWhere(fn (Builder $leg) => $this->unassignedSplitLeg($leg))
                        ->orWhere(function (Builder $auto): void {
                            $this->withoutExplicitPrimary($auto)
                                ->where(function (Builder $facts): void {
                                    $facts->whereHas('operationalMarkers', fn ($m) => $m
                                        ->whereIn('marker', OrderManualHoldStatus::EXCEPTION_MARKERS))
                                        ->orWhereHas('shipment', fn ($s) => $s->where('shipment_status', 'exception'))
                                        ->orWhereHas('fulfillmentParent', fn ($p) => $p
                                            ->whereIn('workflow_status', OrderManualHoldStatus::EXCEPTION_CODES)
                                            ->orWhereHas('operationalMarkers', fn ($m) => $m
                                                ->whereIn('marker', OrderManualHoldStatus::EXCEPTION_MARKERS)))
                                        ->orWhereHas('originalFulfillmentChildren', fn ($child) => $child
                                            ->whereIn('workflow_status', OrderManualHoldStatus::EXCEPTION_CODES)
                                            ->orWhereHas('operationalMarkers', fn ($m) => $m
                                                ->whereIn('marker', OrderManualHoldStatus::EXCEPTION_MARKERS))
                                            ->orWhereHas('shipment', fn ($s) => $s->where('shipment_status', 'exception')));
                                });
                        });
                }),
            'returned_follow_up' => $orders->where('order_status', '!=', 'cancelled')
                ->where(function (Builder $q): void {
                    $q->where('workflow_status', 'returned_follow_up')
                        ->orWhere(function (Builder $legacy): void {
                            $this->withoutExplicitPrimary($legacy)
                                ->whereHas('operationalMarkers', fn ($m) => $m->where('marker', 'workflow_aux_returned_follow_up'))
                                ->whereDoesntHave('operationalMarkers', fn ($m) => $m->whereIn('marker', OrderManualHoldStatus::EXCEPTION_MARKERS));
                        });
                }),
            'cancelled' => $orders->where('order_status', 'cancelled'),
            'pending_allocation' => $this->pendingAllocation($orders),
            'sending' => $this->readyForShipment($orders),
            'pending_review' => $orders->where('order_status', 'pending_shipment')
                ->whereHas('shipment', fn ($s) => $s->where('shipment_status', 'pending')->whereNotNull('warehouse_id'))
                ->whereDoesntHave('operationalMarkers', fn ($m) => $m->where('marker', 'domestic_stockout'))
                ->where(fn ($q) => $q->whereNull('workflow_status')->orWhere('workflow_status', '!=', 'out_of_stock'))
                ->where(function (Builder $review): void {
                    $review->where(function (Builder $factory): void {
                        $factory->whereHas('shipment.warehouse', fn ($w) => $w->where('code', 'FACTORY'));
                        $this->domesticReview($factory);
                    })->orWhereHas('shipment', fn ($s) => $this->overseasReview($s)
                        ->whereHas('warehouse', fn ($w) => $w->whereIn('code', array_values(OverseaWarehouseReviewService::WAREHOUSE_CODE_BY_KEY))));
                }),
            'out_of_stock' => $orders->where(function (Builder $q): void {
                $q->where('workflow_status', 'out_of_stock')
                    ->orWhere(function (Builder $auto): void {
                        $this->withoutExplicitPrimary($auto)
                            ->where(function (Builder $facts): void {
                                $facts->whereHas('operationalMarkers', fn ($m) => $m
                                    ->whereIn('marker', ['domestic_stockout', 'stockout']))
                                    ->orWhereHas('shipment', fn ($s) => $s
                                        ->whereHas('overseaReview', fn ($r) => $r
                                            ->where('status', 'stockout')
                                            ->whereColumn('reviewed_warehouse_id', 'shipments.warehouse_id')));
                            })
                            ->where(function (Builder $unshipped): void {
                                $unshipped->whereDoesntHave('shipment')
                                    ->orWhereHas('shipment', fn ($s) => $s->where('shipment_status', 'pending'));
                            });
                    });
            }),
            'allocated' => $orders->where('order_status', 'pending_shipment')
                ->whereNull('fulfillment_parent_id')
                ->whereHas('fulfillmentAllocation', fn ($a) => $a->where('status', 'submitted'))
                ->whereDoesntHave('shipment', fn ($s) => $s->where('shipment_status', '!=', 'pending'))
                ->whereDoesntHave('originalFulfillmentChildren', fn ($c) => $c
                    ->whereHas('shipment', fn ($s) => $s->whereIn('shipment_status', ['shipped', 'completed']))),
            'partially_shipped' => $orders->whereNull('fulfillment_parent_id')
                ->whereHas('originalFulfillmentChildren', fn ($c) => $c
                    ->whereHas('shipment', fn ($s) => $s->whereIn('shipment_status', ['shipped', 'completed'])))
                ->whereHas('originalFulfillmentChildren', fn ($c) => $c
                    ->whereDoesntHave('shipment')->orWhereHas('shipment', fn ($s) => $s->where('shipment_status', 'pending')))
                ->whereDoesntHave('originalFulfillmentChildren', fn (Builder $c) => $this->directConflict($c)),
            'sent' => $orders->whereHas('shipment', fn ($s) => $s
                ->where('shipment_status', 'shipped')->whereNotNull('shipped_at')
                ->where(fn ($q) => $q->whereNull('tracking_number')->orWhere('tracking_number', '')))
                ->where(fn (Builder $approval) => $approval
                    ->whereHas('shipment.warehouse', fn ($w) => $w->where('code', 'FACTORY'))
                    ->orWhereHas('shipment', fn ($shipment) => $shipment
                        ->whereHas('overseaReview', fn ($r) => $r->where('status', 'approved')
                            ->whereColumn('reviewed_warehouse_id', 'shipments.warehouse_id')))),
            'progress_conflict' => $orders->where(function (Builder $q): void {
                $this->directConflict($q)
                    ->orWhereHas('originalFulfillmentChildren', fn (Builder $child) => $this->directConflict($child));
            }),
            'shipping' => $orders->whereHas('shipment', fn ($s) => $s
                ->where('shipment_status', 'shipped')->whereNotNull('tracking_number')->where('tracking_number', '!=', ''))
                ->when(OverseaShipmentCompletion::enabled(), fn (Builder $q) => $q->whereNot(fn (Builder $completed) => $completed
                    ->whereIn('order_status', ['completed', 'completed_delivered'])
                    ->whereHas('shipment.warehouse', fn ($w) => $w->whereIn('code', array_values(OverseaWarehouseReviewService::WAREHOUSE_CODE_BY_KEY))))),
            'completed' => $orders->whereIn('order_status', ['completed', 'completed_delivered']),
            default => $orders->whereRaw('1=0'),
        };
    }

    /** Automated facts classify a row only when staff has NOT chosen a primary
     * status. Legacy hold markers remain a fallback for old unmigrated rows. */
    private function withoutExplicitPrimary(Builder $orders): Builder
    {
        return $orders->where(fn (Builder $q) => $q->whereNull('workflow_status')
            ->orWhereNotIn('workflow_status', OrderManualHoldStatus::PRIMARY_CODES));
    }

    private function withoutManualPrimary(Builder $orders): Builder
    {
        return $this->withoutExplicitPrimary($this->withoutManualException($orders));
    }

    /** Legacy safety exclusion for automatic ready/review queues, never used
     * to override a deliberate staff state in a classification query. */
    private function withoutManualException(Builder $orders): Builder
    {
        return $orders
            ->where(fn (Builder $q) => $q->whereNull('workflow_status')
                ->orWhereNotIn('workflow_status', OrderManualHoldStatus::CODES))
            ->whereDoesntHave('operationalMarkers', fn ($m) => $m
                ->whereIn('marker', OrderManualHoldStatus::HOLD_MARKERS))
            ->whereDoesntHave('shipment', fn ($s) => $s->where('shipment_status', 'exception'))
            ->whereDoesntHave('fulfillmentParent', fn ($p) => $p
                ->whereIn('workflow_status', OrderManualHoldStatus::CODES)
                ->orWhereHas('operationalMarkers', fn ($m) => $m
                    ->whereIn('marker', OrderManualHoldStatus::HOLD_MARKERS)))
            ->whereDoesntHave('originalFulfillmentChildren', fn ($c) => $c
                ->whereIn('workflow_status', OrderManualHoldStatus::CODES)
                ->orWhereHas('operationalMarkers', fn ($m) => $m
                    ->whereIn('marker', OrderManualHoldStatus::HOLD_MARKERS))
                ->orWhereHas('shipment', fn ($s) => $s->where('shipment_status', 'exception')));
    }

    /** An unassigned active split leg must be reconciled individually, not
     * silently returned to the root-only allocation workbench. */
    public function unassignedSplitLeg(Builder $orders): Builder
    {
        return $orders->whereNotNull('fulfillment_parent_id')
            ->where(fn ($q) => $q->whereNull('fulfillment_role')->orWhere('fulfillment_role', '!=', 'replacement'))
            ->eligibleForOperations()
            ->where('order_status', 'pending_shipment')
            ->where('workflow_status', 'pending_allocation')
            ->where(fn ($q) => $q->whereNull('routing_warehouse_code')->orWhere('routing_warehouse_code', 'UNASSIGNED'))
            ->where(fn ($q) => $q->whereDoesntHave('shipment')
                ->orWhereHas('shipment', fn ($s) => $s->where('shipment_status', 'pending')->whereNull('shipped_at')));
    }

    /** Reusable direct-segment reconciliation predicate, excluding root roll-up. */
    private function directConflict(Builder $orders): Builder
    {
        return $orders->where(function (Builder $bad): void {
            $bad->whereHas('shipment', fn ($s) => $s->where('shipment_status', 'shipped')
                ->whereNull('shipped_at'))
                ->orWhere(function (Builder $stale): void {
                    $stale->where('order_status', 'shipped')->whereHas('shipment', fn ($s) => $s->where('shipment_status', 'pending'));
                })
                ->orWhere(function (Builder $stock): void {
                    $stock->where(fn (Builder $q) => $q->where('workflow_status', 'out_of_stock')
                        ->orWhereHas('operationalMarkers', fn ($m) => $m->whereIn('marker', ['stockout', 'domestic_stockout'])))
                        ->whereHas('shipment', fn ($s) => $s->where('shipment_status', 'shipped'));
                });
        });
    }

    /** $shipments is a Shipment model query. */
    private function withoutOverseasManualHold(Builder $orders): Builder
    {
        return $this->withoutManualException($orders)->where(fn ($q) => $q
            ->whereNull('workflow_status')
            ->orWhereNotIn('workflow_status', array_values(array_diff(OrderManualHoldStatus::PRIMARY_CODES, ['sending']))));
    }

    public function overseasReview(Builder $shipments): Builder
    {
        return $shipments->whereHas('order', fn (Builder $order) => $this->withoutOverseasManualHold(\App\Modules\Logistics\Application\AllocationCostReviewHold::exclude($order)))
            ->where('shipment_status', 'pending')->whereNull('shipped_at')->whereNotNull('warehouse_id')
            ->whereDoesntHave('overseaReview', fn ($r) => $r->whereIn('status', ['approved', 'stockout'])
                ->whereColumn('reviewed_warehouse_id', 'shipments.warehouse_id'));
    }

    public function overseasStockout(Builder $shipments): Builder
    {
        return $shipments->where('shipment_status', 'pending')->whereNull('shipped_at')
            ->where(function (Builder $q): void {
                $q->whereHas('order', fn (Builder $o) => $o->where('workflow_status', 'out_of_stock'))
                    ->orWhere(function (Builder $auto): void {
                        $auto->whereHas('order', fn (Builder $o) => $this->withoutOverseasManualHold($o))
                            ->whereHas('overseaReview', fn ($r) => $r->where('status', 'stockout')
                                ->whereColumn('reviewed_warehouse_id', 'shipments.warehouse_id'));
                    });
            });
    }

    /** A staff label never substitutes for a current-warehouse approval. */
    public function overseasReady(Builder $shipments): Builder
    {
        return $shipments->where('shipment_status', 'pending')->whereNull('shipped_at')
            ->whereHas('order', fn (Builder $o) => $this->withoutOverseasManualHold(\App\Modules\Logistics\Application\AllocationCostReviewHold::exclude($o))
                ->where('order_status', 'pending_shipment'))
            ->whereHas('overseaReview', fn ($r) => $r->where('status', 'approved')
                ->whereColumn('reviewed_warehouse_id', 'shipments.warehouse_id'));
    }
}
