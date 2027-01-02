<?php

namespace App\Modules\Logistics\Application\Email;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Logistics\Infrastructure\Models\Shipment;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/** Independent tracking-ready automation. Existing immutable shipment audit is
 * the transactional source; the separate worker materializes only tagged,
 * committed events of the active epoch and calls a dedicated transport once. */
final class ShippingEmailCenter
{
    public const EVENT_KEY = 'shipping_notice_v1';

    public const ACTIONS = [
        'shipment.marked_shipped', 'shipment.tracking_updated', 'shipment.fulfillment_draft_saved',
        'shipment.ca_oms_tracking_staged', 'shipment.us_ny_oms_tracking_staged',
        'shipment.de_oms_tracking_staged', 'shipment.moreplus_oms_tracking_staged',
        'speeda.manual_readback.applied', 'speeda.auto_readback.applied',
    ];

    public static function runtimeReady(?string $sender = null): bool
    {
        return config('shipping_email.enabled') === true && config('shipping_email.sender_identity_verified') === true
            && config('shipping_email.duplicate_channels_reviewed') === true && config('shipping_mail_transport.enabled') === true
            && ($sender === null ? ShippingSenderDirectory::verifiedAddresses() !== [] : ShippingSenderDirectory::verified($sender));
    }

    public function settings(?User $actor = null): array
    {
        $row = Schema::hasTable('shipping_email_settings') ? DB::table('shipping_email_settings')->where('id', 1)->first() : null;
        $template = $row?->template_id ? DB::table('shipping_email_templates')->where('id', $row->template_id)->first() : null;

        $sender = (string) ($row?->sender ?? ShippingSenderDirectory::DEFAULT);
        $scope = ShippingNoticeScope::fromStorage($row?->scope_rules ?? null);

        return ['enabled' => (bool) ($row?->enabled ?? false), 'runtime_ready' => self::runtimeReady($sender),
            'sender' => $sender, 'sender_choices' => app(ShippingSenderDirectory::class)->choices($actor, $sender),
            'scope_rules' => $scope, 'scope_channels' => ShippingNoticeScope::choices(),
            'activation_id' => $row?->activation_id, 'template_id' => $row?->template_id, 'activated_at' => $row?->activated_at,
            'subject' => $template?->subject ?? ShippingNoticeTemplate::defaults()['subject'],
            'html' => $template?->html ?? ShippingNoticeTemplate::defaults()['html'],
            'plain' => $template?->plain ?? ShippingNoticeTemplate::defaults()['plain']];
    }

    public function save(array $data, int $actor): void
    {
        $template = ShippingNoticeTemplate::validate($data);
        $enabled = ($data['enabled'] ?? false) === true;
        $prior = DB::table('shipping_email_settings')->where('id', 1)->first();
        $previous = (string) ($prior?->sender ?? ShippingSenderDirectory::DEFAULT);
        $previousScope = ShippingNoticeScope::fromStorage($prior?->scope_rules ?? null);
        $scope = array_key_exists('scope_rules', $data) ? ShippingNoticeScope::validate($data['scope_rules']) : $previousScope;
        $sender = $data['sender'] ?? $previous;
        $user = User::find($actor);
        // A provider outage/revoked manual mailbox cannot prevent stopping an
        // already selected lane; it still cannot authorize an arbitrary new sender.
        $retainingDisabled = $enabled === false && $sender === $previous && ShippingSenderDirectory::valid($sender);
        if (! is_string($sender) || (! $retainingDisabled && ! app(ShippingSenderDirectory::class)->selectable($sender, $user))) {
            throw new InvalidArgumentException('请选择已有授权邮箱；建议邮箱未验证时仅可保存关闭状态。');
        }
        if ($enabled && ! self::runtimeReady($sender)) {
            throw new InvalidArgumentException('正式自动通知尚未授权/验证，不能启用。模板可以先保存。');
        }
        DB::transaction(function () use ($template, $enabled, $actor, $sender, $previous, $scope, $previousScope): void {
            DB::table('shipping_email_settings')->insertOrIgnore(['id' => 1, 'enabled' => false, 'created_at' => now(), 'updated_at' => now()]);
            $row = DB::table('shipping_email_settings')->where('id', 1)->lockForUpdate()->first();
            if ($row->sender !== $previous) {
                throw new InvalidArgumentException('发件设置已变化，请刷新。');
            }
            $rowScope = ShippingNoticeScope::fromStorage($row->scope_rules);
            if ($rowScope !== $previousScope) {
                throw new InvalidArgumentException('物流通知范围已变化，请刷新。');
            }
            if ($enabled && ($row->sender !== $sender || $rowScope !== $scope)) {
                throw new InvalidArgumentException('先关闭并保存新的发件邮箱或物流通知范围，再启用。');
            }
            $revision = ShippingNoticeTemplate::revision($template);
            DB::table('shipping_email_templates')->insertOrIgnore([...$template, 'revision' => $revision, 'created_by' => $actor, 'created_at' => now()]);
            $templateId = DB::table('shipping_email_templates')->where('revision', $revision)->value('id');
            $newEpoch = $enabled && ! $row->enabled;
            DB::table('shipping_email_settings')->where('id', 1)->update(['enabled' => $enabled, 'sender' => $sender, 'scope_rules' => ShippingNoticeScope::encode($scope), 'template_id' => $templateId, 'updated_by' => $actor, 'updated_at' => now(),
                'activation_id' => $newEpoch ? (string) Str::uuid() : ($enabled ? $row->activation_id : null),
                'activated_at' => $newEpoch ? now() : ($enabled ? $row->activated_at : null)]);
            if (! $enabled) {
                DB::table('shipping_email_tasks')->where('status', 'pending')->update(['status' => 'cancelled', 'result_code' => 'AUTO_DISABLED', 'updated_at' => now()]);
            }
        });
    }

