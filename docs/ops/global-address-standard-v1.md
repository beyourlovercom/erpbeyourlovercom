# Global Address Standard V1

Country: ISO 3166-1 alpha-2. Province/state: recognized country-scoped full label; unknown, blank and free-text values preserved. City: no conversion; postcode remains a string. No geocoding or guesses.

Dictionary: WooCommerce 10.3.0 official plugins/woocommerce/i18n/states.php, https://github.com/woocommerce/woocommerce/blob/10.3.0/plugins/woocommerce/i18n/states.php . Source SHA256 9cfc035273d0f4cf2f6aa9239bf782f62904cf349f6bfe46ca6e6b80105a26ee. English labels exported without WordPress translation runtime; 108 country keys, 2030 subdivision entries. DE short two-letter suffixes resolve against the official DE-prefixed keys; US uses the existing USPS names (including military addresses) and leaves carrier code rules intact.

Historical addresses: do not bulk rewrite on unrelated saves. A historical repair must be previewed, exclude manually protected and allocated/shipped orders, use country+exact recognized code, lock and recheck each row, and be independently authorized. No production writes from this branch alone. Verify carrier formats before release; existing US codes are retained at carrier boundaries.

Read-only inventory: `php artisan orders:preview-province-normalization` (optional `--order-id=8993`). Default execution does not update addresses. With explicit Owner authorization, run the exact same scope with --apply --expect-plan=<preview SHA256>; all candidate rows are rechecked under lock, audited and committed atomically, or rolled back on drift. No automatic apply for allocated orders, split orders, manual province/country overrides or shipped orders. Allocated/shipment orders need individual business-state checks before any correction. Do not send live carrier requests in regression.
