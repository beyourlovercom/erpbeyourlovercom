# Andy Analytics OS V1.4 — native-first ERP launch candidate

This is not a replacement for the running Umami 3.5.1 app or a production enablement. The existing /ana fallback remains unchanged apart from the requested three-app switcher and a conditional native-launch link. No analytics data, raw event, credentials, or new site collection are involved.

- /ana/native is guarded by existing ERP authenticated internal marketing permission.
- Both ANALYTICS_NATIVE_ENABLED and ANALYTICS_NATIVE_PRIVATE_ACCESS_VERIFIED default false. They are administrative release gates, not authentication controls. No private origin configured by this change.
- An origin must be a plain HTTPS DNS hostname; no userinfo, path, port except the designated private HTTPS 10443, query, fragment, or request-derived next parameter. Actual network privacy is not implied by hostname validation.
- The native host independently requires a verified private network/identity gateway and an individual Umami account. No ERP token or shared admin secret is passed; no SSO is asserted.
- Site-specific authorization must use independent per-site Umami teams and view-only roles where appropriate. Acceptance must demonstrate direct/native requests can't bypass the private gateway, and immediate coordinated revocation of ERP/edge/native access. Until this is tested across actual identities, the launch link is not enabled. New native app links/website tracking remain disabled.
- Three app options are Andy Analytics OS (/ana), Andy ERP (/dashboard), Andy Mail (/mail). They use the same ERP origin in the fallback and grant no new rights.
- Native-first upstream source overlay and locale patch are separate isolated 007 candidate artifacts, not an ERP fork; no native build/deployment in this PR. 19 original views remain native; 9 business views are later extension only.
- Rollback: unset both flags and origin, restore fallback resource if necessary, remove private proxy access separately under an approved release. It never changes Umami DB or production tracking.

## Release gates

1. Native source/build provenance, existing 72-hour candidate observation and P0 release criteria.
2. Verified private host and TLS, deny public/default-host access, deny direct raw upstream, no public share or tracker route activation.
3. Test anonymous/inactive/external/unauthorized ERP actors, authorized per-site user, different site data isolation, revoke account/role and stale sessions, native 19 functional routes and responsive UI.
4. Only then set the default-off flags for an explicitly authorized internal pilot.
5. Real website collection and business/financial source connectors are separate scope.

The source switcher uses the owner-approved brands and same-origin paths; native traffic is not sent to the ERP shell. Browser tests use a local fixture and check desktop/mobile, 31 fallback route IDs, Chinese labels, no mock business metrics, existing links and new switcher. PHP tests cover disabled gate, unauthorized actors, fixed origin and no token forwarding. Production/native edge integration not proven by these tests.

## Private network candidate (not configured)

007 currently has Tailscale Serve on 443/8443/9443 for other services. These are preserved. The designated candidate is HTTPS 10443 on the existing certificate hostname, forwarding only to an independent local identity/policy guard (proposed 4322), then the existing Umami loopback service 4320. The service remains private, with no Funnel and no raw upstream exposure. The hostname is set by the authorized operator in environment configuration, never committed. 10443 is a proposal validated as unoccupied at audit time; no listener or Serve configuration has been added.

The network gate must use approved Tailnet access rules for the specific service/port, deny unauthorized and revoked users, and independently authenticate native Umami users/teams. ERP permission gates the launch and a verified identity mapping / policy check must also protect direct native entry; a copied URL must not bypass ERP role revocation. Test the direct origin, forged identity header, native identity mismatch, unauthorized user and site, and revocation with an existing session. Prefer existing private gateway identity support instead of custom SSO. Never trust arbitrary browser-supplied identity headers, and do not pass ERP cookies or tokens to Umami. Native credentials remain per user.

After the 72-hour observation and remaining P0 gates: stage the new built app and guard privately with configuration flags off; validate actual TLS hostname, Tailnet ACL, native role/site ACL and ERP role mapping with approved test accounts; only then enable the conditional launch for the authorized pilot. Rollback: disable the two ERP flags and remove only the new 10443 Serve mapping; stop only the new guard or candidate process, keep the current fallback /ana and existing 443/8443/9443 mappings intact. Never reset all Tailscale Serve configuration. Verify no collection route/public Funnel and no new active data before and after. Do not change the public website, GTM, ERP transactional services or current 72-hour candidate.

## Formal entry refinement

The current mapped ERP actor enters native Umami directly from /ana, while /ana/workspace retains the existing business fallback. Unmapped marketing users retain the fallback without a broken native link; /ana/native fails closed. Only the exact verified Tailnet HTTPS 10443 endpoint is allowed, with #1340 live policy switches and explicit mapped ERP ID required. The fallback selector includes SEO only when its own live mapping permits it. Native login, independent MFA, and private per-site authorization are unchanged. Public collector is a separate transport and is not enabled by these flags.
