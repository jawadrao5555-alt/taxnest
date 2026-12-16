<?php

namespace App\Services\TaxNestConnect;

/** Present existing recovery evidence without forwarding provider bodies, codes or credentials. */
final class DeveloperInvoiceDiagnostic
{
    public static function include(array $result, bool $requested): array
    {
        if (! $requested) {
            return $result;
        }

        $service = $result['service'] ?? '';
        $status = $result['status'] ?? '';
        $dispatch = match ($service) {
            'fbr_pos' => config('taxnest-connect.ims_production_dispatch'),
            'fbr_di' => config('taxnest-connect.di_production_dispatch'),
            'pra_eims' => config('taxnest-connect.pra_cloud_production'),
            default => null,
        };
        $hasNumber = is_string($result['fiscal_number'] ?? null) && trim($result['fiscal_number']) !== '';
        [$reason, $message, $next] = match (true) {
            $status === 'ims_local_accepted' && $hasNumber
                && ($result['central_verification'] ?? '') === 'independently_reviewed' => [
                    'central_confirmed', 'IMS accepted the invoice and matching central evidence was reviewed.',
                    'Use the saved original. Do not submit it again.',
                ],
            $status === 'ims_local_accepted' && $hasNumber => [
                'ims_local_only', 'Local IMS accepted the invoice. Central confirmation has not been verified.',
                'Check the saved original for central evidence. Do not resubmit.',
            ],
            $status === 'accepted' && $hasNumber && in_array($service, ['fbr_di', 'pra_eims'], true) => [
                'provider_accepted', 'Matching provider acceptance is recorded.',
                'Use the saved original. Do not submit it again.',
            ],
            $status === 'rejected' && in_array($service, ['fbr_di', 'pra_eims'], true) => [
                'provider_rejected', 'A matched provider rejection is recorded.',
                'Ask the company owner to review the rejected original and its configuration before any correction.',
            ],
            $status === 'ims_rejected' && $service === 'fbr_pos' => [
                'ims_rejected', 'The paired IMS returned a rejection for this original.',
                'Ask the company owner to review this original and its IMS setup before any correction.',
            ],
            $status === 'received' && $dispatch === false => [
                'dispatch_paused', 'Connect saved the request, but production dispatch for this service is off.',
                'Ask the company owner to check service setup. Do not send a new invoice to test status.',
            ],
            $status === 'received' => [
                'not_dispatched', 'Connect saved the request, but dispatch is not recorded.',
                'Ask the company owner to check the approved branch setup.',
            ],
            $status === 'pending' => [
                'response_pending', 'A verified response is not yet recorded.',
                'Check the same original again later. Do not submit a replacement.',
            ],
            $status === 'verification_pending' => [
                'outcome_unverified', 'Connect cannot verify the final outcome from the saved evidence.',
                'Recover the same original again later, or ask the owner to reconcile it. Do not resubmit.',
            ],
            default => [
                'unknown', 'Connect has no verified explanation for this state.',
                'Ask the company owner to reconcile the same original. Do not resubmit based on this result.',
            ],
        };

        $source = match ($reason) {
            'dispatch_paused' => 'taxnest',
            'provider_accepted', 'provider_rejected', 'central_confirmed' => 'provider',
            'ims_local_only', 'ims_rejected' => 'local_ims',
            'response_pending', 'outcome_unverified' => 'pending',
            default => 'unknown',
        };
        $result['diagnostic'] = ['reason' => $reason, 'source' => $source, 'message' => $message, 'next_action' => $next];

        return $result;
    }
}
