<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\HrOrganization;
use App\Services\HrReviewedTerms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class HrReviewedTermsTest extends TestCase
{
    use RefreshDatabase;

    public function test_reviewed_evidence_stays_disabled_is_idempotent_and_never_changes_existing_access(): void
    {
        $site = HrOrganization::create(['name'=>'Fictional HR site','timezone'=>'UTC','status'=>'active']);
        $foreign = HrOrganization::create(['name'=>'Fictional other site','timezone'=>'UTC','status'=>'active']);
        $reviewer = AdminUser::create(['role'=>'super_admin','name'=>'Synthetic reviewer',
            'email'=>'term-reviewer@example.test','password'=>'SyntheticOnly123!']);
        $viewer = AdminUser::create(['role'=>'viewer','name'=>'Synthetic viewer',
            'email'=>'term-viewer@example.test','password'=>'SyntheticOnly123!']);
        $service = app(HrReviewedTerms::class);
        $review = ['starts_at_utc'=>'2027-02-01 00:00:00','ends_at_utc'=>'2027-03-01 00:00:00',
            'review_reference'=>'fictional-review-123'];
        $this->actingAs($viewer, 'admin');
        try {
            $service->record($site->id, $review);
            $this->fail('Viewer recorded paid evidence.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->actingAs($reviewer, 'admin');
        $id = $service->record($site->id, $review);
        $this->assertSame($id, $service->record($site->id, $review));
        foreach ([[$foreign->id, $review], [$site->id, array_replace($review, ['ends_at_utc'=>'2027-04-01 00:00:00'])]] as [$siteId, $changed]) {
            try {
                $service->record($siteId, $changed);
                $this->fail('A reference was reused for changed review evidence.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('review.review_reference', $exception->errors());
            }
        }
        $this->assertDatabaseCount('hr_paid_access_terms', 1);
        $this->assertDatabaseHas('hr_paid_access_terms', [
            'id'=>$id,'organization_id'=>$site->id,'reviewed_by'=>$reviewer->id,'enabled'=>false,
            'review_reference_hash'=>hash('sha256', $review['review_reference']),
        ]);
        $this->assertDatabaseHas('hr_organizations', ['id'=>$site->id, 'paid_access_required'=>false]);
        $this->assertSame(1, DB::table('admin_audit_logs')->where('action', 'hr_term_evidence_recorded')->count());

        // Seed a preverified active term to exercise revocation only (no activation API).
        DB::table('hr_paid_access_terms')->where('id', $id)->update(['enabled'=>true]);
        try {
            $service->revoke($foreign->id, $id);
            $this->fail('A term from another workspace was revoked.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
        $service->revoke($site->id, $id);
        $service->revoke($site->id, $id);
        $this->assertDatabaseHas('hr_paid_access_terms', ['id'=>$id, 'enabled'=>false]);
        // A repeat of an earlier review after withdrawal is correlation only.
        // It must not reactivate the term, opt in the workspace or duplicate an audit.
        $withdrawn = (array) DB::table('hr_paid_access_terms')->find($id);
        $this->assertSame($id, $service->record($site->id, $review));
        foreach (['enabled', 'paid_access_required'] as $field) {
            try {
                $service->record($site->id, $review + [$field => true]);
                $this->fail('Activation flags cannot be supplied to evidence review.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('review', $exception->errors());
            }
        }
        $this->assertSame($withdrawn, (array) DB::table('hr_paid_access_terms')->find($id));
        $this->assertDatabaseCount('hr_paid_access_terms', 1);
        $this->assertDatabaseHas('hr_organizations', ['id' => $site->id, 'paid_access_required' => false]);
        $this->assertSame(1, DB::table('admin_audit_logs')->where('action', 'hr_term_evidence_recorded')->count());
        $this->assertSame(1, DB::table('admin_audit_logs')->where('action', 'hr_term_access_revoked')->count());
    }
}
