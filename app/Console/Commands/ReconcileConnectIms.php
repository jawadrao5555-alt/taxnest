<?php

namespace App\Console\Commands;

use App\Services\TaxNestConnect\ImsCentralReview;
use Illuminate\Console\Command;

final class ReconcileConnectIms extends Command
{
    protected $signature = 'connect:ims-reconcile {reference} {evidence : Archived central evidence file} {signature : Detached base64 review signature}';
    protected $description = 'Reconcile one independently reviewed central IMS result without sending an invoice';

    public function handle(): int
    {
        $path = realpath($this->argument('evidence'));
        if (!$path || !is_file($path) || !is_readable($path) || !filesize($path)) {
            return self::FAILURE;
        }

        return ImsCentralReview::reconcile($this->argument('reference'), hash_file('sha256', $path),
            $this->argument('signature')) ? self::SUCCESS : self::FAILURE;
    }
}
