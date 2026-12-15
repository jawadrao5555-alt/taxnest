# Connect production candidate · internal release checks

All production features default off. A passing build provides no live fiscal, payment or printing evidence. No test input belongs on a provider endpoint.

## Enrollment

The approved company owner uses the relevant Health, POS or DI Connect workspace. A Super Admin checks the exact branch at /admin/taxnest-connect and reviews commercial proof and credential requests separately. A branch credential covers one service and environment. The authenticated v1 guide and examples are available at /api/connect/v1/production/{service}/guide. The current key is shown only at approval. Never attach a key to an issue or invoice.

Production purchases require an enrolled company, version 2 production quote, matching transfer evidence, reviewed active entitlement and an approved provider profile. Rehearsal quotes cannot activate production. Usage is reconciled against the original paid term. Included invoices use one allowance slot and have zero overage. Excess invoices use the quoted minor-unit price once. A usage statement is separate from settlement.

## First Lab pilot

Verify the registered POS ID, reviewed paired Desktop Agent and heartbeat for the approved branch. Retain existing Lab classification mappings. Do not grant native and Connect vendor write access together. At cutover, retire the old credential under owner approval and reconcile historical IDs. An ID already on the other route is held for reconciliation. Preserve external ID byte case, full content and branch across every attempt.

A local Code 100 result is bound to the original device claim, saved fiscal number and QR. It does not establish central reporting. The Agent cannot approve commercial usage. The internal reconciliation command accepts an archived independent central check and an Ed25519 review signature. It does not call FBR or accept a vendor assertion. It is dormant without the separately approved review public key. The private signing key remains outside the application. No signer is bundled.

The independent reviewer checks the original retained central evidence, including POS, fiscal number, identity, date and amount. Sign the UTF-8 lines returned by ImsCentralReview::message joined with LF and no trailing newline. In order these contain the version marker taxnest-ims-central-verified-v1, production, fbr_pos, company ID, branch ID, Connect reference, original identity hash, original payload hash, exact fiscal number and lower-case SHA-256 of the archived evidence. The internal command connect:ims-reconcile consumes the Connect reference, evidence file path and base64 signature. Reusing a signature on another original or altered file fails. Without an approved independent review process, keep usage on hold.

## Recovery and release

For all routes recover the original by its external ID after a timeout. A missing response remains unresolved. Never create a new ID to force another send. PRA uses approved cloud service items. DI uses the reviewed standard-rate goods profile. Neither provider is retried by original recovery. Keep actual acceptance, QR, printed receipt, duplicate protection and payment evidence separate per route. No vendor handoff until owner approval.
