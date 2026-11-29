<?php

namespace App\Modules\Kol\Application\Email;

use App\Modules\Kol\Application\Contracts\AffiliateWpGateway;
use RuntimeException;
use Throwable;

final class WooEmailInventory
{
    public function __construct(private AffiliateWpGateway $gateway) {}

    public function read(): array
    {
        try {
            $descriptor = $this->gateway->descriptor();
            if (! ($descriptor['configured'] ?? false)) {
                return ['status' => 'unavailable', 'items' => []];
            }
            $items = [];
            $seen = [];
            $cursor = null;
            for ($page = 0; $page < 10; $page++) {
                $response = $this->gateway->snapshot('woo-email-settings', $cursor);
                $data = $response->data;
                if (! $response->ok || $response->connectionKey !== ($descriptor['connection_key'] ?? null) || ! is_array($data) || ! is_array($data['items'] ?? null) || ! array_key_exists('next_cursor', $data)) {
                    throw new RuntimeException('Invalid inventory response');
                }
                foreach ($data['items'] as $item) {
                    if (! is_array($item) || ($item['provider'] ?? null) !== 'woocommerce' || ! is_string($item['source_id'] ?? null) || ! preg_match('/^[a-z0-9_-]+$/D', $item['source_id']) || isset($seen[$item['source_id']]) || ! is_array($item['fields'] ?? null)) {
                        throw new RuntimeException('Invalid email identity');
                    }
                    $seen[$item['source_id']] = true;
                    // Project only display/config fields. Never persist or proxy unknown option values.
                    $row = array_intersect_key($item, array_flip(['source_id', 'label', 'description', 'runtime_enabled', 'is_manual', 'recipient', 'content_type', 'current_editor', 'editor_label', 'revision', 'settings_writable']));
                    $row['id'] = 'woo:'.$item['source_id'];
                    $row['provider'] = 'WooCommerce';
                    $row['status_label'] = ! empty($item['is_manual']) ? '手动' : (! empty($item['runtime_enabled']) ? '启用' : '关闭');
                    $row['fields'] = [];
                    foreach ($item['fields'] as $field) {
                        if (! is_array($field) || ! in_array($field['key'] ?? null, ['enabled', 'recipient', 'subject', 'heading', 'additional_content', 'email_type', 'subject_paid', 'heading_paid', 'subject_full', 'subject_partial', 'heading_full', 'heading_partial'], true) || ! is_string($field['value'] ?? null)) {
                            continue;
                        }
                        $row['fields'][] = array_intersect_key($field, array_flip(['key', 'label', 'type', 'value', 'options', 'description', 'editable', 'placeholder']));
                    }
                    $row['unsupported_fields'] = array_values(array_map(fn ($f) => array_intersect_key($f, array_flip(['key', 'label', 'type'])), array_filter((array) ($item['unsupported_fields'] ?? []), 'is_array')));
                    $items[] = $row;
                }
                $next = $data['next_cursor'];
                if ($next === null) {
                    return ['status' => 'ready', 'items' => $items];
                }
                if (! is_string($next) || $next === '' || $next === $cursor) {
                    throw new RuntimeException('Invalid cursor');
                }
                $cursor = $next;
            }
        } catch (Throwable) {
            // No transport details or secrets are exposed in the UI.
        }

        return ['status' => 'unavailable', 'items' => []];
    }
}
