# Andy private application access policy V1 (candidate)

One read-only ERP server-to-server decision endpoint for Analytics and SEO. Default closed; no credential, real user mapping, private host or live data in source. This is not SSO and does not grant native app permissions. Native auth/current role/site grants remain independent.

POST /internal/andy-app-access/check, JSON exactly:
{ "app": "seo|analytics", "erp_user_id": 1, "identity": "normalized-tailnet-login", "issued_at": 1740000000, "nonce": "32-lowercase-hex" }

Sign exact raw body with HMAC-SHA256 of newline-delimited:
andy-app-access-v1 / POST / /internal/andy-app-access/check / app / issued_at / nonce / lowercase SHA256(raw bytes).
Use separate 32-byte random secrets (64 hex, decoded as raw bytes) configured independently per application; header X-Andy-App-Signature is lowercase hex. The service authenticates the private transport and only signs after native guard has independently verified the Tailscale identity. No browser cookie, native token, or user password goes to ERP. Requests must arrive from explicitly configured and validated server-side source IPs; never trust a supplied forwarding header. Atomic Redis/database nonce cache, 30s timestamp, 90s replay TTL, short 5s decision expiry. Deny if callback unavailable; do not cache allow across requests.

Endpoint checks live ERP active/internal role and marketing.view, exact configured per-app ERP subject ID and email. Separate keys cannot authorize the other app. No actual ERP production account changes; no server configuration activation without separate owner approval. Candidate guards integrate this callback only after exact private HTTPS identity/source mapping and rollback proven.

Enable global/private verified and per-app flags independently only after scope approval. Rollback flags false and remove/disable callback on the guard; no data deletion. Keep all existing analytics/SEO native authentication. Test 2FA and partial-token paths separately; this endpoint never verifies native MFA.

## Shared client and isolated integration

The dependency-free Node client is in ops/andy-private-app-access/client.mjs. It sends exact HMAC over verified HTTPS, rejects redirects, validates response app/subject/expiry, and fails closed. Native guards invoke it only after trusted private identity is independently verified; never forward native tokens/cookies. Local integration harness (requires PHP, Node, Redis and OpenSSL): node ops/andy-private-app-access/integration-local.mjs. It allocates isolated temporary ports, SQLite, Redis and TLS, tests actual Laravel endpoint with 16 concurrent requests to one nonce (1 accepted, 15 replay rejections), live fixture permission revocation and restore, disabled account and wrong app secret, then removes test resources. It never calls ERP production. The local result is recorded separately in ANDY_PRIVATE_APP_ACCESS_POLICY_V1_UAT.json.
