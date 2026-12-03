<?php

namespace App\Console\Commands;

use App\Jobs\DispatchConnectDiSandbox;
use App\Services\TaxNestConnect\DiSandboxIntake;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Repairs the commit-to-queue gap. Only a reservation that has never been claimed can be queued. */
final class ResumeConnectDiSandbox extends Command
{
    protected $signature = 'connect:di-resume-sandbox {reference : Original Connect reference}';

    protected $description = 'Queue a previously reserved, unsent Connect DI sandbox invoice';

    public function handle(): int
    {
        if (! DiSandboxIntake::canDispatch()) {
            $this->error('Connect DI sandbox dispatch is disabled.');

            return self::FAILURE;
        }
        $id = DB::table('connect_di_sandbox_dispatches as d')->join('connect_invoice_inbox as i', 'i.id', '=', 'd.inbox_id')
            ->where('i.reference', $this->argument('reference'))->where('i.environment', 'sandbox')
            ->where('i.service', 'fbr_di')->where('i.dispatch_intended', true)->where('d.state', 'queued')
            ->whereNull('d.claimed_at')->value('d.inbox_id');
        if (! $id) {
            $this->warn('No unsent sandbox reservation matches.');

            return self::FAILURE;
        }
        DispatchConnectDiSandbox::dispatch($id);
        $this->info('The unsent reservation has been queued.');

        return self::SUCCESS;
    }
}