    /** Merge into existing audit after metadata. No new write, no SMTP, no
     * provider calls or additional business dependency in the shipment path. */
    public function auditMarker(Shipment $shipment, string $source, ?string $previousTracking = null): array
    {
        if (! self::runtimeReady()) {
            return [];
        }
        try {
            $row = DB::table('shipping_email_settings')->where('id', 1)->first();
            if (! $row?->enabled || ! $row->activation_id || ! $row->template_id || ! self::runtimeReady((string) $row->sender)) {
                return [];
            }
            $tracking = trim((string) $shipment->tracking_number);
            if ($tracking === '') {
                return [];
            } // nothing acquired
            // Prior authoritative staged labels, even before activation, were
            // already acquired. A later confirmation must not backfill them.
            if ($source === 'manual_confirm_ship' && $this->previousAuthoritative($shipment)) {
                return [];
            }
            $identity = ShippingNoticeScope::identity($shipment);
            $scope = ShippingNoticeScope::fromStorage($row->scope_rules);
            if (! $identity || ! ShippingNoticeScope::allows($scope, $identity['order_type'], $identity['logistics_channel'])) {
                return [];
            }
            $key = (string) config('app.key');
            if ($key === '') {
                return [];
            }
            $marker = ['activation_id' => $row->activation_id, 'template_id' => (int) $row->template_id, 'sender' => $row->sender, 'transport_version' => 2, 'source' => $source,
                'shipment_id' => (int) $shipment->id, 'fulfillment_order_id' => (int) $shipment->order_id,
                ...$identity, 'scope_version' => ShippingNoticeScope::VERSION, 'scope_rules' => $scope, 'scope_hash' => ShippingNoticeScope::hash($scope)];
            try {
                if (! ShippingNoticeTracking::valid($tracking)) {
                    throw new DomainException('TRACKING_INVALID');
                }
                $snapshot = ShippingNoticeSnapshot::forShipment($shipment);
                if ($snapshot['order_type'] !== $identity['order_type'] || $snapshot['logistics_channel'] !== $identity['logistics_channel']) {
                    throw new DomainException('SCOPE_OR_CLASSIFICATION_CHANGED');
                }
                $marker += ['root_order_id' => $snapshot['root_order_id'], 'package_key' => $snapshot['package_key'], 'package_instance' => $snapshot['package_instance'], 'fingerprint' => $snapshot['fingerprint']];
            } catch (DomainException $e) {
                // Skips have a durable record but never hold up the actual order.
                $marker += ['root_order_id' => (int) $shipment->order_id,
                    'package_key' => hash_hmac('sha256', 'skipped:'.$shipment->id.'|'.strtoupper($tracking), $key),
                    'package_instance' => hash_hmac('sha256', 'skipped-instance:'.$shipment->id, $key), 'fingerprint' => str_repeat('0', 64), 'skip_reason' => $e->getMessage()];
            }

            return [self::EVENT_KEY => $marker];
        } catch (Throwable $e) {
            Log::warning('shipping_notice.capture_unavailable', ['exception_type' => $e::class]);

            return [];
        }
    }

