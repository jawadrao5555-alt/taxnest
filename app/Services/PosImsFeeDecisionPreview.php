<?php

namespace App\Services;

/** A read-only, in-memory decision; not authority to charge or waive a fee. */
final readonly class PosImsFeeDecisionPreview
{
    public const POLICY_REVISION = 'ims_tier1_evidence_v1';

    public string $policyRevision;

    public function __construct(
        public int $companyId,
        public int $branchId,
        public string $registrationScopeHash,
        public string $invoiceScope,
        public string $finalizedSaleHash,
        public string $finalizedAtUtc,
        public int $bindingRevisionId,
        public int $factRevisionId,
        public int $proposedRupees,
    ) {
        $this->policyRevision = self::POLICY_REVISION;
    }
}
