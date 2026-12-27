<?php

namespace Tests\Feature;

use App\Http\Controllers\SmartInvoiceImportController;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class SourceReviewIntentTest extends TestCase
{
    public function test_only_explicit_confirmed_approval_requests_drafts(): void
    {
        $method = new \ReflectionMethod(SmartInvoiceImportController::class, 'approvalRequested');
        $read = fn (array $body) => $method->invoke(null, Request::create(
            '/invoices/import/42/source-review?review_action=approve&approve=1', 'POST', $body
        ));

        $this->assertFalse($read([]));
        $this->assertFalse($read(['approve' => '1']));
        $this->assertFalse($read(['review_action' => 'refresh', 'approve' => '1']));
        $this->assertTrue($read(['review_action' => 'approve', 'approve' => '1']));
        foreach ([
            ['review_action' => 'approve'],
            ['review_action' => 'approve', 'approve' => '0'],
            ['review_action' => 'unknown', 'approve' => '1'],
        ] as $bad) {
            try {
                $read($bad);
                $this->fail('Expected a review intent validation error.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($bad['review_action'] === 'approve' ? 'approve' : 'review_action', $e->errors());
            }
        }
    }
}
