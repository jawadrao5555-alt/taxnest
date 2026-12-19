<?php

namespace App\Services;

use App\Models\User;

/** Query-only FBR bounds for an already authorized private archive capture. */
final readonly class FbrReportArchiveScope
{
    private function __construct(
        public int $companyId,
        private ?int $activeBranch,
        private ?int $explicitBranch,
        private ?int $cashierId,
    ) {
    }

    public static function fromAuthorizedArchive(object $report, array $filters): self
    {
        $actor = User::where('company_id', $report->company_id)->findOrFail($report->actor_id);
        $cashierId = in_array($actor->pos_role, ['pos_cashier', 'local_viewer'], true) ? (int) $actor->id : null;
        if ($report->cashier_scope !== ($cashierId === null ? 'report-policy' : (string) $cashierId)) {
            throw new \UnexpectedValueException('Stored FBR report cashier scope changed.');
        }

        return new self(
            (int) $report->company_id,
            $report->branch_id === null ? null : (int) $report->branch_id,
            isset($filters['branch_id']) ? (int) $filters['branch_id'] : null,
            $cashierId,
        );
    }

    public function apply($query): void
    {
        if ($this->cashierId !== null) {
            $query->where('created_by', $this->cashierId);
        }
        if ($this->explicitBranch !== null) {
            $query->where('branch_id', $this->explicitBranch);
        } elseif ($this->activeBranch !== null) {
            $query->where(fn ($branch) => $branch->where('branch_id', $this->activeBranch)->orWhereNull('branch_id'));
        }
    }
}
