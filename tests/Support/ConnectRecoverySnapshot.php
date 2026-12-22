<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/** Fingerprint synthetic rows so a failed assertion does not print invoice data. */
final class ConnectRecoverySnapshot
{
    public static function capture(bool $ims = false): string
    {
        $tables = ['connect_invoice_inbox', 'connect_accepted_usage'];
        if ($ims) {
            $tables[] = 'connect_ims_central_reviews';
        }
        $rows = [];
        foreach ($tables as $table) {
            $fingerprints = DB::table($table)->get()->map(
                static fn ($row) => hash('sha256', serialize($row))
            )->all();
            sort($fingerprints);
            $rows[$table] = $fingerprints;
        }

        return hash('sha256', serialize($rows));
    }
}
