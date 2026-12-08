# TaxNest migration and acceptance record for #556

### Pre-release public observations, 7 December 2026 PKT

The primary homepage rendered TaxNest content. The legacy apex homepage reached the primary homepage with an encoded slash and repeated query keys intact. Both legacy download pages stayed on their original origins. Seven APK links on the legacy apex and on new www still used their respective hosts. Retest anonymous and signed-in behavior after release. Browser destinations alone do not establish status codes or negotiated HTTP versions.

Public resolver answers placed both apexes on 115.186.164.126 and legacy www on the legacy apex. The old MX remained null. Primary MX pointed to mail.taxnest.pk (203.82.48.212), with SPF, a default DKIM record and monitoring DMARC published. Authoritative exports, restore and real mail alignment remain outstanding.

Daily reporting now separates Caller, Rider, DI, Lab IMS, operational APIs and downloads. Reprocess the same retained intervals before comparing historical generic API counts. Shared paths cannot identify a particular app edition. An empty bucket, a day containing one request or successful parsing alone cannot establish full coverage or retirement eligibility. Use a non-fiscal pilot only. Reconcile existing fiscal acknowledgements without submitting new transactions.

Keep all migration evidence on this PR as dated summaries in Pakistan time. Keep credentials, mail, raw requests, identifiers and the counter register private. Obtain separate owner approval for each production merge, deployment or Relay. Use protected release and QA paths. No unrelated printer, settlement or Connect work.

## 1. Preserve and rehearse

- [ ] Export both authoritative zones including TTLs, delegations, DNSSEC state and provider settings. Compare SOA and answers on every delegated server. Recheck old apex, www, A/AAAA, CNAME, CAA, MX and TXT against the prior Nayatel inventory. Record registrar ownership and renewal separately.
- [ ] Privately encrypt and checksum Apache includes, vhosts, permissions, certificates, renewal hooks/timers, application settings, database and mailbox folders/aliases. Keep a separate protected copy. Restore into isolation with outbound jobs disabled. Compare hashes, Apache syntax/vhost map, DB consistency, alias targets, folder/message counts, flags and sample attachments. An archive alone leaves restore pending.
- [ ] Verify served chains, SANs, expiry, SNI and renewal rehearsal for both domains including www, over each advertised address. Repair failures before routing changes. Test HTTP/1.1 and negotiated HTTP/2 separately. Keep ACME reachable.

## 2. Inventory and migrate clients

After the approved release, an authorized operator can run the following in /var/www/taxnest. Prefer a consistent restored DB snapshot for stored counts. Check effective runtime config separately on serving nodes and workers.

    php artisan ops:domain-inventory --after=0

Repeat with next_after until null. Sum disjoint pages. Exit 1 means incomplete evidence, even if some counts exist. Exit 0 means the page was readable. Review unset, relative and inherited values in context. The command checks four effective settings and selected stored URL/text fields. Substring hits include historical references. Encoded, encrypted, external and compiled values need separate inspection. Never bulk-replace signed links, login identities, tenant domains or fiscal provider endpoints. Device heartbeat counts use the two-minute threshold and cannot establish the origin used, queue state or shop count.

- [ ] Check effective app/asset URLs, worker and scheduled job links, trusted hosts, cookies, CSRF/CORS, reset and signed links, sitemap, canonical tags, QR codes, receipts, bookmarks, deep links, manifests, service workers, installers and update feeds. Preserve independent customer domains. Treat www as a separate browser origin.
- [ ] Verify the new-domain deployment QA account exists and has appropriate scope. Set the LIVE_QA_LOGIN variable in the protected production-deploy environment and confirm that LIVE_QA_PASS belongs to that account. The workflow passes the configured login to scripts/ci-live-verify.sh. Use SMOKE_LOGIN for the separate live-screen-smoke.sh script. Confirm login and intended dashboard content through protected QA. A login redirect alone is insufficient.
- [ ] Pilot one approved test counter. Record old queue totals, drain on original origin, reconcile server acknowledgements and duplicates, then switch. Keep old storage intact. Verify Windows Agent URL, heartbeat, printer binding, one non-fiscal bill and one KOT, offline enqueue, reconnect exactly once, restart and repeat login. Stop expansion on loss, duplicates or printing failure.
- [ ] Reconcile each previously offline shop separately in the private register below, including every attached counter. Locate the reported 1.0.0 install, verify its upgrade or confirmed decommission and account for any additional devices. For each row record version, source and target origin, last heartbeat, queue before/after, acknowledgements, print result, operator and time. Silence cannot close a row.

