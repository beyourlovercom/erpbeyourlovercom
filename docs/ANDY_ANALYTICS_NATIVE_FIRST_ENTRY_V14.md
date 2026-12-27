# Andy Analytics OS V1.4 — native-first ERP launch candidate

This is not a replacement for the running Umami 3.5.1 app or a production enablement. The existing /ana fallback remains unchanged apart from the requested three-app switcher and a conditional native-launch link. No analytics data, raw event, credentials, or new site collection are involved.

- /ana/native is guarded by existing ERP authenticated internal marketing permission.
- Both ANALYTICS_NATIVE_ENABLED and ANALYTICS_NATIVE_PRIVATE_ACCESS_VERIFIED default false. They are administrative release gates, not authentication controls. No private origin configured by this change.
- An origin must be a plain HTTPS DNS hostname; no userinfo, path, port, query, fragment, or request-derived next parameter. Actual network privacy is not implied by hostname validation.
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
