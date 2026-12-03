<?php

namespace App\Modules\Orders\Experience\Controllers;

use App\Modules\Logistics\Application\OverseaFiles\ProviderXlsxWriter;
use App\Modules\Logistics\Application\WarehouseSkuPresentation;
use App\Modules\Orders\Application\Amazon\AmazonFbmAdapter;
use App\Modules\Orders\Application\KolOrderAccessScope;
use App\Modules\Orders\Application\OrderKind;
use App\Modules\Orders\Application\OrderOmsAvailability;
use App\Modules\Orders\Application\OrderOmsBatchImport;
use App\Modules\Orders\Application\OrderService;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Orders\Infrastructure\Models\OrderCollaborationPartner;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class OrderOmsTransferController
{
    public function __construct(
        private readonly OrderOmsBatchImport $import,
        private readonly OrderService $orders,
        private readonly ProviderXlsxWriter $writer,
    ) {}

    private function pilot(Request $request, string $mode = 'export'): void
    {
        $allowed = match ($mode) {
            'preview' => OrderOmsAvailability::importPreview($request->user()),
            'commit' => OrderOmsAvailability::import($request->user()),
            default => OrderOmsAvailability::export($request->user()),
        };
        abort_unless($allowed, 404);
    }

    public function template(Request $request): Response
    {
        KolOrderAccessScope::authorizeCreate($request->user(), OrderKind::Customer);
        $this->pilot($request, 'preview');

        if ($request->query('source_format') === 'amazon_fbm') {
            abort_unless(AmazonFbmAdapter::enabled(), 404);

            return response(app(\App\Modules\Orders\Application\Amazon\AmazonFbmReport::class)->template(), 200, [
                'Content-Type' => 'text/tab-separated-values; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="Amazon-FBM-Unshipped-Orders-Template.txt"',
                'Cache-Control' => 'no-store, private',
            ]);
        }

        return response($this->import->template(), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="BYL-ERP-Order-Import-Template-V2.xlsx"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function preview(Request $request): JsonResponse
    {
        KolOrderAccessScope::authorizeCreate($request->user(), OrderKind::Customer);
        $this->pilot($request, 'preview');
        try {
            $payload = $request->validate([
                'file' => ['required', 'file', $request->input('source_format') === 'amazon_fbm' ? 'extensions:txt,tsv,csv,xlsx' : 'extensions:xlsx', 'max:5120'],
                'source_format' => ['nullable', Rule::in(['standard', 'amazon_fbm'])],
                'amazon_mapping' => ['nullable', 'string', 'max:524288'],
                'import_type' => ['required', Rule::in(OrderOmsBatchImport::IMPORT_TYPES)],
                'partner_id' => ['nullable', 'integer', 'min:1'],
            ]);
            KolOrderAccessScope::authorizeCreate($request->user(), OrderOmsBatchImport::importKind($payload['import_type']));
            [$format, $mapping] = $this->importContext($payload);
            $result = $this->import->inspect($payload['file'], $request->user(), $payload['import_type'], isset($payload['partner_id']) ? (int) $payload['partner_id'] : null, $format, $mapping);
            unset($result['orders']);

            return response()->json($result);
        } catch (ValidationException $e) {
            return response()->json(['message' => '导入预检失败', 'errors' => $e->errors()], 422);
        }
    }

    public function confirm(Request $request): JsonResponse
    {
        KolOrderAccessScope::authorizeCreate($request->user(), OrderKind::Customer);
        $this->pilot($request, 'commit');
        try {
            $payload = $request->validate([
                'file' => ['required', 'file', $request->input('source_format') === 'amazon_fbm' ? 'extensions:txt,tsv,csv,xlsx' : 'extensions:xlsx', 'max:5120'],
                'source_format' => ['nullable', Rule::in(['standard', 'amazon_fbm'])],
                'amazon_mapping' => ['nullable', 'string', 'max:524288'],
                'token' => ['required', 'string', 'max:8000'],
                'import_type' => ['required', Rule::in(OrderOmsBatchImport::IMPORT_TYPES)],
                'confirm' => ['required', 'accepted'],
                'partner_id' => ['nullable', 'integer', 'min:1'],
            ]);

            KolOrderAccessScope::authorizeCreate($request->user(), OrderOmsBatchImport::importKind($payload['import_type']));

            [$format, $mapping] = $this->importContext($payload);

            return response()->json($this->import->commit($payload['file'], $payload['token'], $request->user(), $payload['import_type'], isset($payload['partner_id']) ? (int) $payload['partner_id'] : null, $format, $mapping));
        } catch (ValidationException $e) {
            return response()->json(['message' => '批量创建失败，请重新预检', 'errors' => $e->errors()], 422);
        }
    }

    private function importContext(array $payload): array
    {
        $format = $payload['source_format'] ?? 'standard';
        if ($format !== 'amazon_fbm') {
            return ['standard', []];
        }
        abort_unless(AmazonFbmAdapter::enabled(), 404);
        if ($payload['import_type'] !== 'collaboration') {
            throw ValidationException::withMessages(['import_type' => 'Amazon FBM 仅支持合作订单。']);
        }
        $mapping = json_decode($payload['amazon_mapping'] ?? '', true);
        if (! is_array($mapping) || ! array_is_list($mapping) || count($mapping) > 2000) {
            throw ValidationException::withMessages(['amazon_mapping' => '请读取文件并确认 SKU 映射及结算价格。']);
        }

        return [$format, $mapping];
    }

    public function amazonFields(Request $request, AmazonFbmAdapter $adapter): JsonResponse
    {
        abort_unless(AmazonFbmAdapter::enabled(), 404);
        KolOrderAccessScope::authorizeCreate($request->user(), OrderKind::Customer);
        $this->pilot($request, 'preview');
        $data = $request->validate([
            'file' => ['required', 'file', 'extensions:txt,tsv,csv,xlsx', 'max:5120'],
            'partner_id' => ['required', 'integer', 'min:1'],
        ]);
        if (! OrderCollaborationPartner::query()->whereKey($data['partner_id'])->where('is_active', true)->whereNotNull('identity_prefix')->exists()) {
            throw ValidationException::withMessages(['partner_id' => '请选择启用且有编号缩写的合作商。']);
        }
        try {
            $orders = $adapter->read($data['file']);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['file' => '无法读取 Amazon 待发货报表，请核对原始文件格式和字段。']);
        }
        $skus = collect($orders)->flatMap(fn ($order) => array_column($order['items'], 'source_sku'))->unique()->values();
        $products = Product::query()->whereIn(\Illuminate\Support\Facades\DB::raw('LOWER(sku)'), $skus->map(fn ($sku) => mb_strtolower($sku))->all())
            ->get(['sku'])->groupBy(fn ($product) => mb_strtolower($product->sku));
        $mapping = $skus->map(function ($sku) use ($products) {
            $matches = $products->get(mb_strtolower($sku));

            return ['source_sku' => $sku, 'erp_sku' => $matches?->count() === 1 ? $matches->first()->sku : '',
                'unit_price' => '', 'currency' => ''];
        })->all();

        return response()->json(['mapping' => $mapping, 'order_count' => count($orders)]);
    }

    public function export(Request $request): Response
    {
        $this->pilot($request);

        // Selected orders take precedence over the current grid filters. A checkbox
        // selects a canonical ERP order, not just one of its SKU item rows.
        $selected = $request->query('selected_order_ids');
        if ($selected !== null) {
            if (! is_string($selected)
                || preg_match('/^[1-9][0-9]*(?:,[1-9][0-9]*){0,199}$/D', $selected) !== 1) {
                abort(422, '已选订单必须为 1–200 个有效的 ERP 订单 ID。');
            }
            $ids = array_map('intval', explode(',', $selected));
            if (count(array_unique($ids)) !== count($ids)) {
                abort(422, '选中的订单不能重复。');
            }
            $filters = KolOrderAccessScope::scopeFilters($request->user(), []);
            $filters['oms_selected_ids'] = $ids;
            // An inaccessible, archived or stale ID must never be silently
            // replaced with unrelated current-filter orders.
            if ($this->orders->list($filters, 200)->total() !== count($ids)) {
                abort(422, '部分已选订单不存在或当前账号无权导出，请重新勾选。');
            }
        } else {
            $filters = $request->only(['search', 'source_type', 'order_status', 'workflow_status', 'view']);
            $filters = KolOrderAccessScope::scopeFilters($request->user(), $filters);
        }
        $sortFields = ['order_number', 'date', 'source', 'status'];
        $filters['oms_sort'] = in_array($request->query('sort'), $sortFields, true) ? $request->query('sort') : 'date';
        $filters['oms_direction'] = $request->query('direction') === 'asc' ? 'asc' : 'desc';
        $filters['oms_numeric_contains'] = true;
        $columns = [];
        foreach ([
            'order_number', 'sku', 'quantity', 'product_names', 'source', 'date',
            'recipient', 'country', 'warehouse', 'status', 'tracking', 'owner',
            'city', 'postal_code', 'carrier', 'external_number',
        ] as $key) {
            $input = $selected === null ? $request->query('grid_'.$key) : null;
            if (is_string($input) && trim($input) !== '') {
                $columns['grid_'.$key] = mb_substr(trim($input), 0, 80);
            }
        }
        $filters['oms_grid_columns'] = $columns;
        $headers = [
            'ERP订单号', '来源订单号', '下单日期', '来源', 'SKU', 'SKU数量', '订单总件数', '整单SKU×数量',
            '产品名称', '商品行金额', '币种', '收件人', '电话', '国家', '州/省', '城市', '邮编',
            '地址第1行', '地址第2行', '工作状态', '仓库', '物流商', '渠道', '物流单号', '发货时间', '负责人', '订单备注',
        ];
        if ($request->query('format') === 'csv') {
            return response()->streamDownload(function () use ($filters, $headers, $columns): void {
                $handle = fopen('php://output', 'w');
                fwrite($handle, "\xEF\xBB\xBF");
                fputcsv($handle, $headers);
                foreach ($this->orders->exportBatched($filters) as $order) {
                    foreach ($this->exportRows($order, $columns) as $raw) {
                        $line = array_map(function ($value): string {
                            $text = (string) ($value ?? '');

                            // Neutralize Excel formula injection in untrusted text cells.
                            return preg_match('/^\s*[=+@-]/u', $text) ? "'".$text : $text;
                        }, $raw);
                        fputcsv($handle, $line);
                    }
                }
                fclose($handle);
            }, 'BYL-ERP-Orders-'.now()->format('Ymd').'.csv', [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Cache-Control' => 'no-store, private',
            ]);
        }

        $rows = [];
        $orderCount = 0;
        foreach ($this->orders->exportBatched($filters) as $order) {
            if (++$orderCount > 2000) {
                throw ValidationException::withMessages(['export' => '单次 XLSX 导出最多 2000 张订单，请缩小筛选范围；更多订单请使用 CSV 导出。']);
            }
            foreach ($this->exportRows($order, $columns) as $row) {
                if (count($rows) >= 5000) {
                    throw ValidationException::withMessages(['export' => 'XLSX 单次最多 5000 个 SKU 商品行，请缩小筛选范围或使用 CSV 导出。']);
                }
                $rows[] = $row;
            }
        }

        return response($this->writer->write('ERP订单', $headers, $rows), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="BYL-ERP-Orders-'.now()->format('Ymd').'.xlsx"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** @return list<list<mixed>> */
    private function exportRows(Order $order, array $lineFilters = []): array
    {
        $allItems = $order->items->sortBy('id')->values();
        $all = $allItems->map(fn ($item) => WarehouseSkuPresentation::sku($item).' × '.$item->quantity)->implode('; ');
        $totalUnits = $allItems->sum('quantity');
        // Match the same SKU-line filters shown by the grid, while retaining
        // the original order total in each output row.
        $sku = mb_strtolower((string) ($lineFilters['grid_sku'] ?? ''));
        $name = mb_strtolower((string) ($lineFilters['grid_product_names'] ?? ''));
        $qtyText = (string) ($lineFilters['grid_quantity'] ?? '');
        $items = $allItems->filter(function ($item) use ($sku, $name, $qtyText): bool {
            if ($sku !== '' && ! str_contains(mb_strtolower(WarehouseSkuPresentation::sku($item)), $sku)) {
                return false;
            }
            if ($name !== '' && ! str_contains(mb_strtolower((string) $item->product_summary), $name)) {
                return false;
            }
            if ($qtyText !== '' && (int) $item->quantity !== (int) $qtyText) {
                return false;
            }

            return true;
        })->values();
        $rows = [];
        $emptyHistoric = $allItems->isEmpty() && $sku === '' && $name === '' && $qtyText === '';
        foreach ($emptyHistoric ? [null] : $items as $item) {
            $rows[] = [
                $order->erp_order_id, $order->external_order_number, $order->order_date?->toDateString(),
                $order->source_type->value,
                $item ? WarehouseSkuPresentation::sku($item) : null, $item?->quantity, $items->isEmpty() ? null : $totalUnits,
                $all, $item?->product_summary,
                $item?->line_revenue, $order->currency,
                $order->address?->recipient_name, $order->address?->phone,
                $order->address?->country, $order->address?->province_state, $order->address?->city,
                $order->address?->postal_code, $order->address?->address_line_1, $order->address?->address_line_2,
                $order->workflow_status ?: $order->order_status->value,
                $order->shipment?->warehouse?->name, $order->shipment?->carrier,
                $order->shipment?->service, $order->shipment?->tracking_number,
                $order->shipment?->shipped_at?->toDateTimeString(), $order->owner?->name, $order->order_note,
            ];
        }

        return $rows;
    }
}
