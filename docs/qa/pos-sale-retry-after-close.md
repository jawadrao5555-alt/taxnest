# POS sale retry after Local bill cleanup

This change protects an already accepted, keyed sale without making a deleted bill
reprintable. An authorized retry gets the original transaction ID and receipt
reference, with a flag indicating that the working receipt is unavailable. The
browser acknowledges the retry without starting an automatic print or share.

The permanent key stores the company, POS stream, branch and minimal receipt
metadata. It does not store a customer's name, phone or address, line items,
fiscal payloads or payment references. A reused display number is not a replay key.
The record and the original sale commit together. Legacy working receipts with a
key acquire a marker when they pass through the existing deletion transaction.
Bills already deleted before this change cannot be reconstructed from their
display number or from an archive without a retry key.

The company Day Close rules, SaaS retention, optional support copies and normal
receipt printing remain separate. An exact Desktop Agent event also retains its
existing device-scoped inbox acknowledgment. The sale marker covers a bill whose
business retry key reaches checkout again, independently of the inbox event.

## Release checks

- Browser PRA: save a paid Local bill, simulate lost response, run the existing
  Delete close, replay the same UUID, and assert original ID plus no new
  sale/payment/items/inventory/history/fiscal writes. Include the Save policy,
  retention-disabled company, different UUID and isolated branches/tenants.
- FBR POS and restaurant held checkout: verify the original response identity
  after the working row is gone. A replay must not create a replacement hold.
- Two independent counters: retry simultaneously and verify persistence, not
  just HTTP success. Verify fresh keys remain accepted.
- On physical QA devices, repeat with the Agent restarted and with a disconnect,
  and verify one synchronized payment plus the original thermal receipt/reprint.

If rolling back the application, leave the markers in place. Dropping this table
after acceptance records exist discards the post-deletion deduplication history.
Never restore a stale database over live sales without an approved reconciliation
and recovery plan.

### Customer contact corrected before first cloud sync

An already paid queued receipt can retain its frozen number after an authorized
profile correction only when the same company's audit history proves that number
for the same selected customer at that queue time, and no other current profile
owns it. The timestamp alone proves nothing. The current profile is not changed.
Unproven Agent contact conflicts remain pending for explicit review; browser
replays keep their rejected entry in the offline queue. New online mismatches
are still rejected. This does not reopen previously terminal Agent events.