    private function previousAuthoritative(Shipment $shipment): bool
    {
        $generation = ShippingNoticeSnapshot::generation($shipment);
        $events = DB::table('audit_records')->where('entity_id', (string) $shipment->id)->where('id', '>', $generation)
            ->whereIn('action', self::ACTIONS)->orderByDesc('id')->get(['action', 'after']);
        foreach ($events as $event) {
            $after = json_decode($event->after ?? '{}', true);
            if ($event->action === 'shipment.fulfillment_draft_saved' && ($after['tracking_entry_authoritative'] ?? false) !== true && ($after['tracking_entry_authoritative'] ?? null) !== 1) {
                continue;
            }
            if (ShippingNoticeTracking::valid((string) ($after['tracking_number'] ?? ''))) {
                return true;
            }
        }

        return false;
    }

    /** Only active-epoch tagged committed events; never sweep old order rows. */
    public function materialize(): int
    {
        if (! self::runtimeReady()) {
            return 0;
        }

        return DB::transaction(function (): int {
            $settings = DB::table('shipping_email_settings')->where('id', 1)->lockForUpdate()->first();
            if (! $settings?->enabled || ! $settings->activation_id || ! self::runtimeReady((string) $settings->sender)) {
                return 0;
            }
            $activeScope = ShippingNoticeScope::fromStorage($settings->scope_rules);
            $events = DB::table('audit_records as a')->leftJoin('shipping_email_tasks as t', 't.audit_id', '=', 'a.id')
                ->whereNull('t.id')->where('a.created_at', '>=', $settings->activated_at)->whereIn('a.action', self::ACTIONS)
                ->where('a.after->'.self::EVENT_KEY.'->activation_id', $settings->activation_id)
                ->orderBy('a.id')->limit(50)->get(['a.id', 'a.after', 'a.created_at']);
            $count = 0;
            foreach ($events as $event) {
                $after = json_decode($event->after, true, 64, JSON_THROW_ON_ERROR);
                $m = $after[self::EVENT_KEY] ?? null;
                if (! is_array($m) || ($m['activation_id'] ?? null) !== $settings->activation_id || ($m['sender'] ?? null) !== $settings->sender || ($m['transport_version'] ?? null) !== 2 || ! isset($m['template_id'],$m['root_order_id'],$m['fulfillment_order_id'],$m['shipment_id'],$m['package_key'],$m['package_instance'],$m['fingerprint'])) {
                    continue;
                }
                // Only markers issued under the current exact scope/epoch;
                // old unclassified evidence cannot become pending on upgrade.
                if (! is_array($m['scope_rules'] ?? null) || ! ShippingNoticeScope::snapshotValid($m, $activeScope)) {
                    continue;
                }
                $code = $m['skip_reason'] ?? null;
                if (! $code && Carbon::parse($event->created_at)->lt(now()->subDay())) {
                    $code = 'EVENT_EXPIRED';
                }
                if (! $code && DB::table('shipping_email_tasks')->whereNotNull('dispatch_key')->where(fn ($q) => $q->where('dispatch_key', $m['package_key'])->orWhere('package_instance', $m['package_instance']))->exists()) {
                    $code = 'PACKAGE_ALREADY_REGISTERED';
                }
                $dispatch = $code ? null : $m['package_key'];
                DB::table('shipping_email_tasks')->insert(['audit_id' => $event->id, 'activation_id' => $m['activation_id'], 'template_id' => $m['template_id'], 'sender' => $m['sender'], 'transport_version' => 2,
                    'root_order_id' => $m['root_order_id'], 'fulfillment_order_id' => $m['fulfillment_order_id'], 'shipment_id' => $m['shipment_id'],
                    'scope_version' => $m['scope_version'], 'order_type' => $m['order_type'], 'logistics_channel' => $m['logistics_channel'],
                    'scope_rules' => ShippingNoticeScope::encode($m['scope_rules']), 'scope_hash' => $m['scope_hash'],
                    'package_key' => $m['package_key'], 'package_instance' => $m['package_instance'], 'dispatch_key' => $dispatch, 'fingerprint' => $m['fingerprint'],
                    'status' => $code ? 'skipped' : 'pending', 'result_code' => $code, 'created_at' => now(), 'updated_at' => now()]);
                $count++;
            }

            return $count;
        });
    }

