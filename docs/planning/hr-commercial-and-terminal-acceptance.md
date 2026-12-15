# HR paid access and terminal adapter acceptance

This is a release gate, not an authorization to activate an HR paid term, issue a credential, or accept live device events. The current protected HR runtime and existing products retain their current behavior.

## Independent paid access

The existing payment and subscription models are keyed to TaxNest companies. Linking an HR organization to a TaxNest company does not convert the company's POS, DI, or ERP receipt into an HR payment. A human-entered review reference or its digest is a correlation clue, not payment proof.

Before writing an activation path, approve and supply:

1. The first standalone HR product/plan identifier, approved PKR amount, term boundaries, included limits, and reviewed renewal, refund, revocation and grace rules. State explicitly which actions remain available after expiry. Attendance evidence, authorized corrections and payroll history must not be hidden or lost.
2. The authoritative payment provider or verified finance approval mechanism and a redacted representative receipt or callback schema. Evidence must name the exact HR organization, HR plan/version, amount/currency, merchant reference, final paid/refunded state, and non-reusable transaction identifier. Verify receipt authenticity server-side; free text or a screenshot is not an activation input.
3. The authorized reviewer role and explicit per-workspace opt-in process. Do not repurpose a commercial term to affect an existing beta or another product.

For an approved implementation, lock the original organization, payment evidence and term decision; make repeated identical completion return the same outcome; reject changed terms, cross-tenant replay, partial/failed/refunded payments, duplicates and unreviewed evidence. Keep a durable audit and preserve all prior authorization and payroll records. Do not transmit or store prohibited payment credentials.

## Terminal adapter

The company-based POS/Healthcare ADMS path is not an HR device authentication boundary. Token-path pushes and lower-authority SN-root pushes both write the same mutable `source=adms` rows. Existing ADMS rows, serials, copied device URLs, raw PINs, and active device settings are not proof of authentic standalone HR events. Do not mirror those historical rows into protected HR attendance automatically.

Before wiring transport, approve and supply the first supported terminal make/model and firmware or integration gateway, its official push/pull protocol and authentication documentation, and a fictional/redacted event transcript demonstrating stable event IDs, timestamps, explicit action and retries. Identify the approved credential enrollment and revocation authority, whether timestamps carry an offset, and how a reviewed tenant-scoped terminal-to-employee mapping is obtained. Do not send biometric templates, passwords, live employee data, or shared device tokens.

A future adapter must authenticate the device independently of any asserted serial or subject. It must bind replay evidence to workspace, enrolled terminal, stable event ID, mapped employee and exact normalized body, accept retries once, and reject changed, unauthenticated, expired, cross-tenant, invalid-clock or revoked submissions. Persist only normalized quarantined evidence and its verified provenance; never accept raw biometric data. Keep attendance reconciliation (including mobile/terminal duplicates, corrections and approval) separate from submission, with no direct payroll write. Validate negative, replay, offline and cross-tenant cases on a supported approved device before rollout.
