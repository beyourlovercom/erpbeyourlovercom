<?php

namespace Tests\Unit\Orders;

use App\Modules\Orders\Application\Amazon\AmazonFbmReport;
use App\Modules\Orders\Application\Amazon\AmazonShipmentConfirmation;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AmazonFbmCodecTest extends TestCase
{
    private const HEADERS = [
        'order-id', 'order-item-id', 'purchase-date', 'sku', 'quantity-purchased', 'quantity-to-ship',
        'recipient-name', 'ship-address-1', 'ship-city', 'ship-country', 'ship-postal-code',
        'ship-address-2', 'ship-address-3', 'buyer-email',
    ];

    private function line(string $item = '000001', string $qty = '2', string $city = 'Boston'): array
    {
        return ['111-1234567-0123456', $item, '2026-12-01T09:00:00Z', '001SKU', '5', $qty,
            'Example Recipient', '100 Example St', $city, 'US', '02108', 'Unit 2', 'Building B', 'ignore@example.invalid'];
    }

    public function test_tsv_and_csv_preserve_original_item_identity_and_remaining_quantity(): void
    {
        $codec = new AmazonFbmReport;
        foreach (['txt' => "\t", 'tsv' => "\t", 'csv' => ','] as $ext => $separator) {
            $text = "\xEF\xBB\xBF".implode($separator, self::HEADERS)."\r\n"
                .implode($separator, $this->line())."\r\n"
                .implode($separator, $this->line('000002', '1'))."\r\n";
            $orders = $codec->parseText($text, $ext);
            self::assertCount(1, $orders);
            self::assertCount(2, $orders[0]['items']);
            self::assertSame('000001', $orders[0]['items'][0]['amazon_order_item_id']);
            self::assertSame('001SKU', $orders[0]['items'][0]['source_sku']);
            self::assertSame(2, $orders[0]['items'][0]['quantity']);
            self::assertSame(1, $orders[0]['items'][1]['quantity']);
            self::assertSame('02108', $orders[0]['address']['postal_code']);
            self::assertSame('Unit 2 Building B', $orders[0]['address']['address_line_2']);
            self::assertSame('2026-12-01', $orders[0]['order_date']);
            self::assertNull($orders[0]['items'][0]['reported_item_price']);
            self::assertStringNotContainsString('ignore@example.invalid', json_encode($orders));
        }
    }

    public function test_reordered_spreadsheet_rows_are_supported(): void
    {
        $headers = array_reverse(self::HEADERS);
        $orders = (new AmazonFbmReport)->parseRows($headers, [['row' => 3, 'cells' => array_reverse($this->line())]]);
        self::assertSame(3, $orders[0]['items'][0]['row']);
        self::assertSame('111-1234567-0123456', $orders[0]['external_order_number']);
    }

    public function test_duplicate_item_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('重复 Amazon 商品行编号');
        (new AmazonFbmReport)->parseRows(self::HEADERS, [['row' => 2, 'cells' => $this->line()], ['row' => 3, 'cells' => $this->line()]]);
    }

    public function test_conflicting_address_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('收件资料或日期不一致');
        (new AmazonFbmReport)->parseRows(self::HEADERS, [['row' => 2, 'cells' => $this->line()], ['row' => 3, 'cells' => $this->line('000002', '1', 'Miami')]]);
    }

    public function test_zero_remaining_quantity_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('quantity-to-ship');
        (new AmazonFbmReport)->parseRows(self::HEADERS, [['row' => 2, 'cells' => $this->line('000001', '0')]]);
    }

    public function test_missing_remaining_quantity_header_is_rejected_even_when_purchased_quantity_exists(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('quantity-to-ship');
        (new AmazonFbmReport)->parseRows(array_values(array_diff(self::HEADERS, ['quantity-to-ship'])), []);
    }

    private function shipment(): array
    {
        return [
            'order-id' => '111-1234567-0123456', 'order-item-id' => '000001',
            'quantity' => 1, 'ship-date' => '2026-12-02', 'carrier-code' => 'USPS',
            'carrier-name' => '', 'tracking-number' => '000000123', 'ship-method' => 'Priority Mail',
        ];
    }

    public function test_confirmation_uses_original_id_exact_quantity_and_tracking(): void
    {
        $line = $this->shipment();
        $result = (new AmazonShipmentConfirmation)->encode([$line, [...$line, 'tracking-number' => '000000456']]);
        $lines = explode("\r\n", $result);
        self::assertSame(implode("\t", AmazonShipmentConfirmation::HEADERS), $lines[0]);
        self::assertSame("111-1234567-0123456\t000001\t1\t2026-12-02\tUSPS\t\t000000123\tPriority Mail", $lines[1]);
        self::assertStringContainsString('000000456', $lines[2]);
    }

    public function test_confirmation_rejects_duplicate_package_lines(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('重复同一订单商品和包裹');
        (new AmazonShipmentConfirmation)->encode([$this->shipment(), $this->shipment()]);
    }

    public function test_confirmation_rejects_missing_tracking(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('tracking-number');
        (new AmazonShipmentConfirmation)->encode([[...$this->shipment(), 'tracking-number' => '']]);
    }

    public function test_confirmation_rejects_injected_tab(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new AmazonShipmentConfirmation)->encode([[...$this->shipment(), 'tracking-number' => "123\t456"]]);
    }

    public function test_confirmation_rejects_formula(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new AmazonShipmentConfirmation)->encode([[...$this->shipment(), 'tracking-number' => '=1+1']]);
    }

    public function test_owner_supplied_23_column_sample_and_current_official_columns(): void
    {
        $file = dirname(__DIR__, 2).'/Fixtures/Amazon/amazon-orders-sample.txt';
        self::assertSame('1fac34b2fa39b22c3b799a08760c5067d2e59ee0d06e89756207e3d9cdebb96f', hash_file('sha256', $file));
        $codec = new AmazonFbmReport;
        $orders = $codec->parseText(file_get_contents($file), 'txt');
        self::assertCount(2, $orders);
        self::assertCount(2, $orders[0]['items']);
        self::assertCount(1, $orders[1]['items']);
        self::assertSame(4, array_sum(array_merge(...array_map(fn ($o) => array_column($o['items'], 'quantity'), $orders))));
        self::assertSame('10000000000001', $orders[0]['items'][0]['amazon_order_item_id']);
        self::assertSame('00000', $orders[0]['address']['postal_code']);
        self::assertCount(28, explode("\t", trim($codec->template())));
        $lines = explode("\n", trim(file_get_contents($file)));
        $headers = explode("\t", array_shift($lines));
        $extended = [implode("\t", [...AmazonFbmReport::TEMPLATE_HEADERS, 'sales-channel'])];
        foreach ($lines as $line) {
            $record = array_combine($headers, explode("\t", $line));
            $extended[] = implode("\t", array_map(fn ($key) => $record[$key] ?? '', [...AmazonFbmReport::TEMPLATE_HEADERS, 'sales-channel']));
        }
        self::assertSame($orders, $codec->parseText(implode("\n", $extended), 'tsv'));
    }
}
