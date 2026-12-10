<?php

namespace App\Modules\Orders\Experience\Controllers;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditService;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\B2b\Application\Wallet\DropshippingWallet;
use App\Modules\Logistics\Application\ManualBusinessRisk;
use App\Modules\Orders\Application\KolOrderAccessScope;
use App\Modules\Orders\Application\OrderContactProjection;
use App\Modules\Orders\Application\OrderFieldRegistry;
use App\Modules\Orders\Application\OrderKind;
use App\Modules\Orders\Application\OrderWorkflowStatusPolicy;
use App\Modules\Orders\Application\OrderWorkflowStatusProjection;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class OrderOperationalArchiveController
{
    public function __construct(private readonly AuditService $audit) {}

    public function index(Request $request): Response
    {
        abort_unless($request->user()?->can('orders.view'), 403);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'in:20,50,100'],
        ]);
        // Direct archives and children suppressed by a parent archive are both
        // listed. A child with its own archive flag can be restored separately.
        $query = Order::query()->with(['owner', 'operationalArchivedByUser', 'fulfillmentParent.operationalArchivedByUser', 'shipment.warehouse', 'operationalMarkers'])
            ->whereNull('archived_at')
            ->where(function ($archived): void {
                $archived->whereNotNull('operational_archived_at')
                    ->orWhereHas('fulfillmentParent', fn ($parent) => $parent->whereNotNull('operational_archived_at'));
            });
        if (KolOrderAccessScope::isKolOnly($request->user())) {
            $query->where(function ($kol): void {
                $kol->where('order_kind', OrderKind::KolFulfillment->value)
                    ->orWhereHas('fulfillmentParent', fn ($parent) => $parent->where('order_kind', OrderKind::KolFulfillment->value));
            });
            if (KolOrderAccessScope::isOwnerOnly($request->user())) {
                $ownerId = $request->user()->getAuthIdentifier();
                $query->where(fn ($owned) => $owned->where('owner_id', $ownerId)
                    ->orWhereHas('fulfillmentParent', fn ($parent) => $parent->where('owner_id', $ownerId)));
            }
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            if (preg_match('/^dbid:(\d+)$/i', $search, $match) === 1) {
                $query->whereKey((int) $match[1]);
            } else {
                // Search must happen before pagination; a record on page 2 or 3
                // must still be reachable from the first page's search field.
                $query->where(function ($matching) use ($search): void {
                    $like = '%'.addcslashes($search, '\\%_').'%';
                    $matching->where('erp_order_id', 'like', $like)
                        ->orWhere('internal_order_number', 'like', $like)
                        ->orWhere('external_order_number', 'like', $like)
                        ->orWhereHas('address', fn ($address) => $address
                            ->where('recipient_name', 'like', $like)->orWhere('email', 'like', $like))
                        ->orWhereHas('items', fn ($items) => $items->where('sku', 'like', $like))
                        ->orWhereHas('externalReferences', fn ($refs) => $refs->where('reference', 'like', $like));
                });
            }
        }

        app(OrderContactProjection::class)->filterRequest($query, $request);
        $orders = $query->orderByRaw('COALESCE(orders.operational_archived_at, (SELECT parent.operational_archived_at FROM orders AS parent WHERE parent.id = orders.fulfillment_parent_id)) DESC')->latest('orders.id')
            ->paginate((int) ($filters['per_page'] ?? 50))->withQueryString();

        app(OrderContactProjection::class)->prime($orders->getCollection());
        $orderFields = app(OrderFieldRegistry::class)->forPage($request, $orders->getCollection(), 'grid.orders.archive.v2');

        return Inertia::render('Orders/Archive', [
            'orderFields' => $orderFields,
            'orders' => $orders->through(fn (Order $order): array => [
                'id' => $order->id,
                'erp_order_id' => $order->erp_order_id,
                ...app(OrderContactProjection::class)->for($order),
                'order_kind' => $order->order_kind?->value,
                'order_status' => $order->order_status?->value,
                'workflow_revision' => (int) $order->workflow_revision,
                'workflow_status_projection' => app(OrderWorkflowStatusProjection::class)->for($order),
                'can_change_status' => app(OrderWorkflowStatusPolicy::class)->for($order, $request->user())['can_edit'],
                'workflow_status_options' => app(OrderWorkflowStatusPolicy::class)->for($order, $request->user())['options'],
                'operational_archived_at' => ($order->operational_archived_at ?? $order->fulfillmentParent?->operational_archived_at)?->toIso8601String(),
                'archived_by' => $order->operationalArchivedByUser?->name ?? $order->fulfillmentParent?->operationalArchivedByUser?->name ?? null,
                'direct_archive' => $order->operational_archived_at !== null,
                'fulfillment_parent_id' => $order->fulfillment_parent_id,
                'owner' => $order->owner?->name,
            ])->toArray(),
            'canRestore' => (bool) ($request->user()?->can('orders.restore') || $request->user()?->can('system.permissions.manage')),
            'canChangeStatus' => (bool) $request->user()?->can('orders.edit'),
            'filters' => ['search' => $search, 'per_page' => (string) ($filters['per_page'] ?? '50')],
        ]);
    }

    private function archiveDescriptor(Request $request, Order $order): array
    {
        KolOrderAccessScope::authorize($request->user(), $order->fulfillmentParent ?? $order);
        abort_if($order->trashed() || $order->archived_at !== null, 409, '回收站订单不能进行运营归档。');
        abort_if(DropshippingWallet::linked($order), 409, '代发预存款订单须保留财务及履约证据，请通过预存账户专用流程处理。');
        abort_if($order->operational_archived_at !== null, 409, '该订单已经单独归档。');
        $children = $order->fulfillmentChildren()->orderBy('id')->pluck('id')->all();
        $shipment = $order->shipment;
        $warnings = ['订单 '.$order->erp_order_id.'：归档将退出活跃运营队列；不取消外部仓库订单、不删除历史、不改变发货事实。请确认已核实仓库情况。'];
        if ($children !== []) {
            $warnings[] = '母单归档同时移出 '.count($children).' 笔相关子单。';
        }

        return [
            'order' => $order,
            'action' => 'order_operational_archive',
            'payload' => ['order_id' => $order->id],
            'facts' => [
                'parent_id' => $order->fulfillment_parent_id,
                'children' => $children,
                'status' => $order->order_status?->value,
                'workflow_revision' => $order->workflow_revision,
                'shipment_status' => $shipment?->getRawOriginal('shipment_status'),
                'has_tracking' => filled($shipment?->tracking_number),
            ],
            'warnings' => $warnings,
        ];
    }

    private function archiveLocked(Request $request, array $descriptor, ?string $confirmation): void
    {
        $locked = $descriptor['order'];
        ManualBusinessRisk::confirm($locked, $request->user(), $descriptor['action'], $descriptor['payload'],
            $descriptor['facts'], $descriptor['warnings'], $confirmation);
        $before = ['operational_archived_at' => null, 'operational_archived_by' => null, 'archived_at' => $locked->archived_at?->toIso8601String()];
        $locked->forceFill([
            'operational_archived_at' => now(),
            'operational_archived_by' => $request->user()->getAuthIdentifier(),
        ])->save();
        $this->audit->record(
            AuditActor::user($request->user(), AuditSource::Web),
            'order.operational_archived', Order::class, $locked->id, $before,
            ['operational_archived_at' => $locked->operational_archived_at?->toIso8601String(), 'operational_archived_by' => $locked->operational_archived_by],
            'order_operational_archive_v1',
        );
    }

    public function archive(Request $request, Order $order): RedirectResponse|JsonResponse
    {
        abort_unless($request->user()?->can('orders.archive'), 403);
        $data = $request->validate(['risk_confirmation' => ['nullable', 'string', 'max:8192']]);
        DB::transaction(function () use ($request, $order, $data): void {
            $locked = Order::query()->with('fulfillmentParent')->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $this->archiveLocked($request, $this->archiveDescriptor($request, $locked), $data['risk_confirmation'] ?? null);
        });

        if ($request->expectsJson()) {
            return response()->json(['message' => '订单已归档至运营归档清单']);
        }

        return redirect()->route('orders.archive.index')->with('success', '订单已归档至运营归档清单');
    }

    /** One actor-bound confirmation for the selected batch; unchanged order facts are checked under lock. */
    public function batch(Request $request): JsonResponse
    {
        abort_unless($request->user()?->can('orders.view') && $request->user()?->can('orders.archive'), 403);
        $data = $request->validate([
            'order_ids' => ['required', 'array', 'min:1', 'max:50'],
            'order_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'risk_confirmation' => ['nullable', 'string', 'max:8192'],
        ]);
        $ids = array_map('intval', $data['order_ids']);
        $results = DB::transaction(function () use ($request, $ids, $data): array {
            $locked = Order::query()->with('fulfillmentParent')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $descriptors = [];
            $results = [];
            foreach ($ids as $id) {
                try {
                    $order = $locked->get($id);
                    abort_unless($order, 404, '订单不存在');
                    $descriptors[$id] = $this->archiveDescriptor($request, $order);
                } catch (HttpExceptionInterface $exception) {
                    $results[$id] = ['order_id' => $id, 'ok' => false,
                        'message' => $exception->getStatusCode() === 403 ? '没有权限归档该订单' : $exception->getMessage()];
                }
            }
            $selection = $ids;
            sort($selection);
            $grants = ManualBusinessRisk::confirmBatch($request->user(), 'order_operational_archive_batch',
                hash('sha256', json_encode($selection, JSON_THROW_ON_ERROR)), array_values($descriptors), $data['risk_confirmation'] ?? null);
            foreach ($descriptors as $id => $descriptor) {
                $this->archiveLocked($request, $descriptor, $grants[$id]);
                $results[$id] = ['order_id' => $id, 'ok' => true, 'message' => '已归档'];
            }

            return array_map(fn (int $id) => $results[$id], $ids);
        });

        return response()->json([
            'results' => $results,
            'success_count' => count(array_filter($results, fn (array $row): bool => $row['ok'])),
            'failed_count' => count(array_filter($results, fn (array $row): bool => ! $row['ok'])),
        ]);
    }

    public function restore(Request $request, int $order): RedirectResponse
    {
        abort_unless($request->user()?->can('orders.restore') || $request->user()?->can('system.permissions.manage'), 403);
        DB::transaction(function () use ($request, $order): void {
            $locked = Order::query()->with('fulfillmentParent')->whereKey($order)->lockForUpdate()->firstOrFail();
            KolOrderAccessScope::authorize($request->user(), $locked);
            KolOrderAccessScope::authorize($request->user(), $locked->fulfillmentParent ?? $locked);
            abort_if($locked->archived_at !== null || $locked->trashed(), 409, '回收站订单不能恢复运营。');
            abort_if($locked->fulfillment_role === Order::SUPERSEDED_FULFILLMENT_ROLE, 409, '重新分仓归档的历史履约不可恢复运营。');
            abort_if($locked->operational_archived_at === null, 409, '该订单没有独立归档记录，请恢复其主订单。');
            $before = ['operational_archived_at' => $locked->operational_archived_at?->toIso8601String(), 'operational_archived_by' => $locked->operational_archived_by];
            $locked->forceFill(['operational_archived_at' => null, 'operational_archived_by' => null])->save();
            $this->audit->record(
                AuditActor::user($request->user(), AuditSource::Web),
                'order.operational_archive_restored', Order::class, $locked->id, $before,
                ['operational_archived_at' => null, 'operational_archived_by' => null],
                'order_operational_archive_v1',
            );
        });

        return back()->with('success', '订单已恢复运营资格');
    }
}
