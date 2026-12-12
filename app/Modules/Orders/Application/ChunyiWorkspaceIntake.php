<?php

namespace App\Modules\Orders\Application;

use App\Modules\Logistics\Application\OverseaFiles\ProviderXlsxTableReader;
use App\Modules\Orders\Application\Amazon\AmazonFbmAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ChunyiWorkspaceIntake
{
    public function __construct(private readonly OrderOmsBatchImport $imports, private readonly ChunyiWorkspaceQuote $quotes, private readonly ProviderXlsxTableReader $reader, private readonly AmazonFbmAdapter $amazon) {}

    public function read(UploadedFile $file, string $format): array
    {
        if ($format === 'amazon_fbm') {
            $rows = [];
            foreach ($this->amazon->read($file) as $o) {
                foreach ($o['items'] as $i) {
                    $rows[] = ['external_order_number' => $o['external_order_number'], 'order_date' => $o['order_date'], ...$o['address'], 'sku' => $i['source_sku'], 'quantity' => (string) $i['quantity'], 'amazon_order_item_id' => $i['amazon_order_item_id']];
                }
            }

            return $rows;
        }
        $ext = strtolower($file->getClientOriginalExtension());
        if (in_array($ext, ['csv', 'tsv', 'txt'], true)) {
            $stream = fopen($file->getRealPath(), 'rb');
            try {
                $delimiter = $ext === 'csv' ? ',' : "\t";
                $h = fgetcsv($stream, 0, $delimiter, '"', '');
                if (! $h) {
                    throw ValidationException::withMessages(['file' => '空白订单文件。']);
                }
                $h[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $h[0]);
                $data = ['headers' => $h, 'rows' => []];
                $n = 1;
                while (($cells = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
                    if (++$n > OrderOmsBatchImport::MAX_ROWS + 1) {
                        throw ValidationException::withMessages(['file' => '单次最多 2000 行。']);
                    }
                    $data['rows'][] = ['row' => $n, 'cells' => $cells];
                }
            } finally {
                fclose($stream);
            }
        } else {
            $data = $this->reader->read($file);
        }
        $h = $data['headers'];
        $aliases = ['订单号' => 'external_order_number', '日期' => 'order_date', 'ds' => 'order_date', '下单日期' => 'order_date', '收件人' => 'recipient_name', '电话号码' => 'phone', '电话' => 'phone', '国家' => 'country', '州' => 'province_state', '城市' => 'city', '地址' => 'address_line_1', '地址2' => 'address_line_2', '邮编' => 'postal_code', '数量' => 'quantity', 'SKU' => 'sku', '备注' => 'order_note'];
        $h = array_map(fn ($v) => $aliases[trim($v)] ?? trim($v), $h);
        if (count(array_unique($h)) !== count($h) || array_diff(['external_order_number', 'sku', 'quantity'], $h)) {
            throw ValidationException::withMessages(['file' => '缺少明确订单号、SKU 或数量列。请使用标准模板。']);
        }
        $out = [];
        foreach ($data['rows'] as $r) {
            if (count($r['cells']) > count($h) && collect(array_slice($r['cells'], count($h)))->contains(fn ($v) => trim((string) $v) !== '')) {
                throw ValidationException::withMessages(['file' => '文件存在超出表头的字段。']);
            }
            $entry = array_combine($h, array_pad(array_slice($r['cells'], 0, count($h)), count($h), ''));
            if (! collect($entry)->contains(fn ($v) => trim((string) $v) !== '')) {
                continue;
            }
            $out[] = array_intersect_key($entry, array_flip(OrderOmsBatchImport::FIELDS));
        }

        return $out;
    }

    public function run(array $input, $actor, ?string $token = null, array $sourceContext = []): array
    {
        ChunyiWorkspaceAccess::authorize($actor);
        if (count($input) < 1 || count($input) > OrderOmsBatchImport::MAX_ROWS) {
            throw ValidationException::withMessages(['rows' => '请提供 1–2000 个商品行。']);
        }

        return DB::transaction(function () use ($input, $actor, $token, $sourceContext) {
            $partner = ChunyiWorkspaceAccess::partner();
            $q = $this->quotes->current($token !== null);
            if (! $q['revision']) {
                throw ValidationException::withMessages(['quote' => $q['message']]);
            }
            $lookup = collect($q['rows'])->groupBy(fn ($r) => mb_strtolower($r['sku']));
            $rows = [];
            $provenance = [];
            foreach ($input as $i => $entry) {
                if (! $sourceContext && preg_match('/^WC-(CY|MTZN)-/i', trim((string) ($entry['external_order_number'] ?? '')))) {
                    throw ValidationException::withMessages(['rows' => 'WooCommerce 来源编号必须通过经销商同步审核入口。']);
                }
                $match = $lookup->get(mb_strtolower(trim((string) ($entry['sku'] ?? ''))));
                if (! $match || $match->count() !== 1) {
                    throw ValidationException::withMessages(['rows' => '第 '.($i + 1).' 行 SKU 未匹配唯一有效合作报价。']);
                }
                $p = $match->first();
                $entry = array_intersect_key($entry, array_flip([...OrderOmsBatchImport::FIELDS, 'amazon_order_item_id']));
                $entry['sku'] = $p['sku'];
                $entry['unit_price'] = (string) $p['unit_price'];
                $entry['currency'] = 'USD';
                $entry['owner'] = '';
                if (filled($entry['amazon_order_item_id'] ?? null)) {
                    $provenance[$i + 2] = ['amazon_order_item_id' => $entry['amazon_order_item_id'], 'amazon_source_sku' => $p['sku'], 'amazon_imported_quantity' => (int) ($entry['quantity'] ?? 0)];
                }
                $rows[] = ['row' => $i + 2, 'cells' => array_map(fn ($key) => (string) ($entry[$key] ?? ''), OrderOmsBatchImport::FIELDS)];
            }
            $path = tempnam(sys_get_temp_dir(), 'cy-intake-');
            try {
                chmod($path, 0600);
                file_put_contents($path, json_encode(['headers' => OrderOmsBatchImport::FIELDS, 'rows' => $rows, 'provenance' => $provenance, 'quote_revision' => $q['revision'], ...($sourceContext ? ['source_context' => $sourceContext] : [])], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                $file = new UploadedFile($path, 'cy-canonical.json', 'application/json', null, true);
                if ($token !== null) {
                    return $this->imports->commit($file, $token, $actor, 'collaboration', (int) $partner->id, 'chunyi_canonical');
                }
                $r = $this->imports->inspect($file, $actor, 'collaboration', (int) $partner->id, 'chunyi_canonical');
                unset($r['orders']);
                $r['quote_revision'] = $q['revision'];

                return $r;
            } finally {
                unlink($path);
            }
        }, 3);
    }
}
