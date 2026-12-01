<?php

use App\Modules\Logistics\Application\OverseaManualShipmentService;
use App\Modules\Logistics\Experience\Controllers\OverseaBulkShipmentController;
use App\Modules\Logistics\Experience\Controllers\OverseaManualShipmentController;
use App\Modules\Logistics\Experience\Controllers\OverseaNonOmsManualShipmentController;
use App\Modules\Logistics\Experience\Controllers\ShipOutMorePlusManualFulfillmentController;
use App\Modules\Logistics\Experience\Middleware\RequireLogisticsExecution;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])->group(function (): void {
    Route::post('/logistics/oversea/bulk-ship/preview', [OverseaBulkShipmentController::class, 'preview'])
        ->middleware(['can:logistics.operate', RequireLogisticsExecution::class, 'throttle:100,1,erp-logistics:logistics.oversea.bulk-ship.preview:'])
        ->name('logistics.oversea.bulk-ship.preview');
    Route::post('/logistics/oversea/bulk-ship/apply', [OverseaBulkShipmentController::class, 'apply'])
        ->middleware(['can:logistics.operate', RequireLogisticsExecution::class, 'throttle:100,1,erp-logistics:logistics.oversea.bulk-ship.apply:'])
        ->name('logistics.oversea.bulk-ship.apply');
    Route::post('/logistics/oversea/orders/{order}/manual-takeover-ship', function (Request $request, Order $order, OverseaManualShipmentService $service) {
        $data = $request->validate([
            'tracking_number' => ['required', 'string', 'max:128', 'regex:~\A[A-Za-z0-9][A-Za-z0-9._:/+\-]*\z~'],
            'outbound_reference' => ['required', 'string', 'max:90', 'regex:~\A[A-Za-z0-9][A-Za-z0-9._:/+\-]*\z~'],
            'confirmed' => ['required', 'accepted'],
            'expected_workflow_revision' => ['required', 'integer', 'min:0'],
        ]);
        $result = $service->confirmNonOms($order, $data['tracking_number'], $request->user(), $data['outbound_reference'], (int) $data['expected_workflow_revision']);

        return response()->json(['status' => 'shipped', 'order_id' => (int) $result['order']->id,
            'provider_post' => false, 'website_sync' => data_get($result, 'sync.status')]);
    })->middleware(['can:logistics.operate', RequireLogisticsExecution::class, 'throttle:100,1,erp-logistics:logistics.oversea.takeover-ship:'])
        ->whereNumber('order')->name('logistics.oversea.manual-takeover-ship');
    Route::post('/logistics/oversea/orders/{order}/manual-ship', OverseaNonOmsManualShipmentController::class)
        ->middleware(['can:logistics.operate', RequireLogisticsExecution::class, 'throttle:100,1,erp-logistics:logistics.oversea.manual-non-oms:'])
        ->whereNumber('order')->name('logistics.oversea.manual-non-oms');
    Route::post('/logistics/oversea/us-3sm/orders/{order}/manual-ship', OverseaManualShipmentController::class)
        ->middleware(['can:logistics.operate', RequireLogisticsExecution::class])
        ->name('logistics.oversea.us-3sm.manual-ship');
    Route::post('/logistics/oversea/us-moreplus/orders/{order}/manual-ship', ShipOutMorePlusManualFulfillmentController::class)
        ->middleware(['can:logistics.operate', RequireLogisticsExecution::class, 'throttle:100,1,erp-logistics:logistics.oversea.us-moreplus.manual-ship:'])
        ->name('logistics.oversea.us-moreplus.manual-ship');
});