    private function update(int $id, array $values): void
    {
        DB::table('shipping_email_tasks')->where('id', $id)->whereIn('status', ['sending', 'submitted', 'uncertain'])->update([...$values, 'updated_at' => now()]);
    }

    private function observe(object $task, array $receipt): void
    {
        $state = $receipt['state'] ?? 'unavailable';
        if (in_array($state, ['unavailable', 'not_found'], true)) {
            // Unknown submission is never retried. Readback can later resolve it.
            if ($task->status === 'sending') {
                $this->update($task->id, ['status' => 'uncertain', 'result_code' => 'SEND_UNCERTAIN']);
            }

            return;
        }
        if (($receipt['idempotency_key'] ?? null) !== $task->dispatch_key || ($receipt['sender'] ?? null) !== $task->sender || ($receipt['reply_to'] ?? null) !== ShippingNoticeTemplate::REPLY_TO || ! is_string($receipt['request_hash'] ?? null)
            || ! is_string($task->request_hash) || ! hash_equals($task->request_hash, $receipt['request_hash'])) {
            $this->update($task->id, ['status' => 'uncertain', 'result_code' => 'RECEIPT_IDENTITY_MISMATCH']);

            return;
        }
        if ($state === 'accepted' && is_int($receipt['accepted_at'] ?? null) && $receipt['accepted_at'] > 0 && $receipt['accepted_at'] <= time() + 60) {
            $this->update($task->id, ['status' => 'accepted', 'result_code' => 'SMTP_ACCEPTED', 'accepted_at' => Carbon::createFromTimestampUTC($receipt['accepted_at'])]);
        } elseif (in_array($state, ['queued', 'sending'], true)) {
            $this->update($task->id, ['status' => 'submitted', 'result_code' => 'PROVIDER_PENDING']);
        } elseif ($state === 'failed') {
            $this->update($task->id, ['status' => 'failed', 'result_code' => 'PROVIDER_FAILED_NO_RETRY']);
        } else {
            $this->update($task->id, ['status' => 'uncertain', 'result_code' => 'SEND_UNCERTAIN']);
        }
    }

