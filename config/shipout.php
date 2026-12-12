<?php

return [
    // R2-R5 isolated bridge: deny all network calls unless explicitly enabled in sandbox.
    // Production must always keep dispatch OFF until a separate Owner release.
    'sandbox_read_enabled' => filter_var(env('SHIPOUT_SANDBOX_READ_ENABLED', false), FILTER_VALIDATE_BOOL),
    'sandbox_dispatch_enabled' => filter_var(env('SHIPOUT_SANDBOX_DISPATCH_ENABLED', false), FILTER_VALIDATE_BOOL),
    'sandbox_tracking_apply_enabled' => filter_var(env('SHIPOUT_SANDBOX_TRACKING_APPLY_ENABLED', false), FILTER_VALIDATE_BOOL),
    // Sandbox credentials must be injected at the authorized Dev runtime.
    // No token or key material is stored in GitHub or hardcoded here.
    'sandbox_app_key' => (string) env('SHIPOUT_SANDBOX_APP_KEY', ''),
    'sandbox_app_secret' => (string) env('SHIPOUT_SANDBOX_APP_SECRET', ''),
    'sandbox_bearer' => (string) env('SHIPOUT_SANDBOX_BEARER', ''),
    // Required explicit ONE order and ONE sandbox warehouse. Empty blocks all dispatch.
    'sandbox_order_allowlist' => (string) env('SHIPOUT_SANDBOX_ORDER_ALLOWLIST', ''),
    'sandbox_warehouse_id' => (string) env('SHIPOUT_SANDBOX_WAREHOUSE_ID', ''),
    // Operator-selected configured channel (sysServiceId=10): explicit
    // trusted warehouse service-group ID. Never infer IDs from carrier names.
    // Fail closed on actual dispatch unless SKU & OMS available-stock match.
    // Legacy isolated fixtures may explicitly turn this check off.
    'sandbox_inventory_preflight_enabled' => filter_var(env('SHIPOUT_SANDBOX_INVENTORY_PREFLIGHT_ENABLED', true), FILTER_VALIDATE_BOOL),
    'sandbox_client_org_id' => (string) env('SHIPOUT_SANDBOX_CLIENT_ORG_ID', ''),
    // ShipOut query API returns 'YYYY-MM-DD HH:mm:ss' with NO offset.
    // Must be independently confirmed with provider BEFORE live ERP apply.
    // Default blank: fail closed; never assume UTC or Asia/Shanghai.
    'sandbox_shipped_time_timezone' => (string) env('SHIPOUT_SANDBOX_SHIPPED_TIME_TIMEZONE', ''),

    'sandbox_enabled_modes' => (string) env('SHIPOUT_SANDBOX_ENABLED_MODES', '9'),
    'sandbox_service_group_id' => (string) env('SHIPOUT_SANDBOX_SERVICE_GROUP_ID', ''),
    'sandbox_service_group_label' => (string) env('SHIPOUT_SANDBOX_SERVICE_GROUP_LABEL', ''),

    // R9 independent production credential namespace; never loaded from sandbox.
    // All production operations default OFF, including read, dispatch and apply.
    'production_restock_write_enabled' => filter_var(env('SHIPOUT_PRODUCTION_RESTOCK_WRITE_ENABLED', false), FILTER_VALIDATE_BOOL),
    'production_restock_canary_order_id' => (int) env('SHIPOUT_PRODUCTION_RESTOCK_CANARY_ORDER_ID', 0),
    'production_restock_preview_jobs_enabled' => filter_var(env('SHIPOUT_PRODUCTION_RESTOCK_PREVIEW_JOBS_ENABLED', false), FILTER_VALIDATE_BOOL),
    'production_restock_workspace_enabled' => filter_var(env('SHIPOUT_PRODUCTION_RESTOCK_WORKSPACE_ENABLED', false), FILTER_VALIDATE_BOOL),
    'production_carton_read_enabled' => filter_var(env('SHIPOUT_PRODUCTION_CARTON_READ_ENABLED', false), FILTER_VALIDATE_BOOL),
    'production_read_enabled' => filter_var(env('SHIPOUT_PRODUCTION_READ_ENABLED', false), FILTER_VALIDATE_BOOL),
    // R12 signed GET-only OMS readback, independently gated. Never POST.
    'oms_reconciliation_enabled' => filter_var(env('SHIPOUT_OMS_RECONCILIATION_ENABLED', false), FILTER_VALIDATE_BOOL),
    'production_dispatch_enabled' => filter_var(env('SHIPOUT_PRODUCTION_DISPATCH_ENABLED', false), FILTER_VALIDATE_BOOL),
    'production_tracking_apply_enabled' => filter_var(env('SHIPOUT_PRODUCTION_TRACKING_APPLY_ENABLED', false), FILTER_VALIDATE_BOOL),
    // Inventory is a completely separate, default-OFF, Owner-authorized ERP-only write.
    'production_inventory_apply_enabled' => filter_var(env('SHIPOUT_PRODUCTION_INVENTORY_APPLY_ENABLED', false), FILTER_VALIDATE_BOOL),
    // ERP1 only: explicitly enable the scheduled ERP mirror in Production.
    'production_inventory_schedule_enabled' => filter_var(env('SHIPOUT_PRODUCTION_INVENTORY_SCHEDULE_ENABLED', false), FILTER_VALIDATE_BOOL),
    // Separate Owner-gated protection for dated FIFO lot decreases; default OFF.
    'production_fifo_apply_enabled' => filter_var(env('SHIPOUT_PRODUCTION_FIFO_APPLY_ENABLED', false), FILTER_VALIDATE_BOOL),
    'production_fifo_approved_skus' => array_values(array_filter(array_map('trim', explode(',', (string) env('SHIPOUT_PRODUCTION_FIFO_APPROVED_SKUS', ''))))),
    'production_fifo_max_units' => (int) env('SHIPOUT_PRODUCTION_FIFO_MAX_UNITS', 0),
    'production_app_key' => (string) env('SHIPOUT_PRODUCTION_APP_KEY', ''),
    'production_app_secret' => (string) env('SHIPOUT_PRODUCTION_APP_SECRET', ''),
    'production_bearer' => (string) env('SHIPOUT_PRODUCTION_BEARER', ''),
    'production_warehouse_id' => (string) env('SHIPOUT_PRODUCTION_WAREHOUSE_ID', ''),
    'production_client_org_id' => (string) env('SHIPOUT_PRODUCTION_CLIENT_ORG_ID', ''),
    // Official ShipOut OpenAPI standard: time-type fields are UTC.
    // Owner requests Asia/Shanghai only as a China-operator DISPLAY preview.
    // Still require real shippedTime sample verification before ERP tracking apply.
    'production_shipped_time_source_timezone' => (string) env('SHIPOUT_PRODUCTION_SHIPPED_TIME_SOURCE_TIMEZONE', 'UTC'),
    'production_shipped_time_display_timezone_preview' => (string) env('SHIPOUT_PRODUCTION_SHIPPED_TIME_DISPLAY_TIMEZONE_PREVIEW', 'Asia/Shanghai'),
    'production_shipped_time_timezone_verified' => filter_var(env('SHIPOUT_PRODUCTION_SHIPPED_TIME_TIMEZONE_VERIFIED', false), FILTER_VALIDATE_BOOL),
    // R10-B single-order Production Canary. ALL OFF until a separate exact-order Owner PASS.
    // No outbound transport or route is activated by these settings.
    // Separate manual operator surface gate, OFF for every normal deploy.
    // ShipOut Production V1 standard Dede-approved flow. All three OFF
    // by default, independent from the frozen R10 single-order Canary.
    'production_v1_read_enabled' => filter_var(env('SHIPOUT_PRODUCTION_V1_READ_ENABLED', false), FILTER_VALIDATE_BOOL),
    'production_v1_dispatch_enabled' => filter_var(env('SHIPOUT_PRODUCTION_V1_DISPATCH_ENABLED', false), FILTER_VALIDATE_BOOL),
    // Batch pushes are independent of the existing single-order V1 approval.
    // Both must be explicitly enabled after Dev UAT; no production release here.
    // R2 retry lane: explicit provider contract + exact Owner-approved canary.
    'production_retry_enabled' => filter_var(env('SHIPOUT_PRODUCTION_RETRY_ENABLED', false), FILTER_VALIDATE_BOOL),
    'production_retry_contract_verified' => filter_var(env('SHIPOUT_PRODUCTION_RETRY_CONTRACT_VERIFIED', false), FILTER_VALIDATE_BOOL),
    'production_retry_canary_order_id' => (int) env('SHIPOUT_PRODUCTION_RETRY_CANARY_ORDER_ID', 0),
    'production_v1_batch_enabled' => env('SHIPOUT_PRODUCTION_V1_BATCH_ENABLED', false),
    'production_v1_batch_owner_approved' => env('SHIPOUT_PRODUCTION_V1_BATCH_OWNER_APPROVED', false),
    // R6 safe launch: fail-closed, exactly one specifically approved ERP order.
    // R14 has a separate, default-OFF operator-selection code path.
    'production_v1_batch_canary_order_id' => (int) env('SHIPOUT_PRODUCTION_V1_BATCH_CANARY_ORDER_ID', 0),
    // Explicit finite owner-approved order IDs for multi-order controlled rollout.
    // No configured IDs = no production candidates; global batch flags still default OFF.
    'production_v1_batch_approved_order_ids' => (string) env('SHIPOUT_PRODUCTION_V1_BATCH_APPROVED_ORDER_IDS', ''),
    // R14: on-page approved operator selection/all. Default OFF, mutually
    // exclusive with Canary ID and static allowlist; existing guardrails apply.
    'production_v1_batch_operator_selection_enabled' => filter_var(
        env('SHIPOUT_PRODUCTION_V1_BATCH_OPERATOR_SELECTION_ENABLED', false), FILTER_VALIDATE_BOOL
    ),
    'production_v1_owner_approved' => filter_var(env('SHIPOUT_PRODUCTION_V1_OWNER_APPROVED', false), FILTER_VALIDATE_BOOL),
    // Legacy single-operator setting retained for safe rollback only.
    // Three-account V1 sends use a separate exact-ID list; no global grants.
    // New-order cutover ID is independently configured by the Owner.
    'production_v1_operator_user_id' => (int) env('SHIPOUT_PRODUCTION_V1_OPERATOR_USER_ID', 0),
    // Explicit allowlist of three approved Production V1 operators only.
    // Empty/malformed config denies dispatch; no global logistics grant.
    'production_v1_operator_user_ids' => (string) env('SHIPOUT_PRODUCTION_V1_OPERATOR_USER_IDS', ''),
    'production_v1_min_order_id' => (int) env('SHIPOUT_PRODUCTION_V1_MIN_ORDER_ID', 0),
    'production_operator_cli_enabled' => filter_var(env('SHIPOUT_PRODUCTION_OPERATOR_CLI_ENABLED', false), FILTER_VALIDATE_BOOL),
    // Explicit Owner-approved exact ERP=>provider SKU pairs. Empty means no alias substitution.
    'production_verified_alias_pairs' => (string) env('SHIPOUT_PRODUCTION_VERIFIED_ALIAS_PAIRS', ''),
    'production_canary_execute_enabled' => filter_var(env('SHIPOUT_PRODUCTION_CANARY_EXECUTE_ENABLED', false), FILTER_VALIDATE_BOOL),
    'production_canary_owner_approved' => filter_var(env('SHIPOUT_PRODUCTION_CANARY_OWNER_APPROVED', false), FILTER_VALIDATE_BOOL),
    'production_canary_order_id' => (string) env('SHIPOUT_PRODUCTION_CANARY_ORDER_ID', ''),
    'production_canary_order_no' => (string) env('SHIPOUT_PRODUCTION_CANARY_ORDER_NO', ''),
    'production_canary_expires_at_utc' => (string) env('SHIPOUT_PRODUCTION_CANARY_EXPIRES_AT_UTC', ''),

];
