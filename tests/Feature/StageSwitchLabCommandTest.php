<?php

namespace Tests\Feature;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class StageSwitchLabCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_synthetic_rehearsal_stages_and_reconciles_without_patient_or_fiscal_writes(): void
    {
        [$company, $branch] = $this->scope('fictional-a');
        $fixtures = [
            'patients' => ['mrn,name', 'P-1,Private-Patient', null],
            'tests' => ['test_code,name,amount_paisa', 'SYN,Fictional Test,50000', null],
            'orders' => ['patient_id,test_id', 'patients-1,tests-1', null],
            'samples' => ['order_id,barcode', 'orders-1,SAMPLE01', null],
            'results' => ['sample_id,report_ref,result,verified_date', 'samples-1,REPORT01,Private-Result,2026-11-30', null],
            'invoices' => ['patient_id,invoice_number,amount_paisa,fiscal_reference', 'patients-1,IV01,50000,Historic-Fiscal-Ref', 50000],
            'payments' => ['invoice_id,payment_reference,amount_paisa', 'invoices-1,CASH01,20000', 20000],
            'balances' => ['invoice_id,amount_paisa', 'invoices-1,30000', 30000],
            'stock' => ['stock_code,quantity,unit', 'ST01,1.5,units', null],
        ];
        foreach ($fixtures as $dataset => [$headers, $values, $total]) {
            $raw = "source_id,source_date,source_revision,$headers\n$dataset-1,2026-11-29,1,$values\n";
            $preview = $this->stage($company, $branch, $dataset, $raw, $total);
            $this->assertSame('valid_preview', $preview['status']);
            $this->assertDatabaseMissing('switch_lab_batches', ['approval_digest' => $preview['approval_digest']]);
            $applied = $this->stage($company, $branch, $dataset, $raw, $total, $preview['approval_digest']);
            $this->assertSame('staged', $applied['status']);
            $this->assertFalse($applied['fiscal_dispatch']);
            $this->assertSame('already_applied', $this->stage($company, $branch, $dataset, $raw, $total, $preview['approval_digest'])['status']);
        }
        [$code, $output] = $this->invoke(['--reconcile' => true], $company, $branch);
        $this->assertSame(0, $code);
        $summary = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('financial_totals_match', $summary['status']);
        $this->assertSame(['invoices' => 50000, 'payments' => 20000, 'balances' => 30000], $summary['totals_paisa']);
        $this->assertFalse($summary['cutover_approved']);
        $this->assertDatabaseCount('switch_lab_records', 9);
        $this->assertDatabaseCount('switch_lab_batches', 9);
        $this->assertDatabaseCount('health_patients', 0);
        $this->assertDatabaseCount('health_lab_results', 0);
        $this->assertDatabaseCount('fbr_pos_transactions', 0);
        $payload = DB::table('switch_lab_records')->where('dataset', 'invoices')->value('payload');
        $this->assertStringNotContainsString('Historic-Fiscal-Ref', $payload);
        $this->assertSame('Historic-Fiscal-Ref', json_decode(Crypt::decryptString($payload), true)['fiscal_reference']);
    }

    public function test_cross_tenant_references_stale_edits_and_ambiguous_mrns_are_blocked(): void
    {
        [$company, $branch] = $this->scope('fictional-a');
        [$other, $otherBranch] = $this->scope('fictional-b');
        $raw = "source_id\tsource_date\tsource_revision\tOld MRN\tOld Name\nP-1\t2026-11-29\t1\tMRN-1\tPrivate-Patient\n";
        $options = ['--delimiter' => 'tab', '--map' => ['source_id=source_id', 'source_date=source_date', 'source_revision=source_revision', 'mrn=Old MRN', 'name=Old Name']];
        $digest = $this->stage($company, $branch, 'patients', $raw, options: $options)['approval_digest'];
        $this->assertSame('staged', $this->stage($company, $branch, 'patients', $raw, approval: $digest, options: $options)['status']);
        $this->assertStringContainsString('not active', $this->stage($company, $otherBranch, 'patients', $raw, options: $options)['error']);
        $this->assertStringContainsString('does not match', $this->stage($other, $otherBranch, 'patients', $raw, approval: $digest, options: $options)['error']);

        $wrong = "source_id,source_date,source_revision,patient_id,invoice_number,amount_paisa\nI-1,2026-11-29,1,P-1,I-1,200\n";
        $this->assertSame('missing_patient_id', $this->stage($other, $otherBranch, 'invoices', $wrong, 200)['issues'][0]['code']);

        $ambiguous = str_replace('P-1', 'P-2', $raw);
        $this->assertSame('ambiguous_existing_business_id', $this->stage($company, $branch, 'patients', $ambiguous, options: $options)['issues'][0]['code']);
        $changed = str_replace('Private-Patient', 'Private-Change', $raw);
        $this->assertSame('stale_or_conflicting_revision', $this->stage($company, $branch, 'patients', $changed, options: $options)['issues'][0]['code']);
        $changed = str_replace("\t1\t", "\t2\t", $changed);
        $preview = $this->stage($company, $branch, 'patients', $changed, options: $options);
        $this->assertSame(1, $preview['planned']['update']);
        $this->assertSame('staged', $this->stage($company, $branch, 'patients', $changed, approval: $preview['approval_digest'], options: $options)['status']);
        $this->assertDatabaseCount('switch_lab_records', 1);
        $this->assertDatabaseCount('switch_lab_revisions', 1);
    }

    public function test_mismatched_totals_and_malformed_transfers_do_not_apply(): void
    {
        [$company, $branch] = $this->scope('fictional-a');
        $raw = "source_id,source_date,source_revision,mrn,name\nP-1,2026-02-30,1,MRN1,Private-Patient\n";
        $this->assertSame('invalid_required_field', $this->stage($company, $branch, 'patients', $raw)['issues'][0]['code']);
        $raw = "source_id,source_date,source_revision,mrn,name\nP-1,2026-11-30,1,MRN1,\"Private-Patient\n";
        $this->assertStringContainsString('Malformed CSV', $this->stage($company, $branch, 'patients', $raw)['error']);
        $raw = "source_id,source_date,source_revision,patient_id,invoice_number,amount_paisa\nI-1,2026-11-29,1,P-1,I-1,200\n";
        $this->assertSame('source_total_mismatch', $this->stage($company, $branch, 'invoices', $raw, 300)['issues'][0]['code']);
        $this->assertDatabaseCount('switch_lab_batches', 0);
    }

    private function scope(string $name): array
    {
        $company = Company::create(['name' => $name, 'ntn' => $name, 'status' => 'approved', 'product_type' => 'erps', 'erps_vertical' => 'health']);
        $branch = DB::table('branches')->insertGetId(['name' => 'Fictional branch', 'company_id' => $company->id, 'is_active' => true]);

        return [$company->id, $branch];
    }

    private function stage(int $company, int $branch, string $dataset, string $raw, ?int $total = null, ?string $approval = null, array $options = []): array
    {
        $file = tempnam(sys_get_temp_dir(), 'switch-qa-');
        try {
            file_put_contents($file, $raw);
            [$code, $output] = $this->invoke($options + array_filter([
                '--dataset' => $dataset, '--file' => $file, '--authorization' => 'qa-approval-001',
                '--expected-records' => '1', '--expected-total-paisa' => $total, '--apply' => $approval,
            ], fn ($value) => $value !== null), $company, $branch);
        } finally {
            unlink($file);
        }
        $this->assertStringNotContainsString('Private-', $output);

        return json_decode($output, true) ?? ['error' => trim($output), 'exit_code' => $code];
    }

    private function invoke(array $options, int $company, int $branch): array
    {
        $code = Artisan::call('switch:stage-lab', $options + ['company' => $company, 'branch' => $branch, 'source' => 'qa-vendor']);

        return [$code, Artisan::output()];
    }
}
