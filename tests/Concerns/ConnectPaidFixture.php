<?php

namespace Tests\Concerns;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\PaymentProof;
use App\Models\ScopedProductEntitlement;
use App\Services\TaxNestConnect\ActivatePaidTerm;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait ConnectPaidFixture
{
    private function assertPaidStatement(Company $company, string $module): void
    {
        $finance = app(\App\Services\TaxNestConnect\CommercialFinance::class);
        $term = ScopedProductEntitlement::where('scope_id', $company->id)->where('module_key', $module)->sole();
        $reference = substr($term->source_reference, strlen('connect-purchase:'));
        $guard = auth('admin');
        $actor = $guard->user();
        try {
            $guard->setUser(AdminUser::create(['name' => 'Fixture billing', 'email' => Str::uuid().'@example.test',
                'password' => 'fixture-only', 'role' => 'super_admin']));
            $id = (string) Str::uuid();
            $due = today()->addDay()->toDateString();
            $first = $finance->issue($company->id, $reference, $id, 2, $due);
            $second = $finance->issue($company->id, $reference, $id, 2, $due);
            self::assertSame($first->id, $second->id);
            self::assertSame(145, $first->document_snapshot['total_minor']);
            self::assertSame($module, $first->document_snapshot['service']);
            self::assertCount(1, $first->document_snapshot['lines']);
            self::assertSame(1, DB::table('connect_usage_statements')->where('entitlement_id', $term->id)->count());
        } finally {
            $actor ? $guard->setUser($actor) : $guard->forgetUser();
        }
    }

    private function paidConnectTerm(Company $company, string $module): ScopedProductEntitlement
    {
        $environment = app()->environment();
        $previous = config('taxnest-connect-billing');
        $guard = auth('admin');
        $actor = $guard->user();
        try {
            app()->instance('env', 'production');
            config(['taxnest-connect-billing.production_purchase_enabled' => true,
                'taxnest-connect-billing.production_purchase_company_ids' => (string) $company->id]);
            $reviewer = AdminUser::create(['name' => 'Fixture reviewer', 'email' => Str::uuid().'@example.test',
                'password' => 'fixture-only', 'role' => 'super_admin']);
            $guard->setUser($reviewer);
            $snapshot = json_encode(['version' => 2, 'currency' => 'PKR', 'service' => $module, 'term_months' => 1,
                'subtotal_minor' => 9000, 'discount_minor' => 0, 'quoted_total_minor' => 9000,
                'invoice_allowance' => 1, 'overage_unit_minor' => 145, 'expires_on' => today()->addDay()->toDateString(), 'environment' => 'production'], JSON_THROW_ON_ERROR);
            $id = DB::table('connect_billing_quotes')->insertGetId(['company_id' => $company->id, 'created_by_admin_id' => $reviewer->id,
                'reference' => (string) Str::uuid(), 'request_id' => (string) Str::uuid(), 'snapshot' => $snapshot,
                'snapshot_hash' => hash('sha256', $snapshot), 'created_at' => now()]);
            $proof = new PaymentProof(['company_id' => $company->id, 'amount' => '90.00', 'payment_method' => 'bank',
                'reference' => 'SYN-'.Str::uuid(), 'proof_path' => 'fixture.txt', 'status' => 'pending',
                'request_type' => PaymentProof::CONNECT_PURCHASE]);
            $proof->forceFill(['connect_quote_id' => $id])->save();

            return DB::transaction(function () use ($proof, $reviewer, $company) {
                $proof->update(['status' => 'verified', 'verified_by' => $reviewer->id, 'verified_at' => now()]);

                return app(ActivatePaidTerm::class)->activate($company->id, $proof->id);
            });
        } finally {
            $actor ? $guard->setUser($actor) : $guard->forgetUser();
            config(['taxnest-connect-billing' => $previous]);
            app()->instance('env', $environment);
        }
    }
}