    public function drain(ShippingMailTransport $transport): array
    {
        $stats = ['materialized' => 0, 'attempts' => 0, 'readbacks' => 0];
        if (! Schema::hasTable('shipping_email_tasks')) {
            return $stats;
        }
        // A process interrupted after claim cannot be automatically reclaimed.
        DB::table('shipping_email_tasks')->where('transport_version', 2)->where('status', 'sending')->where('claimed_at', '<', now()->subMinutes(5))
            ->update(['status' => 'uncertain', 'result_code' => 'INTERRUPTED_NO_RETRY', 'updated_at' => now()]);
        foreach (DB::table('shipping_email_tasks')->where('transport_version', 2)->whereIn('status', ['submitted', 'uncertain'])->whereNotNull('request_hash')->where('claimed_at', '>=', now()->subDays(7))->orderBy('updated_at')->orderBy('id')->limit(10)->get() as $task) {
            try {
                $this->observe($task, $transport->status($task->dispatch_key));
                $stats['readbacks']++;
            } catch (Throwable) {/* no duplicate submission */
            } finally {
                DB::table('shipping_email_tasks')->where('id', $task->id)->whereIn('status', ['submitted', 'uncertain'])->update(['updated_at' => now()]);
            }
        }
        if (! self::runtimeReady()) {
            return $stats;
        }
        $stats['materialized'] = $this->materialize();
        $settings = DB::table('shipping_email_settings')->where('id', 1)->first();
        if (! $settings?->enabled || ! $settings->activation_id || ! self::runtimeReady((string) $settings->sender)) {
            return $stats;
        }
        foreach (DB::table('shipping_email_tasks')->where('transport_version', 2)->where('status', 'pending')->where('activation_id', $settings->activation_id)->orderBy('id')->limit(30)->get() as $task) {
            // Atomic claim before any provider call. No retry after this claim.
            // The provider's independent spool has a 60-second send deadline.
            // Serialize the in-flight window across ERP worker processes; a blast
            // of labels must wait in ERP instead of overflowing that spool.
            $claimed = DB::transaction(function () use ($task): bool {
                $active = DB::table('shipping_email_settings')->where('id', 1)->lockForUpdate()->first();
                if (! $active?->enabled || $active->activation_id !== $task->activation_id || $active->sender !== $task->sender || ! self::runtimeReady((string) $task->sender)) {
                    return false;
                }
                if (DB::table('shipping_email_tasks')->whereIn('status', ['sending', 'submitted', 'uncertain'])->where('claimed_at', '>=', now()->subSeconds(75))->exists()) {
                    return false;
                }

                return DB::table('shipping_email_tasks')->where('id', $task->id)->where('status', 'pending')->update(['status' => 'sending', 'claimed_at' => now(), 'updated_at' => now()]) === 1;
            });
            if (! $claimed) {
                break;
            }
            $task->status = 'sending';
            try {
                $current = DB::table('shipping_email_settings')->where('id', 1)->first();
                if (! $current?->enabled || $current->activation_id !== $task->activation_id || $current->sender !== $task->sender || ! self::runtimeReady((string) $task->sender)) {
                    throw new DomainException('AUTO_DISABLED');
                }
                $activeScope = ShippingNoticeScope::fromStorage($current->scope_rules);
                if (! ShippingNoticeScope::snapshotValid((array) $task, $activeScope)) {
                    throw new DomainException('SCOPE_OR_CLASSIFICATION_CHANGED');
                }
                if (Carbon::parse($task->created_at)->lt(now()->subDay())) {
                    throw new DomainException('EVENT_EXPIRED');
                }
                $shipment = Shipment::query()->find($task->shipment_id);
                if (! $shipment) {
                    throw new DomainException('PACKAGE_IDENTITY_UNVERIFIED');
                }
                $snapshot = ShippingNoticeSnapshot::forShipment($shipment);
                if ($snapshot['order_type'] !== $task->order_type || $snapshot['logistics_channel'] !== $task->logistics_channel) {
                    throw new DomainException('SCOPE_OR_CLASSIFICATION_CHANGED');
                }
                if (! hash_equals($task->fingerprint, $snapshot['fingerprint']) || ! hash_equals($task->package_key, $snapshot['package_key'])) {
                    throw new DomainException('PACKAGE_OR_RECIPIENT_CHANGED');
                }
                $template = DB::table('shipping_email_templates')->where('id', $task->template_id)->first();
                if (! $template) {
                    throw new DomainException('TEMPLATE_UNAVAILABLE');
                }
                $payload = [...ShippingNoticeTemplate::render((array) $template, $snapshot), 'sender' => $task->sender];
                $task->request_hash = ShippingMailPrivateTransport::requestHash($payload, $task->dispatch_key);
                if (! $task->request_hash) {
                    throw new DomainException('MESSAGE_INVALID');
                }
                $this->update($task->id, ['request_hash' => $task->request_hash]); // durable before possible POST
                $stats['attempts']++;
                $this->observe($task, $transport->submit($payload, $task->dispatch_key));
            } catch (DomainException $e) {
                $this->update($task->id, ['status' => 'skipped', 'result_code' => $e->getMessage()]);
            } catch (Throwable $e) {
                // Unknown after the durable claim is an investigation state, not a retry.
                $this->update($task->id, ['status' => 'uncertain', 'result_code' => 'SEND_UNCERTAIN']);
                Log::warning('shipping_notice.send_unavailable', ['exception_type' => $e::class]);
            }
        }

        return $stats;
    }

    public function records(int $size = 50): array
    {
        if (! Schema::hasTable('shipping_email_tasks')) {
            return [];
        }

        return DB::table('shipping_email_tasks as t')->leftJoin('orders as o', 'o.id', '=', 't.root_order_id')
            ->orderByDesc('t.id')->limit(min(100, max(1, $size)))
            ->get(['t.id', 't.root_order_id', 't.fulfillment_order_id', 't.shipment_id', 'o.external_order_number', 'o.erp_order_id', 't.status', 't.sender', 't.order_type', 't.logistics_channel', 't.result_code', 't.created_at', 't.accepted_at'])
            ->map(fn ($r) => (array) $r)->all();
    }
}
