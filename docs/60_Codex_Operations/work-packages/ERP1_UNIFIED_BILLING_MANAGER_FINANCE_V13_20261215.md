# Unified Billing Manager V1.3 B — R5–R6 candidate

Base: merged Core #1199 b570bc6a. Isolated development only; finance feature defaults OFF. No production migration, historical import, financial posting, or activation.

## Implemented
- Read-only reuse of domestic multi-sheet, MorePlus, US-NY and DE readers; MorePlus API comparison is separate evidence, not additive cost. Other formats, US-SM and CA require explicit finance attestation.
- Version/SHA-bound evidence with revision and generation guards, classification conservation, verified cached FX, duplicate-original and exact-charge checks. Original approval does not verify fees. Replacement invalidates old current fee.
- Strict website pagination and paid-date / refund / tax handling; older or incomplete snapshots not eligible for ratios.
- Actual, customer and assessment trends, 13-month lookback, monthly changes, weighted annual ratios, CSV; Source B uses the same projection. Missing data stays null.
- Physical head requires matching charge dates, shipment identity, original quantity, ERP quantity and owner; unresolved physical evidence remains pending.

## Verification and release gates
- 56 targeted PHP tests, 1106 assertions passed; migration contract passed; frontend build passed; E2E typecheck and 16 isolation contracts passed.
- Browser scenario added; final browser result and GitHub CI must be checked before approval.
- 007 / FACTORY mapping, cross-month charge corrections and closed accounting policy remain unapproved. Manual classifications require genuine original evidence; no invented product counts. Real bill and website reconciliation, 13-month 10x / concurrency p95 load tests and full security/regression/release approval remain open. No legacy ledger changes.
