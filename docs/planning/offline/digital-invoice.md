# Digital Invoicing offline eligibility and recovery

**HOLD · Draft documentation only**

PRA POS work remains Pre-V3 under #403, #554 and #696. Implementation here is blocked until PRA completion, owner-approved field evidence and explicit clearance of the #629 planning hold. This plan extends the preserved #590 acceptance pattern. No executable changes, provider activity, rollout, publication or announcements. Existing production behavior and permissions remain unchanged.

**Entry points** — DI web and Android client, InvoiceController, drafts, imports, invoice review, federal submit and Connect DI original lookup.

- Consider local drafts only under a current user, company, branch and device lease. Keep the seller's original reference, buyer and item revisions, taxes and attachments separate from any provider number. Encrypt sensitive drafts, bound retention and restrict export. Never infer fiscal acceptance, legal issuance, approval, QR, card capture or ledger entries from a draft or printed copy.
- Validate party, product, classification, document period, role and numbering conflicts online before any proposed transition. Preserve concurrent edits for review. A revoked actor cannot sync a draft into another session. Do not reserve official numbers or mass-submit imports offline.
- For a pending or lost submit reply, reconcile by exact original key and branch. Explicit unknown or foreign batch keys must not discover or stall a different active batch (#82 finding tracked separately in #403). No automatic retry of ambiguous writes. Approved online submission remains separate.
- Synthetic proof must include crash halfway through an import, duplicate file, edited draft versus newer cloud version, offline credit note, closed period, revoked access and provider timeout. Require one canonical document, no duplicate posting, and authoritative original retrieval before showing accepted status.
