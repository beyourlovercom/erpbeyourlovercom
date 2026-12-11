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
