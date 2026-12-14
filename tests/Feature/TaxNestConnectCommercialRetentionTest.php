<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\PaymentProof;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

final class TaxNestConnectCommercialRetentionTest extends TestCase
{
    use RefreshDatabase;

    private function company(): Company
    {
        return Company::create([
            'name' => 'Synthetic Connect retention tenant',
            'ntn' => (string) random_int(1000000, 9999999),
            'product_type' => 'di',
            'status' => 'approved',
            'company_status' => 'active',
        ]);
    }

    private function invoice(Company $company, string $kind, string $number): SubscriptionInvoice
    {
        return SubscriptionInvoice::create([
            'company_id' => $company->id,
            'amount' => 100,
            'status' => 'paid',
            'due_date' => today(),
            'paid_at' => now(),
            'document_number' => $number,
            'document_snapshot' => ['version' => 1, 'kind' => $kind],
        ]);
    }

    public function test_issued_connect_purchase_invoice_and_receipt_cannot_be_deleted(): void
    {
        $invoice = $this->invoice($this->company(), PaymentProof::CONNECT_PURCHASE, 'CON-RETENTION');
        $payment = SubscriptionPayment::create([
            'subscription_invoice_id' => $invoice->id,
            'amount' => 100,
            'payment_method' => 'cash',
            'transaction_ref' => 'SYNTHETIC-RETENTION',
            'paid_at' => now(),
            'receipt_number' => 'RCP-RETENTION',
            'receipt_snapshot' => ['version' => 1, 'kind' => PaymentProof::CONNECT_PURCHASE],
        ]);

        foreach ([$payment, $invoice] as $record) {
            try {
                $record->delete();
                self::fail('Issued Connect commercial evidence was deleted.');
            } catch (LogicException $error) {
                self::assertStringContainsString('Retain issued Connect billing', $error->getMessage());
            }
        }

        $this->assertDatabaseHas('subscription_invoices', ['id' => $invoice->id]);
        $this->assertDatabaseHas('subscription_payments', ['id' => $payment->id]);
    }

    public function test_usage_invoice_is_retained_without_blocking_unrelated_legacy_cleanup(): void
    {
        $company = $this->company();
        $usage = $this->invoice($company, SubscriptionInvoice::CONNECT_USAGE, 'CON-USG-RETENTION');
        $legacy = SubscriptionInvoice::create([
            'company_id' => $company->id,
            'amount' => 1,
            'status' => 'pending',
            'due_date' => today(),
            'document_number' => 'LEGACY-CLEANUP',
            'document_snapshot' => ['version' => 1, 'kind' => 'subscription'],
        ]);

        try {
            $usage->delete();
            self::fail('Issued Connect usage invoice was deleted.');
        } catch (LogicException $error) {
            self::assertStringContainsString('Retain issued Connect billing', $error->getMessage());
        }

        self::assertTrue($legacy->delete());
        $this->assertDatabaseHas('subscription_invoices', ['id' => $usage->id]);
        $this->assertDatabaseMissing('subscription_invoices', ['id' => $legacy->id]);
    }
}
