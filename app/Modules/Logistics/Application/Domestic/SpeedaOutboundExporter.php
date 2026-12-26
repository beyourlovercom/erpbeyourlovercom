<?php

namespace App\Modules\Logistics\Application\Domestic;

use App\Modules\Logistics\Application\OverseaFiles\WarehouseOrderReference;
use App\Modules\Logistics\Application\WarehouseFinalSkuResolver;
use App\Modules\Logistics\Application\WarehouseSkuPresentation;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Support\Countries\CountryStandard;
use App\Support\Countries\UsStateStandard;
use DomainException;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

final class SpeedaOutboundExporter
{
    private const TEMPLATE = 'resources/logistics/templates/speeda-outbound-v1.xlsx';
    // Official 2026-10-26 4PX template: Y SKU, Z manufacturer barcode, AA blank.

    public function __construct(
        private readonly WarehouseOrderReference $references,
        private readonly DomesticDispatchEligibility $eligibility,
        private readonly WarehouseFinalSkuResolver $finalSkus,
    ) {}

    /** @return list<string> */
    public function blockers(Order $order, string $providerLabel = '速达'): array
    {
        $reviewBlockers = $this->eligibility->exportBlockers($order);
        if ($reviewBlockers !== []) {
            return $reviewBlockers;
        }
        $order->loadMissing(['address', 'items', 'externalReferences']);
        $address = $order->address;
        $missing = [];

        try {
            $reference = trim($this->references->warehouse($order));
        } catch (DomainException) {
            $reference = '';
        }

        $checks = [
            '客户单号' => $reference,
            '目的国家' => trim((string) $address?->country),
            '收件人姓名' => trim((string) $address?->recipient_name),
            '城市' => trim((string) $address?->city),
            '联系地址' => trim(implode(' ', array_filter([
                trim((string) $address?->address_line_1),
                trim((string) $address?->address_line_2),
            ]))),
            '收件人电话' => trim((string) $address?->phone),
            '收件人邮编' => trim((string) $address?->postal_code),
        ];

        foreach ($checks as $label => $value) {
            if ($value === '') {
                $missing[] = $label;
            }
        }
        if ((int) $order->items->sum('quantity') <= 0) {
            $missing[] = '申报品数量1';
        }
        if ((bool) config('warehouse_final_sku.require_verified_mapping')) {
            array_push($missing, ...$this->finalSkus->blockers($order));
        } elseif ($order->items->contains(fn ($item): bool => ! WarehouseSkuPresentation::verified($item))) {
            $missing[] = '实际发货 SKU 未登记或与分仓结果不一致';
        }

        return $missing;
    }

    /**
     * Business-continuity export: invalid orders are isolated instead of blocking
     * the valid daily batch.
     *
     * @param  Collection<int,Order>  $orders
     * @return array{bytes:string,exported_count:int,blocked:list<array{order_id:int,erp_order_id:?string,reasons:list<string>}>}
     */
    public function exportReady(Collection $orders, string $providerLabel = '速达'): array
    {
        $ready = collect();
        $blocked = [];

        foreach ($orders as $order) {
            $reasons = $this->blockers($order, $providerLabel);
            if ($reasons === []) {
                try {
                    $this->references->reserveWarehouse($order);
                    $ready->push($order);
                    continue;
                } catch (DomainException $e) {
                    $reasons[] = $e->getMessage();
                }
            }

            $blocked[] = [
                'order_id' => (int) $order->getKey(),
                'erp_order_id' => $order->erp_order_id,
                'reasons' => $reasons,
            ];
        }

        if ($ready->isEmpty()) {
            $summary = collect($blocked)
                ->take(5)
                ->map(fn (array $row): string => ($row['erp_order_id'] ?: '#'.$row['order_id']).'：'.implode('、', $row['reasons']))
                ->implode('；');
            throw new DomainException('没有可安全导出的'.$providerLabel.'订单。'.$summary);
        }

        return [
            'bytes' => $this->export($ready, $providerLabel),
            'exported_count' => $ready->count(),
            'blocked' => $blocked,
        ];
    }

