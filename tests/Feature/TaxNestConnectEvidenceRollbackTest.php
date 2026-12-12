<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use RuntimeException;
use Tests\TestCase;

final class TaxNestConnectEvidenceRollbackTest extends TestCase
{
    public function test_empty_downgrade_and_upgrade_but_used_holds_and_purchase_evidence_survive(): void
    {
        $original = DB::getDefaultConnection();
        config(['database.connections.connect_rollback' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::setDefaultConnection('connect_rollback');
        try {
            Schema::create('payment_proofs', fn (Blueprint $table) => $table->id());
            $di = require database_path('migrations/2027_01_01_000145_create_connect_di_sandbox_dispatches.php');
            $billing = require database_path('migrations/2027_01_01_000147_create_connect_bank_claims.php');
            foreach ([$di, $billing] as $migration) {
                $migration->up();
                $migration->down();
                $migration->up();
            }
            DB::table('connect_di_sandbox_dispatches')->insert([
                'inbox_id' => 1, 'native_invoice_id' => 1, 'grant_id' => 1, 'grant_generation' => 1,
                'original_digest' => str_repeat('1', 64), 'wire_digest' => str_repeat('2', 64),
                'wire_encrypted' => 'fictional', 'state' => 'claimed',
            ]);
            $this->retained(fn () => $di->down());
            self::assertTrue(Schema::hasTable('connect_di_sandbox_acknowledgements'));
            self::assertSame('claimed', DB::table('connect_di_sandbox_dispatches')->value('state'));
            DB::table('payment_proofs')->insert(['id' => 1, 'connect_evidence_hash' => str_repeat('3', 64)]);
            $this->retained(fn () => $billing->down());
            self::assertSame(str_repeat('3', 64), DB::table('payment_proofs')->value('connect_evidence_hash'));
            self::assertTrue(Schema::hasTable('connect_invoice_admissions'));
            DB::table('payment_proofs')->delete();
            DB::table('connect_bank_claims')->insert(['transfer_hash' => str_repeat('4', 64), 'connect_proof_id' => 2]);
            $this->retained(fn () => $billing->down());
            self::assertTrue(Schema::hasTable('connect_accepted_usage'));
            self::assertEquals(2, DB::table('connect_bank_claims')->value('connect_proof_id'));
        } finally {
            DB::setDefaultConnection($original);
            DB::purge('connect_rollback');
        }
    }

    private function retained(callable $downgrade): void
    {
        try {
            $downgrade();
            self::fail('A rollback must preserve existing evidence.');
        } catch (RuntimeException $e) {
            self::assertStringStartsWith('Disable new', $e->getMessage());
        }
    }
}
