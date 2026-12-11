# ERP Blog Publishing V1.0 — R6 release gate

Scope frozen: no new product functionality. Default-off WordPress and ERP switches remain off until verified.

## Google Docs authorization (owner-controlled, once)

1. Select the company-controlled Google Cloud project, enable the Google Docs API (docs.googleapis.com), and create a dedicated service account (erp-blog-publisher). Do not grant project Owner/Editor or domain-wide delegation for this use.
2. Provision the service account's JSON credential through the Google Cloud Console. Transfer it securely to the existing ERP runtime user only; keep it outside repositories, web roots, chat, logs, screenshots and unencrypted backups. Use a private directory mode 0700 and file mode 0600. Do not copy another application credential.
3. Share only the approved article folder or documents with this service account as Viewer. The ERP OAuth assertion uses documents.readonly. A Google Drive ChatGPT connection is not the ERP credential.
4. For ERP local/isolated validation set ERP_BLOG_GOOGLE_SERVICE_ACCOUNT_FILE to the absolute private file path. Set ERP_BLOG_WORDPRESS_AUTHOR_ID only after checking the actual author on the target WordPress site. Keep ERP_BLOG_PUBLISHING_ENABLED=false while validating credentials.

## Read-only authorization preflight

Use the isolated ERP checkout, its own dependencies and no production environment or database. Run the existing GoogleDocsBlogImporter against the approved document, with a small synthetic valid PNG as cover. Record only title/slug, the number of tags, inline images and links, and success/failure; do not log the token, assertion, private key, image download URLs, or article body. Confirm the document is accessible with the Viewer service account, not with a human Google account. Verify actual image sizes. Missing or denied credentials are a BLOCKED result, never PASS.

## Release sequence

- Core PR #335: all current-head CI and disposable WordPress + MySQL + real Rank Math validation; approved versioned package, verified target compatibility and backup before Dev installation. Do not touch the live article #43300.
- ERP PR #1130: exact-head CI and isolated workflow tests; verify permission gates and actual browser submit/decision. Confirm signed connection points to Dev during UAT, private snapshot storage is backed up appropriately, and native scheduled post event matches LA 18:00.
- On actual Google authorization, validate the original document against the isolated importer; exercise duplicate overwrite/new/abandon with synthetic Dev articles only. A published duplicate is not an implicit authorization to overwrite.
- Only after these gates pass: merge and deploy using established release procedure, verify release identity, then enable both switches and confirm a real scheduled job with a read-back. If an external write is uncertain, reconcile by job key; do not resubmit.
- Rollback: disable both switches first; preserve database and private snapshot evidence; do not drop populated tables or automatically replay jobs.
