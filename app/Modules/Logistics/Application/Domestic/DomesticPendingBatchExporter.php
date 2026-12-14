<?php

namespace App\Modules\Logistics\Application\Domestic;

use App\Modules\Finance\Application\AccountingFxSnapshotBridgeService;
use App\Modules\Finance\Application\DecimalMoney;
use App\Modules\Logistics\Application\CarrierServiceCatalog;
use App\Modules\Logistics\Application\ManualBusinessRisk;
use App\Modules\Logistics\Application\OverseaFiles\WarehouseOrderReference;
use App\Modules\Logistics\Application\WarehouseFinalSkuResolver;
use App\Modules\Orders\Application\DomesticReviewAmountResolver;
use App\Modules\Orders\Application\KolOrderAccessScope;
use App\Modules\Orders\Infrastructure\Models\Order;
use DomainException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

final class DomesticPendingBatchExporter
{
    public function __construct(
        private readonly WarehouseOrderReference $references,
        private readonly DomesticReviewAmountResolver $amounts,
        private readonly AccountingFxSnapshotBridgeService $fx,
        private readonly CarrierServiceCatalog $carriers,
        private readonly DomesticDispatchEligibility $eligibility,
        private readonly WarehouseFinalSkuResolver $finalSkus,
    ) {}

    /** @return array{ready: Collection, blocked: list<string>} */
    public function partition(Collection $orders): array
    {
        return $this->partitionInternal($orders, []);
    }

    private function partitionInternal(Collection $orders, array $confirmedIds): array
    {
        $ready = collect();
        $blocked = [];
        foreach ($orders as $order) {
            $reasons = $this->eligibility->exportBlockers($order, in_array((int) $order->id, $confirmedIds, true));
            if ($reasons === []) {
                $reasons = $this->finalSkus->blockers($order);
            }
            if ($reasons === []) {
                $order->loadMissing(['financials', 'fulfillmentParent.financials']);
                try {
                    $this->usdAmount($order);
                } catch (DomainException $error) {
                    $reasons[] = $error->getMessage();
                }
            }
            if ($reasons === []) {
                $ready->push($order);
            } else {
                $blocked[] = ($order->erp_order_id ?: '#'.$order->getKey()).'：'.implode('、', $reasons);
            }
        }

        return ['ready' => $ready, 'blocked' => $blocked];
    }

    /** @param Collection<int,Order> $orders */
    public function export(Collection $orders, bool $requireAll = false): string
    {
        return $this->build($orders, false, $requireAll);
    }

    /** @param Collection<int,Order> $orders */
    public function exportSkuMerged(Collection $orders, bool $requireAll = false): string
    {
        return $this->build($orders, true, $requireAll);
    }

    /** Explicitly selected stockout orders only. No status, stock or provider writes. */
    public function exportConfirmedStockout(Collection $orders, bool $merged, Authenticatable $actor, ?string $confirmation): array
    {
        abort_unless(DB::transactionLevel() > 0, 500, '导出确认必须处于业务事务内。');
        $descriptors = [];
        $ids = $orders->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        foreach ($orders as $order) {
            KolOrderAccessScope::authorize($actor, $order);
            $order->loadMissing(['shipment.warehouse', 'items.product', 'address', 'operationalMarkers', 'financials', 'fulfillmentParent.financials', 'procurementOrder']);
            $shortage = $order->workflow_status === 'out_of_stock'
                || $order->operationalMarkers->contains(fn ($m) => in_array($m->marker, ['domestic_stockout', 'stockout'], true));
            abort_unless($shortage, 409, '缺货状态已变化，请刷新后重新选择。');
        }
        $partition = $this->partitionInternal($orders, $ids);
        abort_if($partition['ready']->isEmpty(), 422, '没有可导出的订单。'.implode('；', array_slice($partition['blocked'], 0, 10)));
        foreach ($partition['ready'] as $order) {
            $descriptors[] = [
                'order' => $order, 'action' => 'stockout_export',
                'payload' => ['format' => $merged ? 'merged' : 'standard', 'selected_ids' => $ids],
                'facts' => ['order' => $order->getAttributes(), 'shipment' => $order->shipment->getAttributes(),
                    'address' => $order->address?->getAttributes(), 'items' => $order->items->sortBy('id')->values()->map(fn ($i) => [
                        'item' => $i->getAttributes(), 'resolved_sku' => $this->finalSkus->forShipment($order->shipment, $i),
                    ])->all(), 'markers' => $order->operationalMarkers->sortBy('id')->values()->toArray(),
                    'amount' => $this->usdAmount($order)],
                'warnings' => ['ERP 仍有缺货记录。请确认实际库存及发货安排，本次仅生成员工核实的订单表，不登记发货、不改库存、不提交仓库。'],
            ];
        }
        $fileScope = hash('sha256', json_encode([$ids, $merged], JSON_THROW_ON_ERROR));
        $grants = ManualBusinessRisk::confirmBatch($actor, 'domestic_stockout_export', $fileScope, $descriptors, $confirmation);
        foreach ($descriptors as $d) {
            ManualBusinessRisk::confirm($d['order'], $actor, $d['action'], $d['payload'], $d['facts'], $d['warnings'], $grants[$d['order']->id]);
        }
        $ready = $partition['ready'];

        return ['bytes' => $this->build($ready, $merged, true, $ready->pluck('id')->map(fn ($id) => (int) $id)->all()),
            'exported_count' => $ready->count(), 'blocked' => $partition['blocked']];
    }

