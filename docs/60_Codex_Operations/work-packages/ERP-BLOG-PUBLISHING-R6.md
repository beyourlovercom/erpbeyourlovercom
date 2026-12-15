# ERP Blog Publishing V1.0 — R6 release gate

Scope frozen: no new product functionality. Default-off WordPress and ERP switches remain off until verified.

## Google Docs authorization (existing approved authority)

Historical handoff 2026-10-07 identifies YBY ERP Content Docs OAuth (project shining-haiku-509602-r3), managed by the designated Google Cloud administrator, with Docs and Drive APIs enabled and OAuth app In production. Writer OAuth is the approved separate Google account; scopes are documents.readonly and drive.metadata.readonly. Do not reuse the Google Ads project or a disabled account. Do not create another service account or project.

The prior local Content ERP still has the three OAuth environment variables configured. This does not establish a current valid refresh or authorize exporting those secrets. Provision the approved grant through the owner's secure credential process into the BYL ERP runtime's mode-0600 private environment:
GOOGLE_DOCS_CLIENT_ID, GOOGLE_DOCS_CLIENT_SECRET, GOOGLE_DOCS_REFRESH_TOKEN.
No credential bytes, access tokens, or signed URLs belong in chat, Git, logs, screenshots or unencrypted backups. Do not modify the old Content ERP. Keep ERP_BLOG_PUBLISHING_ENABLED=false and set ERP_BLOG_WORDPRESS_AUTHOR_ID only after checking the actual author on the target WordPress site.

## Read-only authorization preflight

Use the isolated ERP checkout, its own dependencies and no production environment or database. Run the existing GoogleDocsBlogImporter against the approved document, with a small synthetic valid PNG as cover. Record only title/slug, the number of tags, inline images and links, and success/failure; do not log the token, assertion, private key, image download URLs, or article body. Confirm the document is accessible with the approved read-only writer OAuth grant, not ChatGPT's connected Google Drive account. Verify actual image sizes. Missing or denied credentials are a BLOCKED result, never PASS.

## Release sequence

- Core PR #335: all current-head CI and disposable WordPress + MySQL + real Rank Math validation; approved versioned package, verified target compatibility and backup before Dev installation. Do not touch the live article #43300.
- ERP PR #1130: exact-head CI and isolated workflow tests; verify permission gates and actual browser submit/decision. Confirm signed connection points to Dev during UAT, private snapshot storage is backed up appropriately, and native scheduled post event matches LA 18:00.
- On actual Google authorization, validate the original document against the isolated importer; exercise duplicate overwrite/new/abandon with synthetic Dev articles only. A published duplicate is not an implicit authorization to overwrite.
- Only after these gates pass: merge and deploy using established release procedure, verify release identity, then enable both switches and confirm a real scheduled job with a read-back. If an external write is uncertain, reconcile by job key; do not resubmit.
- Rollback: disable both switches first; preserve database and private snapshot evidence; do not drop populated tables or automatically replay jobs.

## R6.2 media acquisition correction

The approved source export was verified independently as a 2,235,724-byte HTML ZIP with 4 PNGs, 29 linked runs and 3 list items. The four images occur in HTML order image1, image4, image2, image3. The five non-whitespace body text segments between images match the Docs API source exactly. Never map image files by alphabetical order.

The previous real importer failed on HTTP 302. The importer now follows at most three HTTPS redirects within the Google Docs/googleusercontent allowlist, without bearer tokens or cookies on image URLs. WordPress derives local filenames from supplied ALT, saves actual attachment ALT/title and verifies them. Missing ALT is a contextual candidate based on the heading, not image recognition.

Official Drive HTML ZIP export is implemented as an optional fallback, disabled by default (ERP_BLOG_DRIVE_EXPORT_ENABLED=false). It requires a separately approved Drive read-only grant; the existing metadata-only grant does not authorize export. Do not change Google Cloud scopes or refresh tokens automatically. ZIP processing is bounded, never extracts paths, and requires exact normalized body text and image-order matching against the Docs API snapshot. If the existing Docs grant works after the redirect fix, leave the fallback disabled.

