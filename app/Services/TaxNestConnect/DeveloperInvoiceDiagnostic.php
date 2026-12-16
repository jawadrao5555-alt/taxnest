<?php

namespace App\Services\TaxNestConnect;

use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Present existing recovery evidence without forwarding provider bodies, codes or credentials. */
final class DeveloperInvoiceDiagnostic
{
    /**
     * Wrap payload normalization only, after ProductionGrant authorizes the scope.
     * Auth, original lookup, provider responses and submission must never enter this wrapper.
     */
    public static function validatePayload(Closure $normalize, bool $requested): array
    {
        if (! $requested) {
            return $normalize();
        }
        try {
            return $normalize();
        } catch (ValidationException $error) {
            $fields = [];
            foreach (array_keys($error->errors()) as $key) {
                $key = preg_replace('/\Alines\.[0-9]{1,3}(?=\.|\z)/', 'lines.*', $key);
                if ($key === 'lines.*.service_code') {
                    $key = 'lines.*.item_code';
                }
                if (isset(self::PAYLOAD_FIELDS[$key])) {
                    $fields[$key] = self::PAYLOAD_FIELDS[$key];
                }
            }
        } catch (HttpExceptionInterface $error) {
            if ($error->getStatusCode() !== 422) {
                throw $error;
            }
            // Cross-field shape and arithmetic guards have no field-specific evidence.
            $fields = [];
        }
        ksort($fields);

        throw new HttpResponseException(response()->json([
            'message' => 'Invoice payload validation failed.',
            'diagnostic' => [
                'reason' => 'invalid_invoice_fields',
                'source' => 'request',
                'fields' => $fields ?: ['invoice' => 'Check the documented fields and verify that line and invoice totals reconcile.'],
                'next_action' => 'Check the fields against your scoped guide. If the ID was used before, recover the same original before sending anything again.',
            ],
        ], 422, ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer']));
    }

    private const PAYLOAD_FIELDS = [
        'schema_version' => 'Use the contract version from the scoped guide.',
        'external_invoice_id' => 'Use the original ID and the documented format.',
        'issued_at' => 'Use the documented timestamp format, including the timezone offset.',
        'currency' => 'Use the documented currency.',
        'lines' => 'Provide a list of 1 to 100 invoice lines.',
        'lines.*' => 'Provide only the documented fields on each invoice line.',
        'lines.*.item_code' => 'Check the line item code format.',
        'lines.*.item_type' => 'Check the documented line item types.',
        'lines.*.item_name' => 'Check the line item name format and length.',
        'lines.*.pct_code' => 'Check the required format for the PCT code.',
        'lines.*.tax_rate' => 'Check the line tax rate format.',
        'lines.*.quantity' => 'Send quantity as a string with three decimal places.',
        'lines.*.unit_price' => 'Send unit price as a string with two decimal places.',
        'lines.*.discount_amount' => 'Send the line discount as a string with two decimal places.',
        'lines.*.tax_amount' => 'Send the line tax as a string with two decimal places.',
        'lines.*.line_total' => 'Send the line total as a string with two decimal places.',
        'subtotal' => 'Send subtotal as a string with two decimal places.',
        'discount_amount' => 'Send the discount total as a string with two decimal places.',
        'tax_amount' => 'Send the tax total as a string with two decimal places.',
        'invoice_total' => 'Send the invoice total as a string with two decimal places.',
        'received_amount' => 'Send the received amount as a string with two decimal places.',
        'payment_method' => 'Check the payment methods listed in the scoped guide.',
        'scenario_id' => 'Use the scenario listed for your scoped DI contract.',
        'buyer' => 'Provide the buyer object described in the scoped DI guide.',
        'buyer.name' => 'Check the buyer name format and length.',
        'buyer.address' => 'Check the buyer address format and length.',
        'buyer.province' => 'Check the buyer province format.',
        'buyer.registration_type' => 'Use a supported buyer registration type.',
        'buyer.role' => 'Use a supported buyer role.',
        'buyer.tax_id' => 'Check the expected buyer tax identifier format.',
    ];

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
            $hasNumber && (($service === 'fbr_di' && $status === 'accepted') || ($service === 'pra_eims' && $status === 'pra_accepted')) => [
                'provider_accepted', 'Matching provider acceptance is recorded.',
                'Use the saved original. Do not submit it again.',
            ],
            ($service === 'fbr_di' && $status === 'rejected') || ($service === 'pra_eims' && $status === 'provider_rejected') => [
                'provider_rejected', 'A matched provider rejection is recorded.',
                'Ask the company owner to review the rejected original and its configuration before any correction.',
            ],
            $status === 'ims_rejected' && $service === 'fbr_pos' => [
                'ims_rejected', 'The paired IMS returned a rejection for this original.',
                'Ask the company owner to review this original and its IMS setup before any correction.',
            ],
            $status === 'received' && $dispatch === false => [
                'dispatch_paused', 'Connect saved the request without recorded dispatch. Production dispatch for this service is currently off.',
                'Ask the company owner to check the current setup. This does not identify why dispatch was not previously recorded. Do not send a new invoice to test status.',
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
