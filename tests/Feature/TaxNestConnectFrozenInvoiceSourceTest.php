<?php

namespace Tests\Feature;

use App\Services\TaxNestConnect\FrozenInvoiceSource;
use App\Services\TaxNestConnect\InvoiceIdentity;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

final class TaxNestConnectFrozenInvoiceSourceTest extends TestCase
{
    public function test_returns_only_the_original_payload_of_an_exact_authorized_identity(): void
    {
        $payload = ['external_invoice_id' => 'FICTIONAL:1', 'invoice_total' => '100.00'];
        $identity = new InvoiceIdentity(13, 42, 'sandbox', 'fbr_pos', 'FICTIONAL:1');
        $record = $this->record($identity, $payload);

        self::assertSame($payload, FrozenInvoiceSource::read($record));
        self::assertSame($payload, FrozenInvoiceSource::read($record, $identity));
        foreach ([
            new InvoiceIdentity(14, 42, 'sandbox', 'fbr_pos', 'FICTIONAL:1'),
            new InvoiceIdentity(13, 43, 'sandbox', 'fbr_pos', 'FICTIONAL:1'),
            new InvoiceIdentity(13, 42, 'production', 'fbr_pos', 'FICTIONAL:1'),
            new InvoiceIdentity(13, 42, 'sandbox', 'fbr_di', 'FICTIONAL:1'),
            new InvoiceIdentity(13, 42, 'sandbox', 'fbr_pos', 'FICTIONAL:2'),
        ] as $foreign) {
            self::assertNull(FrozenInvoiceSource::read($record, $foreign));
        }
    }

    public function test_distinguishes_ciphertext_digest_and_original_identity_corruption(): void
    {
        $payload = ['external_invoice_id' => 'FICTIONAL:1', 'invoice_total' => '100.00'];
        $identity = new InvoiceIdentity(13, 42, 'sandbox', 'fbr_pos', 'FICTIONAL:1');
        $record = (array) $this->record($identity, $payload);

        foreach ([
            ['company_id' => '14'], ['branch_id' => 43], ['environment' => 'production'],
            ['service' => 'pra_eims'], ['company_id' => '13str'], ['identity_hash' => null],
            ['payload_hash' => str_repeat('0', 64)], ['payload_encrypted' => 'invalid'],
            ['payload_encrypted' => Crypt::encryptString('{"invalid')],
            ['payload_encrypted' => Crypt::encryptString('null')],
        ] as $change) {
            self::assertNull(FrozenInvoiceSource::read((object) array_replace($record, $change)));
        }

        $changed = array_replace($payload, ['external_invoice_id' => 'FICTIONAL:2']);
        self::assertNull(FrozenInvoiceSource::read($this->record($identity, $changed)));
        $newIdentity = new InvoiceIdentity(13, 42, 'sandbox', 'fbr_pos', 'FICTIONAL:2');
        self::assertNull(FrozenInvoiceSource::read($this->record($newIdentity, $changed), $identity));
    }

    private function record(InvoiceIdentity $identity, array $payload): object
    {
        return (object) [
            'company_id' => (string) $identity->companyId,
            'branch_id' => $identity->branchId,
            'environment' => $identity->environment,
            'service' => $identity->service,
            'identity_hash' => $identity->key(),
            'payload_hash' => InvoiceIdentity::digest($payload),
            'payload_encrypted' => Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR)),
        ];
    }
}
