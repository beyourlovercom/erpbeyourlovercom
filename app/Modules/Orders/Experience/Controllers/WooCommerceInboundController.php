<?php

namespace App\Modules\Orders\Experience\Controllers;

use App\Modules\Orders\Application\Inbound\WooCommerceInboundService;
use App\Modules\Orders\Application\Inbound\WooOrderManualSyncAccess;
use App\Modules\Orders\Application\Inbound\WooOrderReconciliationService;
use App\Modules\Orders\Application\KolOrderAccessScope;
use App\Modules\Orders\Infrastructure\Models\Order;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

final class WooCommerceInboundController
{
    public function __construct(
        private readonly WooCommerceInboundService $inbound,
        private readonly WooOrderManualSyncAccess $manualAccess,
        private readonly WooOrderReconciliationService $reconciliation,
    ) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Sync/WooCommerceInbound', [
            'connection' => $this->inbound->descriptor(),
            'summary' => $request->session()->get('woocommerce_import_summary'),
            'canImportToday' => $this->manualAccess->allows($request->user()),
            'canManage' => (bool) $request->user()?->can('sync.operate'),
        ]);
    }

    public function probe(): RedirectResponse
    {
        try {
            $result = $this->inbound->probe();

            return back()->with($result['ok'] ? 'success' : 'error', $result['ok'] ? 'WooCommerce 连接成功' : 'WooCommerce 连接失败');
        } catch (Throwable $e) {
            return back()->with('error', 'WooCommerce 连接失败：'.$e->getMessage());
        }
    }

    public function single(Request $request): RedirectResponse
    {
        $data = $request->validate(['woo_order_id' => ['required', 'integer', 'min:1']]);

        return $this->run(fn () => $this->inbound->importOne((int) $data['woo_order_id'], $request->user()));
    }

    public function refreshExisting(Request $request, Order $order): JsonResponse
    {
        abort_unless($this->manualAccess->allows($request->user()) && $request->user()?->can('orders.view'), 403);
        KolOrderAccessScope::authorize($request->user(), $order);
        try {
            $result = $this->inbound->refreshExisting($order, $request->user());

            return response()->json($result)->header('Cache-Control', 'no-store');
        } catch (DomainException $e) {
            $message = match ($e->getMessage()) {
                'WOO_REFRESH_SOURCE_MISMATCH' => '订单未关联唯一有效的官网原始订单，未执行更新。',
                'WOO_REFRESH_STALE_SOURCE' => '官网版本较旧，未覆盖当前 ERP 数据。',
                default => '官网订单数据不完整或有冲突，未执行更新。',
            };

            return response()->json(['message' => $message], 409)->header('Cache-Control', 'no-store');
        } catch (Throwable) {
            return response()->json(['message' => '官网暂不可用或更新失败，未确认的资料请勿重复提交。'], 503)
                ->header('Cache-Control', 'no-store');
        }
    }

    public function incremental(Request $request): RedirectResponse
    {
        abort_unless($this->manualAccess->allows($request->user()), 403);

        return $this->run(fn () => $this->inbound->importToday($request->user()));
    }

    public function reconcileToday(Request $request): JsonResponse
    {
        abort_unless($this->manualAccess->allows($request->user()), 403);

        try {
            return response()->json($this->reconciliation->today())->header('Cache-Control', 'no-store');
        } catch (Throwable) {
            return response()->json(['status' => 'unavailable', 'unimported_count' => null, 'message' => 'WooCommerce 对账暂不可用，请检查连接或查看同步记录'], 503);
        }
    }

    public function historical(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
        ]);

        return $this->run(fn () => $this->inbound->importHistorical($data['from'], $data['to'], $request->user()));
    }

    private function run(callable $callback): RedirectResponse
    {
        try {
            $summary = $callback();

            return back()->with('success', sprintf('导入完成：新建 %d，更新 %d，跳过 %d，失败 %d', $summary['created'], $summary['updated'], $summary['skipped'] ?? 0, $summary['failed']))
                ->with('woocommerce_import_summary', $summary);
        } catch (Throwable $e) {
            return back()->with('error', 'WooCommerce 导入失败：'.$e->getMessage());
        }
    }
}