| Private register slot | Status |
|---|---|
| 1 | Pending identification and verification |
| 2 | Pending identification and verification |
| 3 | Pending identification and verification |
| 4 | Pending identification and verification |
| 5 | Pending identification and verification |

- [ ] Roll out in batches across browser POS/PWA, Windows, Android POS, Waiter, Rider, Caller ID SIM and Plus, DI and FBR POS. Check fresh install and upgrade, saved base URLs, reauthentication, polling, sync and release signatures. Verify both Windows formats and plan restrictions. Test fiscal paths only with isolated sandbox fixtures. Never submit a real invoice or replay an ambiguous write.
- [ ] Verify API consumers, OAuth return URLs, partner allowlists, webhook signatures, retry/idempotency and acknowledgements with authorized test callbacks. Keep old app methods and active sessions available through transition.

## 3. Mail

- [ ] Restore old support and noreply history privately. Verify new support external receipt and reply, application noreply delivery, envelope sender, reply routing and bounce handling. Record received SPF, DKIM signing domain, DMARC alignment and disposition without headers or addresses. Check all job and notification senders.
- [ ] Recheck null MX. Forwarders cannot receive through null MX. If inbound transition is needed, provision and test the provider and explicit admin, support and noreply aliases to new support before switching MX. Check for loops and retest externally. Preserve previous records for rollback.

## 4. Public trial and rollback

Maintain a reviewed public path map. Exclude API, callbacks, auth/session flows, signed URLs, offline sync, ACME and non-GET/HEAD requests from blanket redirects. Trial each eligible mapping with 302 and short/no caching. Check the final page content and canonical link, escaped paths, repeated query keys, HTTP entry and HTTPS. Promote only verified mappings to 301/308. Permanent responses can remain cached after rollback.

    python3 scripts/ops/domain_redirect_check.py trial /download
    python3 scripts/ops/domain_redirect_check.py trial /downloads/taxnest-pos.apk /downloads/taxnest-fbr-pos.apk /downloads/taxnest-waiter.apk /downloads/taxnest-rider.apk /downloads/taxnest-di.apk /downloads/taxnest-caller.apk /downloads/taxnest-caller-plus.apk
    python3 scripts/ops/domain_redirect_check.py permanent /download
    (cd scripts/ops && python3 -m unittest test_domain_redirect_check)

Use / separately only when mapped. The checker tests anonymous HTTPS GET on both legacy hosts and new www, exact Location and primary 200 independently. A transport pass still requires checking genuine page content. Check other mapped paths individually. Never pass private URLs.

On failure pause rollout, preserve queues, restore affected versioned settings, DNS or aliases, validate Apache before graceful reload and retest both origins through TTL expiry. Reconcile new writes and inbound mail before any data recovery. Never overwrite live data with an older snapshot.

## 5. Separate completion decisions

- [ ] Operational shift date (PKT) **pending**. Record last confirmed client, all acceptance results and remaining exceptions. Keep the bridge during observation.
- [ ] Use scripts/ops/legacy-traffic.py locally on current and rotated logs. Keep only daily route counts. Track coverage, errors and known probes. Investigate unexplained successful Caller/POS traffic privately. Require 30 consecutive complete days after the last confirmed migration with no genuine legacy app traffic. Restart after a later migration or coverage gap. Retest canonical paths and reconcile all offline counters.
- [ ] Bridge retirement date (PKT) **pending**. Remove only app compatibility after acceptance and approved release. Retest public mappings, TLS, API behavior and mail. Restore the bridge if missed clients emerge.
- [ ] Keep registration renewed. Maintain redirects, DNS and TLS for at least a year from verified public cutover. Review residual links before ending redirects. End separate legacy hosting only after restore, billing and dependency checks prove it supplies no remaining service. Never cancel the domain.
