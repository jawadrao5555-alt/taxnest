<?php

namespace Tests\Unit\TaxNestConnect;

use App\Services\TaxNestConnect\InvoiceIdentity;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class InvoiceIdentityTest extends TestCase
{
    public function test_identity_is_stable_across_transport_and_isolated_by_scope(): void
    {
        $identity = new InvoiceIdentity(1, 2, 'sandbox', 'fbr_pos', 'INV-1');
        self::assertSame($identity->key(), (new InvoiceIdentity(1, 2, 'sandbox', 'fbr_pos', 'INV-1'))->key());
        foreach ([
            new InvoiceIdentity(2, 2, 'sandbox', 'fbr_pos', 'INV-1'),
            new InvoiceIdentity(1, 3, 'sandbox', 'fbr_pos', 'INV-1'),
            new InvoiceIdentity(1, 2, 'production', 'fbr_pos', 'INV-1'),
            new InvoiceIdentity(1, 2, 'sandbox', 'pra_eims', 'INV-1'),
            new InvoiceIdentity(1, 2, 'sandbox', 'fbr_pos', 'INV-2'),
        ] as $other) {
            self::assertNotSame($identity->key(), $other->key());
        }
    }

    public function test_digest_normalizes_map_order_but_preserves_list_order(): void
    {
        $a = InvoiceIdentity::digest(['total' => '12.00', 'lines' => [['sku' => 'A', 'qty' => '1'], ['sku' => 'B']]]);
        $b = InvoiceIdentity::digest(['lines' => [['qty' => '1', 'sku' => 'A'], ['sku' => 'B']], 'total' => '12.00']);
        self::assertSame($a, $b);
        InvoiceIdentity::assertReplay($a, $b);
        self::assertNotSame($a, InvoiceIdentity::digest(['total' => '12.00', 'lines' => [['sku' => 'B'], ['sku' => 'A', 'qty' => '1']]]));
    }

    public function test_changed_payload_is_rejected(): void
    {
        $this->expectException(DomainException::class);
        InvoiceIdentity::assertReplay(InvoiceIdentity::digest(['total' => '12.00']), InvoiceIdentity::digest(['total' => '13.00']));
    }

    public function test_floating_point_money_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        InvoiceIdentity::digest(['total' => 12.01]);
    }

    public function test_unknown_environment_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new InvoiceIdentity(1, 2, 'unknown', 'fbr_pos', 'INV-1');
    }
}
