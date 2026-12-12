<?php

namespace App\Http\Middleware;

use App\Models\Company;
use App\Services\TaxNestConnect\CustomDomainEnrollment;
use App\Services\TaxNestConnect\ReceiptBrand;
use Closure;
use Illuminate\Http\Request;

/** Local collection workspaces never inherit retail controls through a shared URL. */
class SchoolWorkspace
{
    public function handle(Request $request, Closure $next)
    {
        $companyId = app()->bound('currentCompanyId') ? app('currentCompanyId') : auth('fbrpos')->user()?->company_id;
        $company = $companyId ? Company::find($companyId) : null;
        if (!$company?->isLocalCollectionPilot()) {
            return $next($request);
        }
        $school = $company->isSchoolFeePilot();
        $root = $school ? '/fbr-pos/school-fees' : '/fbr-pos/hospital';
        $message = $school ? 'school_workspace.workspace_only' : 'hospital_workspace.workspace_only';
        $path = trim($request->path(), '/');
        $suffix = substr($path, strlen('fbr-pos/'));
        if (in_array($suffix, ['customize', 'business-profile', 'receipt-settings', 'printer-settings', 'branches'], true)) {
            if (!$request->isMethod('get')) {
                abort(422, __($message));
            }
            return redirect()->away($root.'/settings')->header('Cache-Control', 'private, no-store');
        }
        $allowed = ($path === ltrim($root, '/') || str_starts_with($path, ltrim($root, '/').'/'))
            || ($school && in_array($suffix, ['school-fees/reports.csv', 'school-fees/reports.pdf'], true))
            || in_array($suffix, ['settings', 'settings/identities', 'test-connection', 'integration/decision', 'api/toggle-fbr-reporting', 'desktop/agent-pairing', 'dashboard', 'transactions', 'day-close', 'set-language', 'set-dark-mode', 'billing', 'billing/checkout', 'payment-proof', 'my-profile', 'suggestions', 'tutorials', 'team', 'logout', 'agent', 'agent/download', 'agent/generate', 'agent/regenerate'], true)
            || (\App\Services\TaxNestConnect\BankTransferClaim::enabled()
                && config('taxnest-connect-billing.activation_enabled') === true
                && $request->routeIs('fbrpos.connect.purchase.index', 'fbrpos.connect.purchase.show', 'fbrpos.connect.purchase.proof'))
            // This read-only route enforces its own feature, role and document checks and returns a private 404 when off.
            || $request->routeIs('fbrpos.connect.purchase.document')
            // The owner controllers enforce entitlement and branch scope before serving private Connect settings.
            || ($request->routeIs('connect.receipt-brand.fbrpos.owner', 'connect.receipt-brand.fbrpos.stage')
                && ReceiptBrand::workspaceEnvironment() !== null)
            || ($request->routeIs('fbrpos.connect.domains.index', 'fbrpos.connect.domains.issue',
                'fbrpos.connect.domains.rotate', 'fbrpos.connect.domains.revoke') && CustomDomainEnrollment::available())
            || $request->routeIs('fbrpos.reconcile', 'fbrpos.reconcile.store')
            || $request->is('fbr-pos/team/*', 'fbr-pos/billing/documents/*')
            // Read-only freshness probes remain available; integration decisions may rewrite legacy invoices.
            || in_array($suffix, ['api/boot-check', 'api/boot-diagnostics'], true);
        if (!$allowed) {
            if ($request->isMethod('get')) {
                return redirect()->away($root)->header('Cache-Control', 'private, no-store');
            }
            abort(422, __($message));
        }
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }
}