For live readback use the existing testing-only marketing:verify-blog-import command in an isolated runtime with SQLite :memory:, default-off publishing, and the approved environment configured by the operator. This command makes no ERP database or WordPress writes. Never record private OAuth values, image URLs or raw document contents. A blocked or unexecuted live call is not PASS. Prior actual Google OAuth and body parse succeeded; post-fix live image fetch still needs a receipt.


## Native WordPress API A1–A3 (V1.1)

- Default remains off (`ERP_BLOG_PUBLISHING_ENABLED=false`); default driver remains `andy_core` as a rollback option. For a separately approved native test set `ERP_BLOG_WORDPRESS_DRIVER=native`, `ERP_BLOG_WORDPRESS_URL` to the exact HTTPS site origin, `ERP_BLOG_WORDPRESS_USERNAME`, `ERP_BLOG_WORDPRESS_APPLICATION_PASSWORD`, and `ERP_BLOG_WORDPRESS_AUTHOR_ID` to the approved editorial author ID, independent of the authenticated actor. Provision credentials using the owner's secure configuration workflow, never in chat or source code. Google Docs settings remain unchanged.
- Native account is a dedicated non-administrator Editor or approved least-privilege role with edit_posts, edit_others_posts, read_private_posts, publish_posts, upload_files and rank_math_onpage_general. No manage_options. Cross-author visibility is needed for duplicate review.
- Requires WordPress Abilities API (6.9+) and Rank Math's native updateMeta and rank-math/get-post-seo-meta ability. Isolated WP 6.9.4 + MySQL + Rank Math 1.0.275 HTTP application-password media, draft, scheduled status, SEO write and independent SEO API readback tested with Core inactive. The test account was disposable; no WWW credentials tested. Dev advertises Application Password but WWW direct requests from the ERP computer previously returned HTTP 445. Resolve access using the site's authorized firewall configuration; do not bypass the block.
- Jobs pin provider and site. New native writes use a private durable receipt before the first remote mutation and a per-site lock. On any ambiguous failure leave draft/media for explicit reconciliation; never automatically retry. The native gateway only supports new publication for now; automatic overwrite remains blocked until equivalent failure/atomicity protection can be demonstrated. The signed Core gateway retains its existing overwrite flow. Do not silently route one provider's job through the other.
- Production A3, actual Docs+cover import and duplicate review (A4), and production release (A5) remain gates. No production config, account, article or plugin was changed by these tests.


### A3 production transport finding — 2026-12-12

Cloudflare zone Security Analytics recorded Ray a6898ed3a83ff8cf at 11:14:16 GMT+8, GET /wp-json/: not mitigated, dynamic, origin status 445, edge status 445. No firewall change was made. Existing BYL clients already use an explicit Mozilla/5.0 BYL-ERP-... User-Agent convention. A public read from the ERP computer with `Mozilla/5.0 BYL-ERP-Blog/1.0` returned HTTP 200 (Ray a68991bc3df93ccc-LAX), advertising Application Passwords, native posts/media, Rank Math updateMeta, and wp-abilities/v1. The native gateway now uses that identified client convention. Public API discovery is not authenticated production acceptance. The owner has reported creating a WP account and password; production ERP did not yet contain the new native connection configuration fields, and the feature is not deployed. Owner must provision them securely in the approved configuration path; keep publishing disabled until A4 acceptance.


### A3 editorial identity — 2026-12-12

Owner approved Andy as the WWW editorial byline. WordPress export dated 2026-11-03 identifies login/display name Andy, ID 7; live connected WordPress post listing confirms author ID 7 has 20 published posts. The prior real article 43300 is author 2221 (Vita per export), not Andy. For WWW set ERP_BLOG_WORDPRESS_AUTHOR_ID=7 in the approved configuration path. No default ID for other sites. API actor and post author are independent: the existing authorized non-admin account must still have all publishing, cross-author, private-post and Rank Math capabilities; the payload cannot override the configured author. Readback verifies actual author on draft, schedule and subsequent status. The production environment and existing article are unchanged. Existing WordPress Connector settings store the Andy Core HMAC secret, not an Application Password; WooCommerce consumer keys are a separate authentication mechanism. Reuse an existing native application password only if legitimately available to the owner, without copying secrets into chat or Git. Production credentials have not been located/validated. No new account or password created.