    private function usdAmount(Order $order): string
    {
        $amount = $this->amounts->resolve($order);
        if ($amount['amount'] === null) {
            return '';
        }
        if ($amount['currency'] === 'USD' || bccomp($amount['amount'], '0', 2) === 0) {
            return $amount['amount'].' USD';
        }

        // The review amount comes from the parent for split shipments.
        $origin = $order->fulfillment_parent_id !== null ? ($order->fulfillmentParent ?? $order) : $order;
        $snapshot = $this->fx->preview($origin, 'USD', cachedOnly: true);
        if (! ($snapshot['available'] ?? false)
            || ($snapshot['transaction_currency'] ?? null) !== $amount['currency']) {
            throw new DomainException(($order->erp_order_id ?: '#'.$order->getKey())
                .'：缺少有效 ERP '.$amount['currency'].' → USD 汇率，请检查订单汇率及 ERP 汇率设置。');
        }

        return DecimalMoney::round(DecimalMoney::multiply(
            $amount['amount'], $snapshot['transaction_to_usd_rate'],
        )).' USD';
    }

    /** @param Collection<int,Order> $orders */
    private function build(Collection $orders, bool $skuMerged, bool $requireAll, array $confirmedIds = []): string
    {
        if ($orders->isEmpty()) {
            throw new DomainException('当前没有可导出的国内待发货订单。');
        }

        $partition = $this->partitionInternal($orders, $confirmedIds);
        $eligible = $partition['ready'];
        if (($requireAll && $partition['blocked'] !== []) || $eligible->isEmpty()) {
            throw new DomainException('存在不可导出的国内待发货订单。'.implode('；', array_slice($partition['blocked'], 0, 10)));
        }

        // Resolve all amounts before creating a workbook; never emit a mislabeled currency.
        $usdAmounts = [];
        foreach ($eligible as $order) {
            $order->loadMissing(['financials', 'fulfillmentParent.financials']);
            $usdAmounts[$order->getKey()] = $this->usdAmount($order);
        }

        $maxItems = max(1, (int) $eligible->max(fn (Order $order) => $order->items->count()));
        $headers = [
            'ERP订单号', '客户单号', '物流商', '服务', 'Tracking',
            '收件人', '电话', 'Email', '国家/地区', '州/省', '城市', '邮编', '地址',
        ];
        if ($skuMerged) {
            array_push($headers, 'SKU', '数量');
        } else {
            for ($i = 1; $i <= $maxItems; $i++) {
                $headers[] = $i === 1 ? 'SKU' : "SKU{$i}";
                $headers[] = $i === 1 ? '数量' : "数量{$i}";
            }
        }
        $headers[] = '金额';
        $headers[] = '物流备注';

        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('ERP批量发货登记');
        $sheet->fromArray([$headers]);

        foreach ($eligible as $index => $order) {
            $row = $index + 2;
            $order->loadMissing(['address', 'items', 'shipment', 'externalReferences']);
            $shipment = $order->shipment;
            if (! $shipment || $shipment->shipment_status !== 'pending') {
                continue;
            }

            try {
                $reference = $this->references->warehouse($order);
            } catch (DomainException) {
                $reference = '';
            }

            $address = $order->address;
            $values = [
                (string) $order->erp_order_id,
                $reference,
                ($shipment->carrier_selection_source === 'manual' || app(DomesticCarrierDefaults::class)->ready($order)) ? $this->carriers->carrierDisplayName((string) $shipment->carrier) : '',
                ($shipment->carrier_selection_source === 'manual' || app(DomesticCarrierDefaults::class)->ready($order)) ? (string) $shipment->service : '',
                '',
                (string) $address?->recipient_name,
                (string) $address?->phone,
                (string) $address?->email,
                (string) $address?->country,
                (string) $address?->province_state,
                (string) $address?->city,
                (string) $address?->postal_code,
                trim(implode(' ', array_filter([(string) $address?->address_line_1, (string) $address?->address_line_2]))),
            ];
            $items = $order->items->sortBy('id')->values();
            if ($skuMerged) {
                $values[] = $items->map(fn ($item): string => $this->finalSkus->forShipment($shipment, $item))->implode("\n");
                $values[] = $items->map(fn ($item): string => (string) (int) $item->quantity)->implode("\n");
                $sheet->getRowDimension($row)->setRowHeight(max(15, $items->count() * 16));
            } else {
                foreach ($items as $item) {
                    $values[] = $this->finalSkus->forShipment($shipment, $item);
                    $values[] = (string) (int) $item->quantity;
                }
                for ($i = $items->count(); $i < $maxItems; $i++) {
                    $values[] = '';
                    $values[] = '';
                }
            }
            $values[] = $usdAmounts[$order->getKey()];
            $values[] = (string) $shipment->logistics_note;
            foreach ($values as $column => $value) {
                $sheet->setCellValueExplicit([$column + 1, $row], $value, DataType::TYPE_STRING);
            }
        }

        $sheet->freezePane('A2');
        for ($column = 1; $column <= count($headers); $column++) {
            $sheet->getColumnDimensionByColumn($column)->setAutoSize(true);
        }
        if ($skuMerged) {
            $sheet->getStyle('N2:O'.($eligible->count() + 1))->getAlignment()->setWrapText(true);
            $sheet->getColumnDimension('N')->setAutoSize(false)->setWidth(28);
            $sheet->getColumnDimension('O')->setAutoSize(false)->setWidth(12);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'domestic-pending-batch-');
        if ($tmp === false) {
            throw new RuntimeException('无法创建国内待发货批量表临时文件。');
        }

        try {
            (new Xlsx($book))->save($tmp);
            $bytes = file_get_contents($tmp);
        } finally {
            $book->disconnectWorksheets();
            @unlink($tmp);
        }

        if (! is_string($bytes)) {
            throw new RuntimeException('无法读取国内待发货批量表。');
        }

        return $bytes;
    }
}
