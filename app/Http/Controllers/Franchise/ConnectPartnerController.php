<?php

namespace App\Http\Controllers\Franchise;

use App\Http\Controllers\Controller;
use App\Models\Franchise;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

final class ConnectPartnerController extends Controller
{
    public function index(Request $request): Response
    {
        $companies = $this->assignedCompanies();
        $filters = $request->validate([
            'review' => ['nullable', Rule::in(['pending', 'approved'])],
        ]);
        $review = $filters['review'] ?? null;

        $results = $companies
            ->when($review, fn ($query) => $query->where('status', $review))
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(20)
            ->appends($review ? ['review' => $review] : []);

        return response()->view('franchise.connect.customers', ['companies' => $results, 'review' => $review])
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(int $companyId): Response
    {
        $company = $this->assignedCompanies()->whereKey($companyId)->firstOrFail();

        return response()->view('franchise.connect.customer', ['company' => $company])
            ->header('Cache-Control', 'private, no-store');
    }

    private function assignedCompanies(): HasMany
    {
        abort_unless(\App\Services\TaxNestConnect\PartnerBranchConsent::enabled(), 404);

        $franchise = auth('franchise')->user();
        abort_unless($franchise instanceof Franchise, 403);

        // Referral attribution is not consent to act for a customer. This
        // read-only view deliberately never loads invoice or credential data.
        $relation = $franchise->companies();
        $relation->select(['id', 'name', 'account_code', 'status']);

        return $relation;
    }
}