### Owner settings entry — 2026-12-14

Use ERP Settings > API Management (/setting/api) > WordPress REST API. The existing Owner two-password unlock and one-use scoped grant are reused. The form accepts username and Application Password as a pair, stores them only in the environment-bound encrypted API vault, fixes the target to https://www.beyourlover.com and the byline to Andy ID 7, and selects the native driver without enabling publishing. Other API credentials are unchanged. Admin authentication is rejected by default; only the explicitly acknowledged Andy username + actual WP actor ID 7 + author ID 7 + fixed WWW origin is allowed. WordPress Application Passwords inherit their account permissions; lower privilege remains preferred. Read-only connection test checks identity, post read and SEO interface availability. Real credential validation and article acceptance still required; no production credential was obtained or saved in development. Existing deployed vault must be ready; a legacy vault missing the new fields leaves them unconfigured until Owner saves.

Rollback compatibility: WordPress REST credentials use the optional encrypted top-level wordpress_rest section, not the legacy config map. Older releases ignore this section and preserve it on existing credential rotations. Existing sealed API config fields are unchanged; missing/invalid WordPress section fails closed for native credentials without disabling other providers.

Owner directive 2026-12-14: use authenticated, pinned Owner click-to-unlock, not secondary password or re-entered login password. Keep CSRF, explicit scoped one-use 10-minute authorization, audit, encryption and deny local bypass. Legacy unlock hashes remain untouched for rollback; old grants are invalid under the new grant namespace. No permission/credential migration.


## Native Content Publishing Final UAT — 2026-12-15

Read-only production evidence (ERP1 release PR1195, main bbe457d7): native driver configured, publishing OFF, zero publication jobs. Real WWW connectionCheck returned authenticated actor 7, author 7, seo_ready true, write_performed false. The approved Google Docs article imported with the existing read-only grant and a synthetic cover: 12 tags, 4 inline images, 29 links, 3 list items, SEO Title; no job was persisted. This was the existing runtime importer directly in a read-only process, not the testing-only preflight command; no credentials were exported or printed. Real duplicate preview returned the existing published #43300 with both title and slug match. Do not overwrite or duplicate it. All 12 tags resolve exactly.

Two genuine compatibility findings: GET /wp/v2/media/43304 HTTP 200 returns an HTTPS URL at img.beyourlover.com, directory /2026/12/11031327; the previous origin-only validation would reject it. WWW category 120 is verified by exact ID, slug sex-tips-advice, normalized name SEX TIPS & ADVICE; decoded-name search returns zero because the stored name is entity encoded. Fix only the native adapter: accept that exact HTTPS image CDN for WWW attachment URLs (no credentials/query/fragment/custom port, bounded image extensions); never permit the CDN for API requests or post links. Resolve the known site-scoped category by ID and verify slug/name, not fuzzy search. No new terms, credentials, migrations, or WordPress changes.

Final UAT also exposed the absence of a remote schedule-cancel action. Reuse existing scoped decision route and native receipt/lock: explicit human cancellation of an ERP-owned new future post only, exact site/job/post/date/slug/author verification; keep the draft, never delete or unpublish a live post. Require at least 120 seconds before the scheduled time; if too late, direct WordPress verification is required. Persist cancel_started before the mutation, confirm draft by readback, set cancelled only on confirmed response; unknown results must be manually reconciled, never replayed. Cancellation remains possible when new publishing is off. Andy Core driver remains unchanged. Native API lacks an atomic conditional remote edit, so concurrent direct WordPress editing remains a residual risk; real production cancellation still requires controlled validation.

Latest isolated regression: 38/38 tests, 1154 assertions (synthetic HTTP provider, not actual WWW writes); disposable Chrome 3/3 including explicit cancel confirmation and fail-closed behavior, TypeScript, Pint and production workspace build passed. Previous real isolated WordPress/Rank Math evidence is recorded above, not repeated in this session. Production write probe from the preceding API UAT was blocked by the execution environment and no workaround was attempted. Production real draft/media/SEO writes, future-to-draft readback and actual due-time publish are NOT VERIFIED; feature switch stays OFF. No production changes, no release authorization inferred. New approved nonduplicate document and cover are needed for the real first-article acceptance.
