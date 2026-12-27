<?php

namespace App\Http\Controllers;

use App\Models\Supplier;
use App\Services\ConsultantService;
use App\Services\DistributionPurchasing;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class DistributionPurchaseController extends Controller
{
    public function __invoke(Request $request, DistributionPurchasing $purchases, int $supplier)
    {
        abort_unless(app()->environment(['local', 'testing']), 404);
        abort_if(session()->has('impersonation') || session()->has(ConsultantService::SESSION_KEY), 403);
        $actor = $request->user();
        $company = (int) $actor->company_id;
        $scope = ['company_id' => $company, 'supplier_id' => $supplier];

        return DB::transaction(function () use ($request, $purchases, $supplier, $actor, $company, $scope) {
            // Reuse the service's persisted administrator, company and supplier checks under lock.
            $currency = $request->validate(['currency' => 'required|string|regex:/^[A-Z]{3}$/D'])['currency'];
            $balance = $purchases->payableMinor($actor, $supplier, $currency);
            $documents = DB::table('distribution_purchase_documents')->where($scope)->where('currency', $currency);
            $vendor = Supplier::where('company_id', $company)->findOrFail($supplier);

            if ($request->isMethod('post')) {
                $data = $request->validate([
                    'kind' => 'required|in:order,receipt,credit',
                    'reference' => 'required|string|max:64',
                    'key' => 'required|uuid',
                    'amount' => 'required|integer|min:1',
                    'quantity' => 'required|string|max:32',
                    'unit' => 'required_if:kind,order|integer|min:1',
                    'warehouse' => 'required_if:kind,order|integer|min:1',
                    'parent' => 'required_unless:kind,order|integer|min:1',
                    'damaged' => 'required_if:kind,receipt|string|max:32',
                    'expiry' => 'nullable|date_format:Y-m-d',
                ]);
                if ($data['kind'] !== 'order') {
                    abort_unless($documents->where('id', $data['parent'])
                        ->where('kind', $data['kind'] === 'receipt' ? 'order' : 'receipt')->lockForUpdate()->first(), 404);
                }
                if ($data['kind'] === 'credit') {
                    $request->validate(['quantity' => 'integer|min:1']);
                }
                $saved = match ($data['kind']) {
                    'order' => $purchases->order($actor, $supplier, $data['warehouse'], $data['unit'], $data['quantity'],
                        $data['amount'], $currency, $data['reference'], $data['key']),
                    'receipt' => $purchases->receive($actor, $data['parent'], $data['quantity'], $data['damaged'],
                        $data['expiry'] ?? null, $data['amount'], $data['reference'], $data['key']),
                    'credit' => $purchases->credit($actor, $data['parent'], $data['quantity'], $data['amount'], $data['reference'], $data['key']),
                };
                return redirect()->route('distribution.purchase', compact('supplier', 'currency'))
                    ->with('success', 'Recorded '.$saved->reference);
            }

            $warehouses = DB::table('distribution_warehouses')->where('company_id', $company)->orderBy('name')->get();
            $units = DB::table('distribution_item_units as u')->join('distribution_items as i', 'i.id', '=', 'u.item_id')
                ->where('u.company_id', $company)->where('i.company_id', $company)->orderBy('i.name')
                ->get(['u.id', 'u.code', 'u.base_units_per_unit', 'i.sku', 'i.name']);
            $history = $documents->orderByDesc('id')->paginate(20)->withQueryString();
            return response()->view('inventory.distribution-purchase',
                compact('vendor', 'balance', 'currency', 'warehouses', 'units', 'history'))->header('Cache-Control', 'private, no-store');
        }, 3);
    }
}
