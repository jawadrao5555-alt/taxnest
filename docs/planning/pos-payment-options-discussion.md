# TaxNest POS payment options: discussion draft

**Status: HOLD.** This note records options for owner discussion. It does not approve implementation, activation, publication or deployment. Keep the PR draft until the owner explicitly resumes the discussion and approves a scope. This is separate from the mobile design work.

## Proposed checkout

- Cash
- Card / Tap (including eligible Apple Pay or other wallets through a compatible merchant terminal; no separate in-store Apple Pay button proposed)
- QR Payment (show Raast QR when that is the configured merchant provider; do not count Raast and QR as two tenders for the same transaction)
- Bank Transfer (manual verification of funds received by the merchant)
- Keep any existing credit/udhaar flow separate from funds received.

Show only the options configured for the relevant branch. No customer funds should flow through TaxNest as part of this proposal.

## Sequence for discussion

1. Consider recording externally received funds first: verify on the merchant side, retain a transaction reference and keep unmatched payments pending. A customer screenshot on its own is not confirmation.
2. Consider one provider pilot for per-bill QR and automatic confirmation only after the first scope is agreed. Define pending/accepted/rejected handling, reconcile the original attempt before retry, and prevent duplicate credit or receipts. No provider is selected.
3. Keep payment QR separate from any fiscal QR. Validate FBR and PRA payment-mode mappings independently before changing submissions. Preserve existing receipts, checkout and Day Close totals; agree how digital tenders are reconciled separately from cash.

## Decisions still open

Branch settings and permissions; merchant verification and references; split payments, refunds and reporting; choice of provider and sandbox; fiscal mapping; acceptance criteria. No code, migrations, live tests or settings changes are included.

References: [SBP Raast person-to-merchant](https://www.sbp.org.pk/our-subsidiaries/raast/raast-person-to-merchant), [Apple contactless acceptance](https://support.apple.com/en-us/120364).
