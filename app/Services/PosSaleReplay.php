<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

/**
 * Receipt acceptance identity is not the receipt. Keep only enough information
 * to acknowledge a retry, independently of bill, archive and print retention.
 */
final class PosSaleReplay
{
    public const TABLE = 'pos_sale_replays';

    private static function digest(string $uuid): string
    {
        // The working UUID indexes on production MariaDB are case insensitive.
        return hash('sha256', mb_strtolower(trim($uuid)));
    }

    public static function find(string $stream, int $companyId, string $uuid, bool $lock = false): ?object
    {
        if ($uuid === '' || mb_strlen($uuid) > 64 || !Schema::hasTable(self::TABLE)) {
            return null;
        }

        $query = DB::table(self::TABLE)->where([
            'stream' => $stream,
            'company_id' => $companyId,
            'retry_hash' => self::digest($uuid),
        ]);

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    public static function remember(string $stream, $bill, string $uuid, ?string $agentSaleHash = null): void
    {
        if ($uuid === '' || !Schema::hasTable(self::TABLE)) {
            return;
        }
        if (DB::transactionLevel() < 1) {
            throw new LogicException('POS receipt acceptance must share the sale transaction.');
        }
        $stored = self::find($stream, (int) $bill->company_id, $uuid, true);
        if ($stored) {
            if ((int) $stored->transaction_id !== (int) $bill->id) {
                throw new LogicException('POS retry key is already bound to a different sale.');
            }

            return;
        }

        DB::table(self::TABLE)->insert([
            'stream' => $stream,
            'company_id' => $bill->company_id,
            'retry_hash' => self::digest($uuid),
            'agent_sale_hash' => $agentSaleHash,
            'branch_id' => $bill->branch_id,
            'created_by' => $bill->created_by,
            'transaction_id' => $bill->id,
            'invoice_number' => $bill->invoice_number,
            'total_amount' => $bill->total_amount,
            'payment_method' => $bill->payment_method,
            'invoice_mode' => $bill->invoice_mode,
            'fiscal_status' => $stream === 'pos' ? $bill->pra_status : $bill->fbr_status,
            'created_at' => now(),
        ]);
    }

    public static function requestedBranch(Request $request): ?int
    {
        $agentBranch = $request->attributes->get('agent_core_sale_branch_id');
        if ($agentBranch !== null) {
            return (int) $agentBranch;
        }

        $explicit = (int) $request->input('offline_branch_id');
        if ($explicit <= 0) {
            return null;
        }
        abort_unless(app(BranchContextService::class)->canAccess($explicit), 403, 'No access to this branch.');

        return $explicit;
    }

    public static function branchForNewSale(Request $request, int $companyId): ?int
    {
        if ($request->attributes->has('agent_core_sale_branch_id')) {
            return self::requestedBranch($request);
        }

        $explicit = (int) $request->input('offline_branch_id');
        // Preserve the browser's established new-sale fallback for stale
        // tags or another company's branch. This is never a replay lookup:
        // saved receipts always go through assertBranch's strict scope check.
        if ($explicit <= 0 || !Schema::hasTable('branches') || !DB::table('branches')
            ->where('company_id', $companyId)->where('id', $explicit)->exists()) {
            return null;
        }

        return self::requestedBranch($request);
    }

    public static function assertBranch(?int $branchId, Request $request): void
    {
        if ($branchId !== null && !$request->attributes->has('agent_core_sale_branch_id')) {
            abort_unless(app(BranchContextService::class)->canAccess($branchId), 403, 'No access to this branch.');
        }
        $explicit = self::requestedBranch($request);
        abort_if(($explicit !== null || $request->attributes->has('agent_core_sale_branch_id')) && $branchId !== $explicit, 409, 'Retry belongs to a different branch.');
    }

    public static function assertAgentPayload(Request $request, ?object $marker): void
    {
        $expected = $marker->agent_sale_hash ?? null;
        $received = $request->attributes->get('agent_core_sale_fingerprint');
        abort_if($expected !== null && $received !== null && !hash_equals($expected, $received), 409,
            'This Agent receipt key was already used for different sale details.');
    }

    public static function respond(Request $request, object $marker, string $redirectRoute)
    {
        self::assertBranch($marker->branch_id === null ? null : (int) $marker->branch_id, $request);
        self::assertAgentPayload($request, $marker);
        $message = __('pos.invoice_already_synced', ['number' => $marker->invoice_number]);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'replayed' => true,
                'receipt_unavailable' => true,
                'transaction_id' => (int) $marker->transaction_id,
                'invoice_number' => $marker->invoice_number,
                'total_amount' => (float) $marker->total_amount,
                'payment_method' => $marker->payment_method,
                'invoice_mode' => $marker->invoice_mode,
                $marker->stream === 'pos' ? 'pra_status' : 'fbr_status' => $marker->fiscal_status,
                'message' => $message,
            ]);
        }

        return redirect()->route($redirectRoute)->with('success', $message);
    }
}