    /** @param Collection<int,Order> $orders */
    public function export(Collection $orders, string $providerLabel = '速达'): string
    {
        if ($orders->isEmpty()) {
            throw new DomainException('当前没有可导出的'.$providerLabel.'待发货订单。');
        }
        // Direct export callers may not bypass the same per-order gate.
        foreach ($orders as $order) {
            $reasons = $this->eligibility->exportBlockers($order);
            if ($reasons !== []) {
                throw new DomainException($order->erp_order_id.'：'.implode('、', $reasons));
            }
            $this->references->reserveWarehouse($order);
        }

        $path = base_path(self::TEMPLATE);
        if (! is_file($path)) {
            throw new RuntimeException('国内物流商 24 列基础模板未安装。');
        }

        $book = IOFactory::load($path);
        $sheet = $book->getSheetByName('标准上传格式');
        if (! $sheet) {
            throw new RuntimeException('4PX / 纬狮共享模板缺少“标准上传格式”工作表。');
        }

        $speeda = $providerLabel === '速达';
        if ($speeda) {
            $this->enableSpeeda27Columns($sheet);
        }
        $lastColumn = $speeda ? 'AA' : 'X';
        $countryMap = $this->countryMap($book);
        $highest = $sheet->getHighestDataRow();
        if ($highest > 2) {
            $sheet->removeRow(3, $highest - 2);
        }

        $orders = $orders->values();
        foreach ($orders as $index => $order) {
            $row = $index + 2;
            if ($row > 2) {
                $sheet->insertNewRowBefore($row, 1);
                $sheet->duplicateStyle($sheet->getStyle('A2:'.$lastColumn.'2'), "A{$row}:{$lastColumn}{$row}");
                for ($colIndex = 1; $colIndex <= ($speeda ? 27 : 24); $colIndex++) {
                    $column = Coordinate::stringFromColumnIndex($colIndex);
                    $sheet->setCellValue("{$column}{$row}", $sheet->getCell("{$column}2")->getValue());
                }
            }

            $order->loadMissing(['address', 'items.product', 'externalReferences']);
            $address = $order->address;
            $countryCode = CountryStandard::forWrite($address?->country, 'country') ?? '';
            $country = $countryMap[$countryCode] ?? $countryCode;
            $quantity = max(1, (int) $order->items->sum('quantity'));
            $taxId = self::verifiedShipperTaxId($order);

            // Preserve existing A:X mappings; 4PX-specific Y:AA fields are applied below.
            $sheet->setCellValueExplicit("A{$row}", $this->references->warehouse($order), DataType::TYPE_STRING);
            $sheet->setCellValue("B{$row}", '');
            $sheet->setCellValue("C{$row}", '');
            $sheet->setCellValueExplicit("D{$row}", $country, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("E{$row}", trim((string) $address?->recipient_name), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("F{$row}", trim((string) UsStateStandard::forAddress($countryCode, $address?->province_state)), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("G{$row}", trim((string) $address?->city), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("H{$row}", trim(implode(' ', array_filter([
                trim((string) $address?->address_line_1),
                trim((string) $address?->address_line_2),
            ]))), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("I{$row}", trim((string) $address?->phone), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("J{$row}", trim((string) $address?->email), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("K{$row}", trim((string) $address?->postal_code), DataType::TYPE_STRING);

            // Explicit owner freeze: these fields must be blank rather than guessed.
            $sheet->setCellValue("M{$row}", '');
            $sheet->setCellValue("N{$row}", '');
            $sheet->setCellValue("P{$row}", '');
            $sheet->setCellValue("Q{$row}", $quantity);

            if ($taxId !== null) {
                $sheet->setCellValueExplicit("W{$row}", 'IOSS', DataType::TYPE_STRING);
                $sheet->setCellValueExplicit("X{$row}", $taxId, DataType::TYPE_STRING);
            } else {
                $sheet->setCellValue("W{$row}", '');
                $sheet->setCellValue("X{$row}", '');
            }

            if ($speeda && $order->items->count() <= 2) {
                try {
                    $facts = SpeedaCustomsRules::declarations($order);
                } catch (RuntimeException) {
                    // Preserve existing manual Excel flow where order-level valuation needs review.
                    $facts = [];
                }
                if ($facts !== []) {
                    foreach ($order->items->values() as $i => $item) {
                        $fact = $facts[$item->id];
                        [$en, $zh, $pick, $amount, $qty] = $i === 0 ? ['M', 'N', 'O', 'P', 'Q'] : ['R', 'S', 'T', 'U', 'V'];
                        $sheet->setCellValueExplicit($en.$row, $fact['title'], DataType::TYPE_STRING);
                        $sheet->setCellValueExplicit($zh.$row, $fact['chinese_title'], DataType::TYPE_STRING);
                        $sheet->setCellValueExplicit($pick.$row, $this->finalSkus->forShipment($order->shipment, $item), DataType::TYPE_STRING);
                        $sheet->setCellValue($amount.$row, (float) $fact['total_amount']);
                        $sheet->setCellValue($qty.$row, (int) $item->quantity);
                    }
                }
            }

            if ($speeda) {
                [$sku, $barcode] = $this->optionalIdentifiersForOrder($order);
                $sheet->setCellValueExplicit("Y{$row}", $sku, DataType::TYPE_STRING);
                $sheet->setCellValueExplicit("Z{$row}", $barcode, DataType::TYPE_STRING);
                $sheet->setCellValueExplicit("AA{$row}", '', DataType::TYPE_STRING);
            }

            $this->assertRequired($order, $row, [
                'A' => '客户单号',
                'D' => '目的国家',
                'E' => '收件人姓名',
                'G' => '城市',
                'H' => '联系地址',
                'I' => '收件人电话',
                'K' => '收件人邮编',
                'Q' => '申报品数量1',
            ], $sheet, $providerLabel);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'domestic-provider-outbound-');
        if ($tmp === false) {
            throw new RuntimeException('无法创建国内物流商导出临时文件。');
        }
        try {
            (new Xlsx($book))->save($tmp);
            $bytes = file_get_contents($tmp);
        } finally {
            $book->disconnectWorksheets();
            @unlink($tmp);
        }
        if (! is_string($bytes)) {
            throw new RuntimeException('无法读取国内物流商导出文件。');
        }

        return $bytes;
    }

    /**
     * Optional 4PX identifiers for all destination countries.
     * Y is a single unambiguous fulfillment SKU; Z is its verified product barcode.
     * Missing or ambiguous data must NEVER block an otherwise valid order.
     *
     * @return array{0:string,1:string}
     */
    private function optionalIdentifiersForOrder(Order $order): array
    {
        $order->loadMissing(['items.product']);
        $items = $order->items;
        if ($items->isEmpty()) {
            return ['', ''];
        }

        $skuList = $items->map(fn ($item): string => $this->finalSkus->forShipment($order->shipment, $item))->all();
        $uniqueSkus = array_values(array_unique($skuList));
        // One Y/Z pair cannot represent multiple different SKUs or an unknown item.
        if (count($uniqueSkus) !== 1 || $uniqueSkus[0] === '') {
            return ['', ''];
        }

        $sku = $uniqueSkus[0];
        $productId = (int) ($items->first()?->product_id ?? 0);
        $warehouseId = (int) $order->shipment?->warehouse_id;
        $verifiedMapping = $productId > 0 && $warehouseId > 0
            ? $this->finalSkus->mapped($productId, $warehouseId)
            : null;
        if ($verifiedMapping !== null && strcasecmp($verifiedMapping, $sku) === 0
            && $items->every(fn ($item): bool => (int) $item->product_id === $productId
                && ((bool) config('warehouse_final_sku.require_verified_mapping')
                    || (filled($item->final_sku) && strcasecmp(trim((string) $item->final_sku), $sku) === 0)))) {
            $barcode = trim((string) $items->first()->product?->barcode_69);

            return [$sku, preg_match('/^[0-9]{8,14}$/D', $barcode) === 1 ? $barcode : ''];
        }

        $matches = Product::query()->where('sku', $sku)->limit(2)->get(['id', 'barcode_69']);
        if ($matches->count() !== 1) {
            return [$sku, ''];
        }

        $product = $matches->first();
        foreach ($items as $item) {
            // Never use a different linked product's barcode for a fulfillment SKU.
            if ($item->product_id !== null && (int) $item->product_id !== (int) $product->id) {
                return [$sku, ''];
            }
        }

        $barcode = trim((string) $product->barcode_69);

        return [$sku, preg_match('/^[0-9]{8,14}$/D', $barcode) === 1 ? $barcode : ''];
    }

    private function enableSpeeda27Columns($sheet): void
    {
        $sheet->duplicateStyle($sheet->getStyle('X1'), 'Y1:AA1');
        $sheet->duplicateStyle($sheet->getStyle('X2'), 'Y2:AA2');
        foreach (['Y' => '商家产品识别码', 'Z' => '制造商产品识别码', 'AA' => '国际标准商品编码'] as $column => $title) {
            $sheet->setCellValueExplicit($column.'1', $title, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit($column.'2', '', DataType::TYPE_STRING);
        }
        $sheet->getColumnDimension('Y')->setWidth(22);
        $sheet->getColumnDimension('Z')->setWidth(25);
        $sheet->getColumnDimension('AA')->setWidth(24);
    }

    /** @return array<string,string> */
    private function countryMap(Spreadsheet $book): array
    {
        $sheet = $book->getSheetByName('国家对照表');
        if (! $sheet) {
            return [];
        }
        $map = [];
        for ($row = 2; $row <= $sheet->getHighestDataRow(); $row++) {
            $code = strtoupper(trim((string) $sheet->getCell("A{$row}")->getFormattedValue()));
            $english = trim((string) $sheet->getCell("C{$row}")->getFormattedValue());
            if ($code !== '' && $english !== '') {
                $map[$code] = $english;
            }
        }

        return $map;
    }

    public static function verifiedShipperTaxId(Order $order): ?string
    {
        // No tax-id evidence is currently persisted by the Woo inbound contract.
        // Support an explicit future evidence reference without guessing from country/order text.
        $reference = $order->externalReferences
            ->first(fn ($row) => in_array(strtolower((string) $row->provider), ['ioss', 'woocommerce_ioss'], true))
            ?->reference;
        $value = strtoupper(trim((string) $reference));

        return preg_match('/\AIM[A-Z0-9]{6,32}\z/', $value) === 1 ? $value : null;
    }

    /** @param array<string,string> $required */
    private function assertRequired(Order $order, int $row, array $required, $sheet, string $providerLabel): void
    {
        $missing = [];
        foreach ($required as $column => $label) {
            if (trim((string) $sheet->getCell("{$column}{$row}")->getFormattedValue()) === '') {
                $missing[] = $label;
            }
        }
        if ($missing !== []) {
            throw new DomainException("订单 {$order->erp_order_id} 缺少{$providerLabel}必填字段：".implode('、', $missing));
        }
    }
}
