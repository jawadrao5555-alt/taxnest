<?php

namespace App\Http\Controllers\SaasAdmin;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\AdminAuditLog;
use App\Models\CompanyUsageStat;
use App\Models\Invoice;
use App\Models\PosTransaction;
use App\Models\FbrPosTransaction;
use App\Models\User;
use App\Models\Subscription;
use App\Models\PricingPlan;
use App\Models\Franchise;
use App\Models\WebsiteClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use App\Services\CredentialLedgerService;
use App\Services\CompanyProductId;
use App\Services\LocalViewerService;
use App\Services\ViewablePasswordService;
use App\Models\Notification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class AdminCompanyController extends Controller
{
    public function create()
    {
        \App\Models\AdminUser::requireCompanyLifecycleAdministrator();
        $franchises = Franchise::where('status', 'active')->get();
        $agents = $this->activeAgents();
        return view('saas-admin.companies.create', compact('franchises', 'agents'));
    }

    /** Active agents for the "Introduced by Agent" dropdown (super-admin only UI). */
    private function activeAgents()
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('agents')) {
            return collect();
        }
        return \App\Models\Agent::where('status', 'active')->orderBy('name')->get();
    }

    public function store(Request $request)
    {
        $currentAdmin = \App\Models\AdminUser::requireBillingAdministrator();
        // Which POS panel (if any) this company is being created on. The
        // business type is a POS-only question: Digital Invoice and healthcare
        // companies are created exactly as they always were.
        $posPanel = match ($request->input('product_type')) {
            'fbrpos' => 'fbr',
            'pos'    => 'pra',
            default  => null,
        };

        $request->validate([
            'name' => 'required|string|max:255',
            'owner_name' => 'required|string|max:255',
            'product_type' => 'required|' . \App\Support\ProductCatalog::validationRule(),
            'email' => 'required|email|max:255',
            'ntn' => 'nullable|string|max:50',
            // Shared CNIC truth (Task 580): 13 digits, dash-tolerant, GLOBAL
            // uniqueness — admin screens must not bypass the owner-facing rules.
            'cnic' => \App\Services\LoginIdentifierResolver::cnicRules(null, $request->input('product_type')),
            'phone' => 'nullable|string|max:20',
            'mobile' => 'nullable|string|max:20',
            'address' => 'nullable|string|max:500',
            'city' => 'nullable|string|max:100',
            'province' => 'nullable|string|max:100',
            'business_activity' => 'nullable|string|max:255',
            'website' => 'nullable|string|max:255',
            // Business type — POS products only, and only the types that panel
            // is allowed to use (the same list the signup screens offer, plus
            // the 'general' catch-all). Nothing picked = general.
            'pos_type' => $posPanel
                ? 'nullable|string|in:' . implode(',', \App\Services\PosFeatureService::choosableCategories($posPanel))
                : 'nullable|string|max:50',
            'status' => 'required|in:approved,pending',
            'franchise_id' => 'nullable|exists:franchises,id',
            'agent_id' => 'nullable|exists:agents,id',
            'admin_email' => ['required', 'email', \App\Support\IdentityScope::uniqueEmail($request->input('product_type'))],
            'admin_password' => ['required', 'string', \Illuminate\Validation\Rules\Password::defaults()],
            'admin_name' => 'required|string|max:255',
        ], \App\Services\LoginIdentifierResolver::cnicMessages());

        // Canonical product type BEFORE anything reads it: a form still open in
        // another tab may post the old healthcare spelling, and a company that
        // stored it would look like an unknown product to the money paths.
        $request->merge([
            'product_type' => \App\Support\ProductCatalog::normalize($request->input('product_type'))
                ?? $request->input('product_type'),
        ]);

        // Store plain digits — the login lookup digit-compares, and plain
        // storage keeps every panel's CNIC matching trivially exact.
        $normalizedCnic = \App\Services\LoginIdentifierResolver::normalizeCnic($request->cnic);

        $companyData = [
            'name' => $request->name,
            'owner_name' => $request->owner_name,
            'product_type' => $request->product_type,
            'email' => $request->email,
            'ntn' => $request->ntn,
            'cnic' => $normalizedCnic,
            'phone' => $request->phone,
            'mobile' => $request->mobile,
            'address' => $request->address,
            'city' => $request->city,
            'province' => $request->province,
            'business_activity' => $request->business_activity,
            'website' => $request->website,
            'status' => $request->status,
            'franchise_id' => $request->franchise_id,
            'company_status' => $request->status === 'pending' ? 'pending' : 'active',
            'standard_tax_rate' => $request->product_type === 'di' ? 18.00 : 16.00,
            'fbr_pos_enabled' => $request->product_type === 'fbrpos',
            'fbr_pos_environment' => $request->product_type === 'fbrpos' ? 'sandbox' : null,
            'fbr_reporting_enabled' => $request->product_type === 'fbrpos',
        ];

        if ($request->product_type === 'pos') {
            $companyData['pra_reporting_enabled'] = false;
            $companyData['pra_environment'] = 'sandbox';
        }

        // A POS company created here must open exactly like one that signed
        // itself up (Task 1562): the business type staff picked is stored WITH
        // that trade's module map and the master switches derived from it, so
        // the owner never lands on an empty POS. It goes through the one shared
        // registration-preset helper the signup screens use, so the admin path
        // can never drift from them. Nothing picked = the 'general' catch-all,
        // which stores a bare preset rather than nothing at all (a shop with no
        // stored type silently reads as a restaurant). Every column the helper
        // writes is hasColumn-guarded there, so a partly-migrated deployment
        // still creates companies instead of 500ing.
        if ($posPanel !== null) {
            $posType = $request->filled('pos_type') ? $request->input('pos_type') : 'general';
            if (\Illuminate\Support\Facades\Schema::hasColumn('companies', 'pos_type')) {
                $companyData['pos_type'] = $posType;
            }
            $companyData += \App\Services\PosFeatureService::registrationAttributes($posType);
            if ($request->product_type === 'fbrpos' && in_array($posType, ['education', 'clinic', 'hospital'], true)) {
                $companyData['fbr_reporting_enabled'] = false;
            }
        }

        // Nest ERPS (Task 1568): the company is stamped with the vertical it
        // runs, and that vertical's own preset is applied — a healthcare
        // organisation starts as a clinic with that org type's default modules,
        // so the owner signs in to a working panel rather than an empty one.
        // Schema guards keep an un-migrated column from breaking creation.
        if (\App\Support\NestErps::isProductType($request->product_type)) {
            $vertical = \App\Support\NestErps::normalizeVertical($request->input('erps_vertical'));
            if (\Illuminate\Support\Facades\Schema::hasColumn('companies', \App\Support\NestErps::VERTICAL_COLUMN)) {
                $companyData[\App\Support\NestErps::VERTICAL_COLUMN] = $vertical;
            }
            if ($vertical === \App\Support\NestErps::HEALTH) {
                if (\Illuminate\Support\Facades\Schema::hasColumn('companies', 'health_org_type')) {
                    $companyData['health_org_type'] = 'clinic';
                }
                if (\Illuminate\Support\Facades\Schema::hasColumn('companies', 'health_modules')) {
                    $companyData['health_modules'] = \App\Services\HealthModuleService::ORG_TYPE_DEFAULTS['clinic'];
                }
            }
        }

        // Only super admin sees/sets the agent dropdown (Agents section is
        // super-admin-only); key added conditionally so older schemas without
        // the column never receive it.
        if ($currentAdmin->isSuperAdmin()
            && $request->filled('agent_id')
            && \Illuminate\Support\Facades\Schema::hasColumn('companies', 'agent_id')) {
            $companyData['agent_id'] = $request->agent_id;
        }

        $company = Company::create($companyData);

        User::create([
            'name' => $request->admin_name,
            'email' => $request->admin_email,
            'password' => Hash::make($request->admin_password),
            'company_id' => $company->id,
            'role' => 'company_admin',
            'is_active' => true,
            'pos_role' => in_array($request->product_type, ['pos', 'fbrpos']) ? 'pos_admin' : null,
        ]);

        // Every company must start with a subscription row — admin-created ones
        // get the standard 14-day trial (admin can assign a real plan after).
        \App\Services\TrialSubscriptionService::ensureTrial($company->id, $request->product_type, 14);

        // Record credentials in the anti-reuse ledger (admin creation is never blocked).
        CredentialLedgerService::record([
            'email' => $request->admin_email,
            'phone' => $request->phone ?: $request->mobile,
            'ntn' => $request->ntn,
            'cnic' => $normalizedCnic,
        ], $company->id, $request->product_type);

        AdminAuditLog::log(auth('admin')->id(), 'Company created', 'Company', $company->id, [
            'name' => $company->name,
            'type' => $request->product_type,
            'admin_email' => $request->admin_email,
            'agent_id' => $company->agent_id,
            'attribution_source' => $company->agent_id ? 'super_admin_company_creation' : 'direct_customer',
        ]);

        return redirect()->route('saas.admin.companies.show', $company->id)->with('success', "Company '{$company->name}' created successfully with admin account.");
    }

    public function edit($id)
    {
        \App\Models\AdminUser::requireCompanyLifecycleAdministrator();
        $company = Company::findOrFail($id);
        $franchises = Franchise::where('status', 'active')->get();
        $companyAdmin = User::where('company_id', $id)->where('role', 'company_admin')->first();
        $agents = $this->activeAgents();
        return view('saas-admin.companies.edit', compact('company', 'franchises', 'companyAdmin', 'agents'));
    }

    public function update(Request $request, $id)
    {
        \App\Models\AdminUser::requireCompanyLifecycleAdministrator();
        $company = Company::findOrFail($id);
        $request->validate([
            'name' => 'required|string|max:255',
            'owner_name' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'ntn' => 'nullable|string|max:50',
            // Shared CNIC truth (Task 580); own row exempt from the dupe check.
            'cnic' => \App\Services\LoginIdentifierResolver::cnicRules($company->id, $company->product_type),
            'phone' => 'nullable|string|max:20',
            'mobile' => 'nullable|string|max:20',
            'address' => 'nullable|string|max:500',
            'city' => 'nullable|string|max:100',
            'province' => 'nullable|string|max:100',
            'business_activity' => 'nullable|string|max:255',
            'website' => 'nullable|string|max:255',
            'franchise_id' => 'nullable|exists:franchises,id',
            'standard_tax_rate' => 'nullable|numeric|min:0|max:100',
            'invoice_number_prefix' => 'nullable|string|max:20',
            'fbr_environment' => 'nullable|in:sandbox,production',
            'fbr_registration_no' => 'nullable|string|max:100',
            'fbr_business_name' => 'nullable|string|max:255',
            'pra_environment' => 'nullable|string|max:50',
            'pra_pos_id' => 'nullable|string|max:100',
            'fbr_pos_enabled' => 'nullable|boolean',
            'fbr_pos_environment' => 'nullable|in:sandbox,production',
            'fbr_pos_id' => 'nullable|string|max:100',
            'admin_password' => ['nullable', 'string', 'max:100', \Illuminate\Validation\Rules\Password::defaults()],
            'admin_email' => 'nullable|email|max:255',
        ], \App\Services\LoginIdentifierResolver::cnicMessages());

        if ($request->filled('admin_password') || $request->filled('admin_email')) {
            $companyAdmin = User::where('company_id', $id)->where('role', 'company_admin')->first();
            if ($companyAdmin) {
                if ($request->filled('admin_password')) {
                    $companyAdmin->password = Hash::make($request->admin_password);
                    // Rotate remember token so old "remember me" cookies die too.
                    $companyAdmin->setRememberToken(Str::random(60));
                }
                if ($request->filled('admin_email')) {
                    $emailTaken = User::where('email', $request->admin_email)
                        ->where('id', '!=', $companyAdmin->id)->exists();
                    if ($emailTaken) {
                        return back()->withErrors(['admin_email' => 'This email is already used by another user.'])->withInput();
                    }
                    $companyAdmin->email = $request->admin_email;
                }
                $companyAdmin->save();
                AdminAuditLog::log(auth('admin')->id(), 'Company admin credentials updated', 'User', $companyAdmin->id, ['company' => $company->name]);
            }
        }

        $fields = [
            'name', 'owner_name', 'email', 'ntn', 'cnic', 'phone', 'mobile',
            'address', 'city', 'province', 'business_activity', 'website',
            'franchise_id', 'standard_tax_rate', 'invoice_number_prefix',
        ];

        if ($company->product_type === 'di') {
            $fields = array_merge($fields, ['fbr_environment', 'fbr_registration_no', 'fbr_business_name', 'fbr_pos_enabled', 'fbr_pos_environment', 'fbr_pos_id']);
        } elseif (\App\Support\NestErps::isProductType($company->product_type)) {
            // Nest ERPS files with no regulator, so it takes NEITHER field set.
            // Left on the `else` below it was offered PRA credentials it can
            // never use — and could have them written onto its row.
            $fields = array_merge($fields, [\App\Support\NestErps::VERTICAL_COLUMN]);
        } else {
            $fields = array_merge($fields, ['pra_environment', 'pra_pos_id']);
        }

        $data = $request->only($fields);
        if (array_key_exists('cnic', $data)) {
            // Always store plain digits (empty clears to NULL).
            $data['cnic'] = \App\Services\LoginIdentifierResolver::normalizeCnic($data['cnic']);
        }

        if (! array_key_exists('franchise_id', $data)) {
            $company->update($data);
        } else {
            DB::transaction(function () use ($company, $data): void {
                $current = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
                $priorPartner = $current->franchise_id;
                $current->update($data);
                if ((string) $priorPartner === (string) $current->franchise_id) {
                    return;
                }

                // Moving a customer (including removing or restoring an assignment)
                // never transfers the owner's earlier branch consent to that assignment.
                if (\Illuminate\Support\Facades\Schema::hasTable('connect_partner_branch_grants')) {
                    $count = DB::table('connect_partner_branch_grants')->where('company_id', $current->id)
                        ->whereNull('revoked_at')->update(['revoked_at' => now()]);
                    if ($count) {
                        AdminAuditLog::log(auth('admin')->id(), 'Connect partner consent revoked on reassignment',
                            'Company', $current->id, ['revoked_grants' => $count]);
                    }
                }
                if ($current->status === 'pending' && \Illuminate\Support\Facades\Schema::hasTable('franchise_company_approvals')) {
                    DB::table('franchise_company_approvals')->where('company_id', $current->id)->delete();
                }
            }, 3);
            $company->refresh();
        }

        AdminAuditLog::log(auth('admin')->id(), 'Company profile updated', 'Company', $id, ['name' => $company->name]);
        return redirect()->route('saas.admin.companies.show', $id)->with('success', "Company '{$company->name}' updated successfully.");
    }

    public function index(Request $request)
    {
        // Lazily lock any company whose date-based grant has expired (cron-safe).
        \App\Services\SubscriptionAccessService::reconcileExpiredGrants();

        $query = Company::query()->with(['franchise', 'activeSubscription' => fn ($q) => $q->orderByDesc('id'), 'requestedPlan']);

        if ($request->filled('product_type')) {
            // storedTypesFor(): a Nest ERPS filter must also match any row still
            // carrying the spelling the line had before the umbrella existed.
            $query->whereIn('product_type', \App\Support\NestErps::storedTypesFor($request->product_type));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        $search = $request->query('search');
        if (is_string($search) && trim($search) !== '') {
            $search = trim($search);
            $like = \App\Helpers\DbCompat::like();
            $query->where(function ($q) use ($search, $like) {
                $q->where('name', $like, "%{$search}%")
                  ->orWhere('ntn', $like, "%{$search}%")
                  ->orWhere('owner_name', $like, "%{$search}%")
                  ->orWhere(fn ($companies) => CompanyProductId::matching($companies, $search));
            });
        }

        \App\Services\CompanyLifecycleFilter::apply($query, $request->query('lifecycle'));
        $companies = $query->orderBy('created_at', 'desc')->orderByDesc('id')->paginate(20)->appends($request->all());
        $deletionRequests = [];
        if (\Illuminate\Support\Facades\Schema::hasTable('company_deletion_requests')) {
            $deletionRequests = DB::table('company_deletion_requests')
                ->whereIn('company_id', $companies->pluck('id'))
                ->whereNotNull('active_key')->orderByDesc('id')->get()->keyBy('company_id')->all();
        }

        // Agent Health (Task 629): shops that RELY on the Desktop Agent for silent
        // printing but whose agent has been offline for hours — cashiers there are
        // silently degraded to Chrome print popups (Frost & Brew incident, Aug 2026).
        // silent_print_enabled lives inside the pos_printer_settings JSON, so the
        // SQL narrows to agent-enabled active shops and PHP applies the JSON gate.
        $offlineAgents = Company::query()
            ->where('agent_enabled', true)
            ->whereIn('status', ['approved', 'active'])
            ->where(function ($q) {
                $q->whereNull('agent_last_seen')
                  ->orWhere('agent_last_seen', '<', now()->subHours(2));
            })
            ->orderBy('agent_last_seen')
            ->get(['id', 'name', 'product_type', 'agent_enabled', 'agent_last_seen', 'agent_version', 'pos_printer_settings'])
            ->filter(fn ($c) => $c->agentLongOffline())
            ->values();

        // Task 1066: latest agent version for the outdated-agent badge in the list.
        // One cached call (600s) — never per-row.
        $releaseInfo = \App\Http\Controllers\AgentManagementController::latestReleaseInfo();
        $latestAgentVersion = null;
        if (!empty($releaseInfo['tag']) && preg_match('/^v?(\d{1,2})\.(\d+)\.(\d+)$/', $releaseInfo['tag'], $m)) {
            $latestAgentVersion = "{$m[1]}.{$m[2]}.{$m[3]}";
        }

        return view('saas-admin.companies.index', compact('companies', 'offlineAgents', 'latestAgentVersion', 'deletionRequests'));
    }

    public function show($id)
    {
        $currentAdmin = auth('admin')->user()?->fresh();
        $canManageCompanyLifecycle = (bool) $currentAdmin?->canManageCompanyLifecycle();
        $canManageBilling = (bool) $currentAdmin?->canManageBilling();
        $isSuperAdmin = (bool) $currentAdmin?->isSuperAdmin();
        $company = Company::withTrashed()->with(['franchise', 'activeSubscription', 'requestedPlan'])->findOrFail($id);
        $usageStats = CompanyUsageStat::refreshForCompany($id);
        $accountOverview = \App\Services\CompanyAccountOverview::for($company);
        $company->setRelation('activeSubscription', $accountOverview['current']);
        $companyDeletionRequest = app(\App\Services\CompanyDeletionLifecycle::class)->active((int) $company->id);

        $extraStats = [];
        if ($company->product_type === 'di') {
            $extraStats['total_invoices'] = Invoice::where('company_id', $id)->count();
            // Invoice lifecycle lives in `status` (draft/locked/...); `fbr_status`
            // only holds submission state (NULL/production/submitted/failed) and
            // NEVER 'locked' — filtering on it silently yields zero.
            $extraStats['locked_invoices'] = Invoice::where('company_id', $id)->where('status', 'locked')->count();
            $extraStats['total_revenue'] = Invoice::where('company_id', $id)->where('status', 'locked')->sum('total_amount');
            $extraStats['draft_invoices'] = Invoice::where('company_id', $id)->where('status', 'draft')->count();
        } elseif (\App\Support\NestErps::isProductType($company->product_type)) {
            // Nest ERPS (Task 1568) — its verticals write no invoices and no
            // POS transactions, so BOTH branches below would show a hard zero
            // and read as a dead account. Its own billable-document count comes
            // from the vertical's registry entry, the same number billing uses.
            $extraStats['erps'] = true;
            $extraStats['erps_vertical_label'] = \App\Support\NestErps::verticalLabel(
                \App\Support\NestErps::verticalOf($company)
            );
            $extraStats['billable_documents'] = \App\Support\NestErps::billableCount($company);
            $extraStats['billable_this_month'] = \App\Support\NestErps::billableCount($company, now()->startOfMonth());
        } elseif ($company->product_type === 'fbrpos') {
            // FBR POS sales live in fbr_pos_transactions — NOT pos_transactions.
            // Querying the PRA table here always returned zero for FBR companies.
            $base = FbrPosTransaction::where('company_id', $id)->where('status', 'completed');
            $extraStats['total_transactions'] = (clone $base)->count();
            $extraStats['total_revenue'] = (clone $base)->sum('total_amount');
            $extraStats['today_transactions'] = (clone $base)->whereDate('created_at', today())->count();
            $extraStats['today_revenue'] = (clone $base)->whereDate('created_at', today())->sum('total_amount');
            $extraStats['month_revenue'] = (clone $base)->whereBetween('created_at', [now()->startOfMonth(), now()])->sum('total_amount');
            $extraStats['last_sale_at'] = (clone $base)->max('created_at');
        } else {
            $base = PosTransaction::where('company_id', $id)->where('status', 'completed');
            $extraStats['total_transactions'] = (clone $base)->count();
            $extraStats['total_revenue'] = (clone $base)->sum('total_amount');
            $extraStats['today_transactions'] = (clone $base)->whereDate('created_at', today())->count();
            $extraStats['today_revenue'] = (clone $base)->whereDate('created_at', today())->sum('total_amount');
            $extraStats['month_revenue'] = (clone $base)->whereBetween('created_at', [now()->startOfMonth(), now()])->sum('total_amount');
            $extraStats['last_sale_at'] = (clone $base)->max('created_at');
        }

        $extraStats['total_users'] = User::where('company_id', $id)->count();
        $extraStats['active_subscription'] = $accountOverview['current'];

        // Archive Viewer accounts (only meaningful for POS companies).
        $archiveViewers = User::where('company_id', $id)
            ->where('pos_role', 'archive_viewer')
            ->orderBy('id', 'desc')
            ->get();

        // Local Bills Viewer accounts (only meaningful for POS companies).
        $localViewers = User::where('company_id', $id)
            ->where('pos_role', 'local_viewer')
            ->orderBy('id', 'desc')
            ->get();

        // Business group (5 Sep 2026): the other product lines this same
        // customer runs. Admin-side insight only — never shown to the shop.
        $groupMember = \App\Services\CompanyGroupService::enabled()
            ? \App\Models\CompanyGroupMember::with('group')->where('company_id', $id)->first()
            : null;
        $groupSiblings = $groupMember
            ? \App\Models\CompanyGroupMember::with('company')
                ->where('company_group_id', $groupMember->company_group_id)
                ->where('company_id', '!=', $id)
                ->get()
            : collect();

        // Main login account for the "Login Credentials" card (password reset).
        $companyAdmin = $this->findCompanyAdmin($id);

        // Team & Last Logins card: every login (DI/POS/FBR POS guards) stamps
        // users.last_login_at via the Login event listener in AppServiceProvider.
        $teamUsers = User::where('company_id', $id)
            ->orderByRaw('last_login_at IS NULL, last_login_at DESC')
            ->get(['id', 'name', 'email', 'role', 'pos_role', 'last_login_at', 'last_login_ip']);

        // Exempt-internal PRA bills: historical bills stamped 'exempt_internal'
        // that were never submitted to PRA (pre-Task-760). Super-admin can re-queue
        // them from the UI instead of needing SSH/artisan access.
        $exemptInternalBills = collect();
        if ($company->product_type === 'pos' && $currentAdmin?->isSuperAdmin()) {
            $exemptInternalBills = PosTransaction::where('company_id', $id)
                ->where('pra_status', 'exempt_internal')
                ->whereNull('pra_invoice_number')
                ->orderBy('id')
                ->get(['id', 'invoice_number', 'total_amount', 'created_at', 'pra_status']);
        }

        // Packages the temporary-access grant may be given ON: this company's
        // own product only, and never a retired package.
        $grantPlans = PricingPlan::whereIn('product_type', \App\Support\NestErps::storedTypesFor($company->product_type))
            ->where(function ($q) { $q->where('is_trial', false)->orWhereNull('is_trial'); })
            ->orderBy('price')
            ->get()
            ->filter(fn ($p) => !\App\Services\PlanSellabilityService::isRetired($p))
            ->values();

        $canReviewWebsiteClient = $currentAdmin?->canManageRelease()
            && WebsiteClient::companySources()->whereKey($company->id)->exists();

        return view('saas-admin.companies.show', compact('company', 'usageStats', 'extraStats', 'archiveViewers', 'localViewers', 'companyAdmin', 'teamUsers', 'exemptInternalBills', 'grantPlans', 'groupMember', 'groupSiblings', 'accountOverview', 'companyDeletionRequest', 'canManageCompanyLifecycle', 'canManageBilling', 'isSuperAdmin', 'canReviewWebsiteClient'));
    }

    /**
     * Locate the company's main login account: the company_admin user,
     * falling back to a pos_admin (some legacy POS registrations).
     */
    private function findCompanyAdmin($companyId): ?User
    {
        return User::where('company_id', $companyId)->where('role', 'company_admin')->orderBy('id')->first()
            ?? User::where('company_id', $companyId)->where('pos_role', 'pos_admin')->orderBy('id')->first();
    }

    /**
     * Reset the company's main login password from the company details page.
     * Passwords are one-way hashed and can never be displayed — only replaced.
     * Super-admin action; audit-logged.
     */
    public function resetAdminPassword(Request $request, $id)
    {
        $this->assertSuperAdmin();

        $company = Company::withTrashed()->findOrFail($id);

        $request->validate([
            'new_password' => ['required', 'string', 'max:100', \Illuminate\Validation\Rules\Password::defaults()],
        ]);

        $companyAdmin = $this->findCompanyAdmin($id);
        if (!$companyAdmin) {
            return back()->with('error', 'No admin login account found for this company.');
        }

        $companyAdmin->password = Hash::make($request->new_password);
        // Rotate the remember token so any "remember me" cookies issued with
        // the OLD password stop working — otherwise the previous holder stays
        // logged in indefinitely after a reset.
        $companyAdmin->setRememberToken(Str::random(60));
        $companyAdmin->save();

        AdminAuditLog::log(auth('admin')->id(), 'Company admin password reset', 'User', $companyAdmin->id, [
            'company' => $company->name,
            'email' => $companyAdmin->email,
        ]);

        return back()->with('success', "Password updated for {$companyAdmin->email}. All new logins now require the new password.");
    }

    /**
     * Reveal the (encrypted) FBR IRIS Access Code for VPS/FBRIMS setup.
     * Super-admin only; every reveal is audit-logged.
     */
    public function revealFbrAccessCode($id)
    {
        $this->assertSuperAdmin();
        $company = Company::withTrashed()->findOrFail($id);

        if (empty($company->fbr_access_code)) {
            return response()->json(['error' => 'No access code saved for this company.'], 404);
        }

        try {
            $code = \Illuminate\Support\Facades\Crypt::decryptString($company->fbr_access_code);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Decryption failed — stored value is unreadable (check APP_KEY).'], 500);
        }

        AdminAuditLog::log(auth('admin')->id(), 'FBR Access Code revealed', 'Company', $company->id, [
            'company' => $company->name,
        ]);

        return response()->json(['code' => $code]);
    }

    /**
     * View as Company — start a VIEW-ONLY impersonation session.
     *
     * The admin guard uses a separate provider (admin_users), so logging the
     * company's admin user into that company's panel guard (web/pos/fbrpos) leaves
     * the admin session fully intact. All state-changing requests are then blocked
     * by ReadOnlyImpersonation while the session flag is set.
     */
    public function impersonate(Request $request, $id)
    {
        $this->assertSuperAdmin();

        $company = Company::findOrFail($id);

        // Only active companies can be viewed — CompanyIsolation force-logs-out any
        // non-active company_status, which would instantly bounce the session.
        if (($company->company_status ?? null) !== 'active') {
            return back()->with('error', 'Only active companies can be viewed. Approve/activate this company first.');
        }

        // Map product type → panel guard + dashboard.
        // Nest ERPS (Task 1568) — each vertical has its own guard, taken from
        // the registry, so a future vertical needs no edit here. Same
        // coexistence rule as the POS panels: the admin guard survives, and
        // Exit is the only way out.
        $erpsVertical = \App\Support\NestErps::isProductType($company->product_type)
            ? \App\Support\NestErps::verticalOf($company)
            : null;

        $guard = match (true) {
            $company->product_type === 'pos' => 'pos',
            $company->product_type === 'fbrpos' => 'fbrpos',
            $erpsVertical !== null => \App\Support\NestErps::guardFor($erpsVertical),
            default => 'web',
        };

        if ($guard === 'fbrpos' && !$company->fbr_pos_enabled) {
            return back()->with('error', 'FBR POS is not enabled for this company — cannot view its FBR POS panel.');
        }

        // Find the company's admin user for this panel (must be active or the panel
        // middleware will immediately log it out).
        $user = User::where('company_id', $company->id)
            ->where('role', 'company_admin')
            ->where('is_active', true)
            ->orderBy('id')
            ->first();

        if (!$user && $guard === 'pos') {
            $user = User::where('company_id', $company->id)
                ->where('pos_role', 'pos_admin')
                ->where('is_active', true)
                ->orderBy('id')
                ->first();
        }

        if (!$user) {
            return back()->with('error', 'No active admin user found for this company — cannot start view-only session.');
        }

        // If a previous view-only session is still open, close its guard first so we
        // never leave a stale panel login behind when switching companies/guards.
        $existing = $request->session()->get('impersonation');
        if (is_array($existing) && !empty($existing['guard']) && auth($existing['guard'])->check()) {
            auth($existing['guard'])->logout();
        }

        // Log the company user into the panel guard (admin guard survives untouched).
        auth($guard)->login($user);

        // Anti-fixation: rotate the session id, preserving all session data (both the
        // admin login and the freshly-added panel login migrate to the new id).
        $request->session()->regenerate();

        // Access mode: 'full' lets the admin make REAL changes as the company;
        // anything else (missing / tampered) falls back to safe read-only 'view'.
        $mode = $request->input('mode') === 'full' ? 'full' : 'view';
        $readonly = $mode !== 'full';

        $request->session()->put('impersonation', [
            'admin_id' => auth('admin')->id(),
            'company_id' => $company->id,
            'company_name' => $company->name,
            'guard' => $guard,
            'mode' => $mode,
            'readonly' => $readonly,
        ]);

        AdminAuditLog::log(
            auth('admin')->id(),
            $readonly ? 'Started view-as (read-only)' : 'Started manage-as (FULL ACCESS)',
            'Company',
            $company->id,
            [
                'company' => $company->name,
                'guard' => $guard,
                'mode' => $mode,
            ]
        );

        // NestPOS Hotel / Guest House: Manage/View as Company must open the
        // Front Desk shell (or housekeeping board), never generic POS home —
        // even when the company already saved restaurant_mode ON.
        $dashboard = match (true) {
            $guard === 'pos' => \App\Services\HotelShell::postLoginPath($user),
            $guard === 'fbrpos' => '/fbr-pos/dashboard',
            $erpsVertical !== null => \App\Support\NestErps::dashboardPath($erpsVertical),
            default => '/dashboard',
        };

        return redirect($dashboard);
    }

    /**
     * Stop view-as — log out ONLY the panel guard and clear the flag.
     * NEVER session()->invalidate() here — that would destroy the admin session too.
     */
    public function stopImpersonation(Request $request)
    {
        $imp = $request->session()->get('impersonation');

        if (is_array($imp)) {
            $guard = $imp['guard'] ?? 'web';
            if (auth($guard)->check()) {
                auth($guard)->logout();
            }
            AdminAuditLog::log(auth('admin')->id(), 'Stopped view-as', 'Company', $imp['company_id'] ?? null, [
                'company' => $imp['company_name'] ?? null,
            ]);
        }

        $request->session()->forget('impersonation');

        $companyId = $imp['company_id'] ?? null;

        return redirect($companyId ? route('saas.admin.companies.show', $companyId) : route('saas.admin.companies'))
            ->with('success', 'Impersonation session ended.');
    }

    /**
     * Downgrade an active FULL-ACCESS impersonation to safe view-only WITHOUT
     * leaving the company panel. This only ever tightens access (never upgrades),
     * so it is always safe to expose from the in-panel banner.
     */
    public function lockImpersonation(Request $request)
    {
        $imp = $request->session()->get('impersonation');

        if (is_array($imp)) {
            $imp['mode'] = 'view';
            $imp['readonly'] = true;
            $request->session()->put('impersonation', $imp);

            AdminAuditLog::log(
                $imp['admin_id'] ?? auth('admin')->id(),
                'Locked view-as to read-only',
                'Company',
                $imp['company_id'] ?? null,
                ['company' => $imp['company_name'] ?? null]
            );
        }

        return redirect()->back()->with('success', 'Switched to view-only mode.');
    }

    /**
     * Archive Viewer Account — Super-admin creates a dedicated read-only login for the
     * company's "Local Bills Archive". This account uses the SAME /pos/login URL (auto-detected
     * by pos_role) and is invisible to POS admin/cashier (Team page filters it out).
     */
    /** Super-admin gate — shared by every archive-viewer admin action. */
    private function assertSuperAdmin(): void
    {
        \App\Models\AdminUser::requireSuperAdministrator();
    }

    public function storeArchiveViewer(Request $request, $id)
    {
        $this->assertSuperAdmin();
        $company = Company::findOrFail($id);
        if ($company->product_type !== 'pos') {
            return back()->with('error', 'Archive Viewer only available for POS companies.');
        }

        $request->validate([
            'name' => 'required|string|max:100',
            'email' => ['required', 'email', \App\Support\IdentityScope::uniqueEmail($company->product_type)],
            'password' => 'required|string|min:8',
        ]);

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => bcrypt($request->password),
            'company_id' => $company->id,
            'role' => 'employee',
            'pos_role' => 'archive_viewer',
            'is_active' => true,
        ]);

        AdminAuditLog::log(auth('admin')->id(), 'Archive Viewer created', 'User', $user->id, [
            'company_id' => $company->id,
            'company_name' => $company->name,
            'email' => $user->email,
        ]);

        return back()->with('success', "Archive Viewer account created for {$company->name}. They can now log in at /pos/login.");
    }

    public function updateArchiveViewer(Request $request, $id, $userId)
    {
        $this->assertSuperAdmin();
        $company = Company::findOrFail($id);
        $user = User::where('company_id', $company->id)
            ->where('pos_role', 'archive_viewer')
            ->findOrFail($userId);

        $request->validate([
            'name' => 'required|string|max:100',
            'email' => ['required', 'email', \App\Support\IdentityScope::uniqueEmail($company->product_type, $user->id)],
            'password' => 'nullable|string|min:8',
        ]);

        $update = [
            'name' => $request->name,
            'email' => $request->email,
        ];
        if ($request->filled('password')) {
            $update['password'] = bcrypt($request->password);
            // A credential reset is also a revocation event. Rotate the
            // browser-session generation in the same write so an already
            // signed-in archive device cannot keep its old-password session.
            if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'session_generation')) {
                $update['session_generation'] = (string) \Illuminate\Support\Str::uuid();
            }
        }
        // Internal validated field set. forceFill is required for the hidden,
        // non-mass-assignable session_generation revocation marker.
        $user->forceFill($update)->save();

        AdminAuditLog::log(auth('admin')->id(), 'Archive Viewer updated', 'User', $user->id, [
            'company_id' => $company->id,
            'password_changed' => $request->filled('password'),
        ]);

        return back()->with('success', 'Archive Viewer credentials updated.');
    }

    public function toggleArchiveViewer($id, $userId)
    {
        $this->assertSuperAdmin();
        $user = User::where('company_id', $id)
            ->where('pos_role', 'archive_viewer')
            ->findOrFail($userId);
        $user->update(['is_active' => !$user->is_active]);

        AdminAuditLog::log(auth('admin')->id(), $user->is_active ? 'Archive Viewer activated' : 'Archive Viewer deactivated', 'User', $user->id, ['company_id' => $id]);

        return back()->with('success', $user->is_active ? 'Archive Viewer activated.' : 'Archive Viewer deactivated.');
    }

    public function deleteArchiveViewer($id, $userId)
    {
        $this->assertSuperAdmin();
        $user = User::where('company_id', $id)
            ->where('pos_role', 'archive_viewer')
            ->findOrFail($userId);

        AdminAuditLog::log(auth('admin')->id(), 'Archive Viewer deleted', 'User', $user->id, [
            'company_id' => $id,
            'email' => $user->email,
        ]);

        $user->delete();
        return back()->with('success', 'Archive Viewer account removed.');
    }

    /**
     * Local Bills Viewer Account — Super-admin creates a dedicated read-only login for the
     * company's "Local Bills Portal" (the ONLY surface where local/non-PRA bills are visible).
     * Same /pos/login URL (auto-detected by pos_role); invisible to POS admin/cashier.
     */
    public function storeLocalViewer(Request $request, $id)
    {
        $this->assertSuperAdmin();
        $company = Company::findOrFail($id);
        if ($company->product_type !== 'pos') {
            return back()->with('error', 'Local Bills Viewer only available for POS companies.');
        }

        $request->validate([
            'name' => 'required|string|max:100',
            'email' => ['required', 'email', \App\Support\IdentityScope::uniqueEmail($company->product_type)],
            'password' => 'required|string|min:8',
        ]);

        // One shared creation path with the owner's own portal section (Task
        // 665): same row shape, same company-wide cap, and the owner-viewable
        // password copy — the owner re-reads that password on /pos/local-bills,
        // so a SaaS-side write that skipped the copy would leave him with a
        // blank/stale one.
        $user = LocalViewerService::create($company->id, $request->name, $request->email, $request->password);
        if (!$user) {
            return back()->with('error', LocalViewerService::capacityMessage());
        }

        AdminAuditLog::log(auth('admin')->id(), 'Local Bills Viewer created', 'User', $user->id, [
            'company_id' => $company->id,
            'company_name' => $company->name,
            'email' => $user->email,
        ]);

        return back()->with('success', "Local Bills Viewer account created for {$company->name}. They can now log in at /pos/login.");
    }

    public function updateLocalViewer(Request $request, $id, $userId)
    {
        $this->assertSuperAdmin();
        $company = Company::findOrFail($id);
        $user = User::where('company_id', $company->id)
            ->where('pos_role', 'local_viewer')
            ->findOrFail($userId);

        $request->validate([
            'name' => 'required|string|max:100',
            'email' => ['required', 'email', \App\Support\IdentityScope::uniqueEmail($company->product_type, $user->id)],
            'password' => 'nullable|string|min:8',
        ]);

        $update = [
            'name' => $request->name,
            'email' => $request->email,
        ];
        if ($request->filled('password')) {
            $update['password'] = bcrypt($request->password);
            // Keep the owner-viewable copy in step (Task 665) — see storeLocalViewer.
            $update = ViewablePasswordService::apply($update, $request->password);
            // Revoke this viewer's cached browser sessions without touching
            // the owner/admin login or stateless Agent/API credentials.
            if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'session_generation')) {
                $update['session_generation'] = (string) \Illuminate\Support\Str::uuid();
            }
        }
        // Internal validated field set. forceFill is required for the hidden,
        // non-mass-assignable session_generation revocation marker.
        $user->forceFill($update)->save();

        AdminAuditLog::log(auth('admin')->id(), 'Local Bills Viewer updated', 'User', $user->id, [
            'company_id' => $company->id,
            'password_changed' => $request->filled('password'),
        ]);

        return back()->with('success', 'Local Bills Viewer credentials updated.');
    }

    public function toggleLocalViewer($id, $userId)
    {
        $this->assertSuperAdmin();
        $user = User::where('company_id', $id)
            ->where('pos_role', 'local_viewer')
            ->findOrFail($userId);
        $user->update(['is_active' => !$user->is_active]);

        AdminAuditLog::log(auth('admin')->id(), $user->is_active ? 'Local Bills Viewer activated' : 'Local Bills Viewer deactivated', 'User', $user->id, ['company_id' => $id]);

        return back()->with('success', $user->is_active ? 'Local Bills Viewer activated.' : 'Local Bills Viewer deactivated.');
    }

    public function deleteLocalViewer($id, $userId)
    {
        $this->assertSuperAdmin();
        $user = User::where('company_id', $id)
            ->where('pos_role', 'local_viewer')
            ->findOrFail($userId);

        AdminAuditLog::log(auth('admin')->id(), 'Local Bills Viewer deleted', 'User', $user->id, [
            'company_id' => $id,
            'email' => $user->email,
        ]);

        $user->delete();
        return back()->with('success', 'Local Bills Viewer account removed.');
    }

    public function approve($id)
    {
        \App\Models\AdminUser::requireBillingAdministrator();
        $company = Company::findOrFail($id);
        if ($sale = \App\Models\SignupPackageRequest::forCompanyReview($company)) {
            return redirect()->route('saas.admin.package-requests.show', $sale);
        }
        // Flip BOTH status columns: `status` drives the CheckCompanyApproval
        // view-only gate + admin UI badges; `company_status` drives login-time
        // checks (CompanyIsolation) — leaving it 'pending' would strand the company.
        $company->update(['status' => 'approved', 'company_status' => 'active']);

        // Owner rule (Jul 2026): approval activates the package the shop picked
        // before signing up — exactly that plan, charged for the period that
        // product sells (Task 1484: DI on the cycle the visitor picked,
        // PRA POS / FBR POS yearly).
        $assigned = \App\Services\SubscriptionAssignmentService::assignRequestedPlanOnApproval($company);

        AdminAuditLog::log(auth('admin')->id(), 'Company approved', 'Company', $id, [
            'name' => $company->name,
            'assigned_plan' => $assigned?->pricingPlan?->name,
        ]);

        $this->sendActivationNotification($company);

        $msg = "Company '{$company->name}' has been approved.";
        if ($assigned) {
            $cycle = Subscription::getCycleLabel($assigned->billing_cycle ?? 'monthly');
            $msg .= " {$assigned->pricingPlan->name} package activated — {$cycle} billing, Rs "
                . number_format((float) $assigned->final_price)
                . " (until {$assigned->end_date->format('d M Y')}).";
        }
        return back()->with('success', $msg);
    }

    /**
     * Send an in-app notification row and activation email to the company after
     * approval. Mirrors AdminPaymentProofController::notifyCompany — failure here
     * is non-fatal and NEVER blocks the approval action.
     */
    public function sendActivationNotification(Company $company): void
    {
        try {
            // One catalogue, so a product line can never be missing from a
            // hand-written map and email the wrong name / login URL.
            [$productLabel, $panelName, $ctaUrl] = \App\Support\ProductCatalog::cta(
                $company->product_type,
                \App\Support\NestErps::verticalOf($company)
            );

            $title   = 'Account approved — welcome to ' . $productLabel;
            $message = "Your {$productLabel} account has been approved. You can now log in and start using the system.";

            Notification::create([
                'company_id' => $company->id,
                'type'       => 'account_approved',
                'title'      => $title,
                'message'    => $message,
                'read'       => false,
                'metadata'   => ['product_type' => $company->product_type],
            ]);

            $email = $this->companyRecipientEmail($company);
            if ($email) {
                try {
                    Mail::to($email)->send(new \App\Mail\TrialReminderMail(
                        subjectLine: 'Your TaxNest account has been approved',
                        companyName: $company->name ?? 'your company',
                        headline: 'Your account is approved — you\'re all set!',
                        paragraphs: [
                            "We are pleased to inform you that your {$productLabel} account for {$company->name} has been approved.",
                            "You can now log in and start using {$productLabel} right away.",
                            'Thank you for choosing TaxNest.',
                        ],
                        ctaUrl: $ctaUrl,
                        ctaLabel: 'Log In Now',
                        panelName: $panelName,
                    ));

                    \App\Services\MailHealth::recordSuccess();
                } catch (\Throwable $e) {
                    Log::warning('Activation email failed after company approval', [
                        'company_id' => $company->id,
                        'error'      => $e->getMessage(),
                    ]);

                    \App\Services\MailHealth::recordFailure('Activation email on approval', $e);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('sendActivationNotification failed', [
                'company_id' => $company->id ?? null,
                'error'      => $e->getMessage(),
            ]);
        }
    }

    /**
     * Resolve the best recipient email for a company: company_admin user first,
     * then the company email, then any user with an email.
     */
    private function companyRecipientEmail(Company $company): ?string
    {
        $admin = $company->users()->where('role', 'company_admin')->orderBy('id')->first();
        if ($admin && $admin->email) {
            return $admin->email;
        }
        if ($company->email) {
            return $company->email;
        }
        $any = $company->users()->whereNotNull('email')->orderBy('id')->first();

        return $any->email ?? null;
    }

    public function reject($id)
    {
        $actor = \App\Models\AdminUser::requireCompanyLifecycleAdministrator();
        $company = Company::findOrFail($id);
        $company->update(['status' => 'rejected', 'company_status' => 'rejected']);
        AdminAuditLog::log($actor->id, 'Company rejected', 'Company', $id, ['name' => $company->name]);
        return back()->with('success', "Company '{$company->name}' has been rejected.");
    }

    public function suspend(Request $request, $id)
    {
        return $this->changeCompanyState($request, (int) $id, false);
    }

    public function activate(Request $request, $id)
    {
        return $this->changeCompanyState($request, (int) $id, true);
    }

    private function changeCompanyState(Request $request, int $id, bool $activate)
    {
        $actor = \App\Models\AdminUser::requireCompanyLifecycleAdministrator();
        $data = $request->validate([
            // Versioned forms require a reason; existing unversioned clients remain compatible.
            'reason' => [$request->filled('state_token') ? 'required' : 'nullable', 'string', 'max:1000'],
            'restoration_condition' => ['nullable', 'string', 'max:1000'],
            'state_token' => ['nullable', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ]);
        $result = \App\Services\CompanyAccountStateService::change($id, $activate, (int) $actor->id, $data);
        if ($request->wantsJson()) {
            return response()->json(['success' => !$result['conflict']] + $result, $result['conflict'] ? 409 : 200);
        }
        return back()->with($result['conflict'] ? 'error' : 'success', $result['message']);
    }

    public function updateLimits(Request $request, $id)
    {
        \App\Models\AdminUser::requireBillingAdministrator();
        $company = Company::findOrFail($id);
        $request->validate([
            'invoice_limit_override' => 'nullable|integer|min:0',
            'user_limit_override' => 'nullable|integer|min:0',
            'branch_limit_override' => 'nullable|integer|min:0',
            // Paid extra-branch slots — admin ke hath se (paisa bahar se
            // wasool hone ki soorat mein). Rs 10,000/branch/year add-on.
            'extra_branch_slots' => 'nullable|integer|min:0|max:' . \App\Services\BranchAddonService::MAX_QTY * 10,
        ]);

        $fields = ['invoice_limit_override', 'user_limit_override', 'branch_limit_override'];
        $slotsBefore = \App\Services\BranchAddonService::slots($company);
        $slotsAfter = $slotsBefore;

        if ($request->has('extra_branch_slots') && \App\Services\BranchAddonService::slotsColumnExists()) {
            $slotsAfter = max(0, (int) $request->input('extra_branch_slots'));

            // The add-on is a PRA POS product. Storing a count on an FBR POS /
            // DI / standalone / trial company would be a number the branch gate
            // deliberately ignores — refuse it instead of pretending it worked.
            // Clearing to zero stays allowed so a stale count can be cleaned up.
            if ($slotsAfter > 0 && !\App\Services\BranchAddonService::supportsCompany($company)) {
                return back()->with('error', 'Paid extra branch slots apply to active NestPOS (PRA) packages only — this company\'s current plan cannot use them.');
            }

            $fields[] = 'extra_branch_slots';
            $request->merge(['extra_branch_slots' => $slotsAfter]);
        }

        $company->update($request->only($fields));
        AdminAuditLog::log(auth('admin')->id(), 'Company limits updated', 'Company', $id, [
            'name' => $company->name,
            'invoice_limit' => $request->invoice_limit_override,
            'user_limit' => $request->user_limit_override,
            'branch_limit' => $request->branch_limit_override,
            'extra_branch_slots_before' => $slotsBefore,
            'extra_branch_slots_after' => $slotsAfter,
        ]);
        return back()->with('success', "Limits updated for '{$company->name}'.");
    }

    /**
     * Grant AI Reader pages straight into the shop's never-expiring balance.
     *
     * The paid route is the payment-proof lane; this is the manual one for
     * goodwill pages or money collected outside the panel. Every grant lands
     * in the same ledger the shop can read, so the balance is never a number
     * nobody can explain.
     */
    public function grantAiPages(Request $request, $id)
    {
        \App\Models\AdminUser::requireBillingAdministrator();
        $company = Company::findOrFail($id);

        $data = $request->validate([
            'pages' => 'required|integer|min:1|max:100000',
            'note'  => 'nullable|string|max:200',
        ]);

        $entry = \App\Services\AiPageCreditService::credit(
            $company,
            (int) $data['pages'],
            \App\Models\AiPageLedger::KIND_ADMIN_GRANT,
            [
                'source'   => 'admin_grant',
                'user_id'  => null,
                'ref_type' => 'admin_user',
                'ref_id'   => auth('admin')->id(),
                'note'     => $data['note'] ?? 'Granted by admin',
            ]
        );

        if (!$entry) {
            return back()->with('error', 'Could not add AI pages — nothing was changed.');
        }

        AdminAuditLog::log(auth('admin')->id(), 'AI pages granted', 'Company', $company->id, [
            'name'  => $company->name,
            'pages' => (int) $data['pages'],
            'note'  => $data['note'] ?? null,
        ]);

        return back()->with('success', number_format((int) $data['pages'])
            . " AI Reader pages added to '{$company->name}'.");
    }

    public function softDelete(Request $request, $id)
    {
        $actor = \App\Models\AdminUser::requireCompanyLifecycleAdministrator();
        $company = Company::findOrFail($id);
        $reason = $request->input('reason', 'Moved to bin by admin');
        DB::transaction(function () use ($company, $actor, $reason) {
            $company = Company::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();
            app(\App\Services\CompanyDeletionLifecycle::class)->beginHold($company, $actor, $reason);
            $company->update(['deleted_reason' => $reason]);
            $company->delete();
        });
        AdminAuditLog::log($actor->id, 'Company moved to bin', 'Company', $id, ['name' => $company->name, 'reason' => $reason]);
        return redirect()->route('saas.admin.companies')->with('success', "Company '{$company->name}' moved to bin.");
    }

    public function bin(Request $request)
    {
        $query = Company::onlyTrashed()->with('franchise');

        if ($request->filled('search')) {
            $search = $request->search;
            $like = \App\Helpers\DbCompat::like();
            $query->where(function ($q) use ($search, $like) {
                $q->where('name', $like, "%{$search}%")
                  ->orWhere('ntn', $like, "%{$search}%");
            });
        }

        $companies = $query->orderBy('deleted_at', 'desc')->paginate(20)->appends($request->all());

        // Task 1585: the confirm dialog names the customer's OTHER accounts, so
        // an admin can never purge a sibling thinking it stands alone.
        $siblingNames = [];
        foreach ($companies as $c) {
            $siblingNames[$c->id] = $c->siblingAccounts()
                ->map(fn ($s) => $s->name . ' (' . \App\Support\ProductCatalog::shortLabel($s->product_type) . ')')
                ->values()->all();
        }
        $currentAdmin = auth('admin')->user()?->fresh();
        $isSuperAdmin = (bool) $currentAdmin?->isSuperAdmin();
        $canManageCompanyLifecycle = (bool) $currentAdmin?->canManageCompanyLifecycle();

        $deletionRequests = [];
        if (\Illuminate\Support\Facades\Schema::hasTable('company_deletion_requests')) {
            $deletionRequests = DB::table('company_deletion_requests')
                ->whereIn('company_id', $companies->pluck('id'))
                ->whereNotNull('active_key')->orderByDesc('id')->get()->keyBy('company_id')->all();
        }

        return view('saas-admin.companies.bin', compact('companies', 'siblingNames', 'isSuperAdmin', 'canManageCompanyLifecycle', 'deletionRequests'));
    }

    public function restore($id)
    {
        $actor = \App\Models\AdminUser::requireCompanyLifecycleAdministrator();
        $company = Company::onlyTrashed()->findOrFail($id);
        DB::transaction(function () use ($company, $actor) {
            $company = Company::onlyTrashed()->whereKey($company->id)->lockForUpdate()->firstOrFail();
            $company->restore();
            $company->update(['deleted_reason' => null]);
            app(\App\Services\CompanyDeletionLifecycle::class)->restored($company, $actor);
        });
        AdminAuditLog::log($actor->id, 'Company restored from bin', 'Company', $id, ['name' => $company->name]);
        return back()->with('success', "Company '{$company->name}' has been restored.");
    }

    public function forceDelete(Request $request, $id)
    {
        $actor = \App\Models\AdminUser::requireCompanyLifecycleAdministrator();
        $company = Company::onlyTrashed()->findOrFail($id);
        $companyName = $company->name;

        // Task 1585: 7-day holding period. Permanent delete is the ONLY way a
        // (cloned or otherwise) account can vanish, so a mis-click must stay
        // recoverable. A super-admin may override, but only by typing the
        // company's exact name — both the refusal and the override are audited.
        if ($company->purgeHoldActive()) {
            $admin = $actor;
            $typed = trim((string) $request->input('confirm_name', ''));
            $eligible = $company->purgeEligibleAt()->format('d M Y, h:i A');

            if (!$admin?->isSuperAdmin() || $typed === '' || $typed !== $company->name) {
                AdminAuditLog::log($admin?->id, 'Permanent delete refused (bin hold)', 'Company', $id, [
                    'name' => $companyName,
                    'eligible_at' => $eligible,
                    'super_admin' => (bool) $admin?->isSuperAdmin(),
                    'name_typed' => $typed !== '',
                ]);

                return back()->with('error', "'{$companyName}' abhi bin hold mein hai — permanent delete "
                    . $eligible . " se possible hai. Us se pehle sirf ek super-admin, company ka poora naam type kar ke, override kar sakta hai.");
            }

            AdminAuditLog::log($admin->id, 'Permanent delete override (bin hold bypassed)', 'Company', $id, [
                'name' => $companyName,
                'eligible_at' => $eligible,
            ]);
        }

        // Purge company-scoped OPERATIONAL rows in tables that have no DB-level
        // company FK cascade (newer tables were created without the FK, so a
        // hard delete used to leave orphan rows behind). Deliberately EXCLUDED:
        // audit_logs (immutable audit chain), registered_credentials (ledger
        // that blocks re-registration), hs_* logs (global HS intelligence).
        // Schema guards keep this safe during the deploy-before-migrate window.
        $orphanTables = [
            'pos_promotions', 'pos_deleted_history_totals',
            'pos_whatsapp_status_events', 'pos_whatsapp_outbox',
            'pos_riders', 'pos_rider_settlements', 'pos_day_close_reports',
            'pos_deals', 'pos_deal_usages', 'pos_stations', 'pos_menu_items', 'pos_print_jobs',
            'pos_customer_addresses', 'pos_customer_spend_snapshots', 'pos_local_series_resets',
            'pos_customer_alert_dismissals',
            'pos_held_sales',
            'pos_bill_deletions',
            'pos_caller_events', 'pos_caller_devices', 'pos_app_devices', 'pos_agent_devices',
            'fbr_day_close_reports', 'fbr_pos_held_sales',
            'fbr_pos_loyalty_ledger', 'fbr_pos_loyalty_settings',
            'fbr_pos_promotions', 'fbr_pos_shifts', 'fbr_pos_terminals',
            'fbr_pos_deals', 'fbr_pos_deal_usages',
            // FBR Pharmacy Mode: batch ledger, distributor claims (items carry
            // their own company_id), stock actions and the missed-sale log —
            // all created without an FK cascade. Children before parents.
            'pharmacy_claim_items', 'pharmacy_claims', 'pharmacy_stock_actions',
            'product_batches', 'pharmacy_missed_sales',
            'push_subscriptions', 'payment_proofs', 'feature_suggestions',
            'madadgar_escalation_requests', 'madadgar_messages', 'invoice_import_batches', 'invoice_import_mappings', 'invoice_deliveries', 'audit_packs',
            // Consultant console: operational rows die with the company (FK
            // cascade exists on MySQL, but prod drift makes belt+braces cheap).
            // consultant_commissions is deliberately EXCLUDED — money ledger
            // keeps history via nullable FK + company_name snapshot.
            'consultant_client_links', 'consultant_invites',
            // Healthcare ERP (Task 1547): department rows are company-scoped and
            // carry no FK cascade, so they must be purged explicitly.
            'health_departments',
            // Healthcare OPD core: same rule — every one of these tables carries
            // company_id and NO FK cascade, so a hard delete that forgets one
            // leaves a dead patient file behind. Children first (attachments and
            // prescription items) so nothing is orphaned mid-purge.
            'health_visit_attachments', 'health_prescription_items', 'health_prescriptions',
            'health_visits', 'health_appointments', 'health_doctor_slots', 'health_doctors',
            'health_patients', 'health_number_sequences',
            'health_lab_results', 'health_lab_specimens', 'health_lab_order_items',
            'health_lab_orders', 'health_lab_tests',
            // Healthcare IPD, wards, beds, stay charges and theatre. Same rule:
            // company_id with NO FK cascade, so each one is purged by hand.
            // Deepest children first — team and consumables before the
            // operation, charges/payments/events before the admission, beds
            // before rooms before wards.
            'health_operation_consumables', 'health_operation_team', 'health_operations',
            'health_operation_theatres', 'health_procedures',
            'health_admission_payments', 'health_admission_charges', 'health_admission_events',
            'health_admissions', 'health_beds', 'health_rooms', 'health_wards',
            // School ERP retains financial and enrollment evidence until the approved hard purge.
            'school_erp_family_access',
            'school_erp_announcements',
            'school_erp_fee_reversals', 'school_erp_fee_payments', 'school_erp_fee_invoices', 'school_erp_fee_schedules',
            'school_erp_grades', 'school_erp_assessments', 'school_erp_class_students', 'school_erp_classes',
            'school_erp_attendance', 'school_erp_campus_transfers', 'school_erp_enrollments', 'school_erp_students', 'school_erp_terms',
            // Unified healthcare billing: same company_id / no-FK-cascade rule.
            // Deepest children first — FBR submission evidence and receipts
            // before the bill, bill lines before the bill, adjustments before
            // the charge, and the tax rulebook last (nothing points at it once
            // the charges are gone).
            'health_fbr_submissions', 'health_payments', 'health_bill_lines', 'health_bills',
            'health_charge_adjustments', 'health_charges', 'health_cashier_shifts',
            'health_tax_categories',
            // Healthcare accounts & settlements: same company_id / no-FK-cascade
            // rule. Deepest children first — journal lines before journals,
            // doctor shares before the settlement they hang on, and the chart
            // of accounts last, because everything else points at it.
            'health_journal_lines', 'health_journals',
            'health_doctor_shares', 'health_doctor_settlements', 'health_doctor_share_rules',
            'health_expenses', 'health_expense_categories',
            'health_fund_transfers', 'health_account_reconciliations',
            'health_bank_accounts', 'health_accounting_settings',
            'health_fiscal_periods', 'health_accounts',
            // Healthcare audit trail (Task 1554). Immutable to ordinary company
            // users, but that guarantee protects the company's own record — it
            // is not a reason to keep a purged company's patient identifiers on
            // disk. The SaaS-level audit_logs chain above stays, because it
            // records what WE did to the account, not what the hospital did
            // inside it. Children before parents.
            'health_audit_notes', 'health_audit_findings', 'health_audit_runs',
            'health_audit_events', 'health_audit_chain_anchors',
        ];
        $deletionRequestId = null;
        DB::transaction(function () use ($orphanTables, $id, $company, $actor, &$deletionRequestId) {
            // pos_deal_items hangs off pos_deals (deal_id, no company_id) — purge
            // by parent deal ids BEFORE the deals themselves are removed.
            if (\Illuminate\Support\Facades\Schema::hasTable('pos_deals')
                && \Illuminate\Support\Facades\Schema::hasTable('pos_deal_items')) {
                $dealIds = DB::table('pos_deals')->where('company_id', $id)->pluck('id');
                if ($dealIds->isNotEmpty()) {
                    DB::table('pos_deal_items')->whereIn('deal_id', $dealIds)->delete();
                }
            }
            // Same parent-child purge for the FBR twin (Task 1273).
            if (\Illuminate\Support\Facades\Schema::hasTable('fbr_pos_deals')
                && \Illuminate\Support\Facades\Schema::hasTable('fbr_pos_deal_items')) {
                $fbrDealIds = DB::table('fbr_pos_deals')->where('company_id', $id)->pluck('id');
                if ($fbrDealIds->isNotEmpty()) {
                    DB::table('fbr_pos_deal_items')->whereIn('deal_id', $fbrDealIds)->delete();
                }
            }
            // health_department_user hangs off health_departments (no company_id
            // of its own) — purge by parent department ids BEFORE the loop below
            // removes the departments, or the pivot rows outlive the company.
            if (\Illuminate\Support\Facades\Schema::hasTable('health_departments')
                && \Illuminate\Support\Facades\Schema::hasTable('health_department_user')) {
                $healthDeptIds = DB::table('health_departments')->where('company_id', $id)->pluck('id');
                if ($healthDeptIds->isNotEmpty()) {
                    DB::table('health_department_user')->whereIn('health_department_id', $healthDeptIds)->delete();
                }
            }
            foreach ($orphanTables as $tbl) {
                if (\Illuminate\Support\Facades\Schema::hasTable($tbl)
                    && \Illuminate\Support\Facades\Schema::hasColumn($tbl, 'company_id')) {
                    DB::table($tbl)->where('company_id', $id)->delete();
                }
            }

            $deletionRequestId = app(\App\Services\CompanyDeletionLifecycle::class)->purged($company, $actor);
            $company->forceDelete();
        });
        $fileCleanup = [];
        // Remove generated Audit Pack ZIPs for this company from disk.
        try {
            \Illuminate\Support\Facades\Storage::disk('local')->deleteDirectory('audit-packs/company_' . $id);
            $fileCleanup['audit_packs'] = 'completed';
        } catch (\Throwable $e) {
            $fileCleanup['audit_packs'] = 'failed';
            \Illuminate\Support\Facades\Log::warning('Audit pack directory cleanup failed on company purge', ['company_id' => $id, 'error' => $e->getMessage()]);
        }
        // The healthcare audit packs are a second archive on the same disk, and
        // a built pack contains the findings and the trail rows in full. Purging
        // the tables above without this leaves the evidence packs behind.
        try {
            \Illuminate\Support\Facades\Storage::disk('local')->deleteDirectory('health-audit-packs/' . $id);
            $fileCleanup['health_audit_packs'] = 'completed';
        } catch (\Throwable $e) {
            $fileCleanup['health_audit_packs'] = 'failed';
            \Illuminate\Support\Facades\Log::warning('Healthcare audit pack cleanup failed on company purge', ['company_id' => $id, 'error' => $e->getMessage()]);
        }
        // Healthcare uploads live on the private disk, NOT in the database:
        // deleting the attachment rows above leaves the lab reports and clinical
        // photos themselves sitting on disk. A permanent delete of a hospital
        // must take the medical documents with it.
        try {
            \App\Services\HealthPlatformService::purgeFiles((int) $id);
            $fileCleanup['health_uploads'] = 'completed';
        } catch (\Throwable $e) {
            $fileCleanup['health_uploads'] = 'failed';
            \Illuminate\Support\Facades\Log::warning('Healthcare file purge failed on company purge', ['company_id' => $id, 'error' => $e->getMessage()]);
        }
        app(\App\Services\CompanyDeletionLifecycle::class)->recordFileCleanup(
            $deletionRequestId, (int) $id, $actor, $fileCleanup
        );
        AdminAuditLog::log($actor->id, 'Company permanently deleted', 'Company', $id, ['name' => $companyName]);
        return redirect()->route('saas.admin.companies.bin')->with('success', "Company '{$companyName}' has been permanently deleted.");
    }

    public function changeProductType(Request $request, $id)
    {
        \App\Models\AdminUser::requireCompanyLifecycleAdministrator();
        $company = Company::findOrFail($id);
        $request->validate(['product_type' => 'required|' . \App\Support\ProductCatalog::validationRule()]);
        $old = $company->product_type;
        $new = \App\Support\ProductCatalog::normalize($request->product_type) ?? $request->product_type;

        $changes = ['product_type' => $new];
        // Moving INTO Nest ERPS must record which vertical the company runs —
        // an ERPS row with no vertical would fall back to the default one.
        if (\App\Support\NestErps::isProductType($new)
            && \Illuminate\Support\Facades\Schema::hasColumn('companies', \App\Support\NestErps::VERTICAL_COLUMN)) {
            $changes[\App\Support\NestErps::VERTICAL_COLUMN] = \App\Support\NestErps::normalizeVertical(
                $request->input('erps_vertical', $company->getAttribute(\App\Support\NestErps::VERTICAL_COLUMN))
            );
        }

        $company->update($changes);
        AdminAuditLog::log(auth('admin')->id(), 'Company type changed', 'Company', $id, [
            'name' => $company->name, 'from' => $old, 'to' => $new
        ]);
        return back()->with('success', 'Company type changed to '
            . \App\Support\ProductCatalog::label($new, \App\Support\NestErps::verticalOf($company->fresh())) . '.');
    }

    /**
     * Clone this customer onto ANOTHER product line (owner ruling, 5 Sep 2026).
     *
     * "Change type" moves one account; this one keeps it and opens a sibling.
     * The same businessman legitimately runs a hotel on PRA POS, a Tier-1
     * outlet on FBR POS and a distribution house on Digital Invoice, so the
     * profile is copied, each sibling gets its OWN trial and subscription, and
     * grouping ties them together automatically (shared CNIC/NTN/email).
     *
     * Only the OWNER account is cloned — team accounts are not, because each
     * product has its own staff and the owner creates them there himself.
     */
    public function cloneToProduct(Request $request, $id)
    {
        \App\Models\AdminUser::requireCompanyLifecycleAdministrator();
        $source = Company::findOrFail($id);

        $request->validate([
            'products'       => 'required|array|min:1',
            'products.*'     => 'required|' . \App\Support\ProductCatalog::validationRule(),
            'admin_password' => ['nullable', 'string', \Illuminate\Validation\Rules\Password::defaults()],
            'erps_vertical'  => 'nullable|string|max:50',
        ]);

        $owner = User::where('company_id', $source->id)
            ->whereIn('role', ['company_admin', 'admin', 'owner'])
            ->orderBy('id')
            ->first()
            ?? User::where('company_id', $source->id)->orderBy('id')->first();

        if (!$owner) {
            return back()->with('error', 'This company has no owner account to clone.');
        }

        $sourceType = \App\Support\ProductCatalog::normalize($source->product_type);
        $created = [];
        $skipped = [];

        foreach (array_unique($request->input('products', [])) as $raw) {
            $target = \App\Support\ProductCatalog::normalize($raw) ?? $raw;

            if ($target === $sourceType) {
                $skipped[] = \App\Support\ProductCatalog::label($target) . ' (already this product)';
                continue;
            }

            $existing = $this->existingSibling($source, $owner, $target);
            if ($existing) {
                $skipped[] = \App\Support\ProductCatalog::label($target) . " (already exists: {$existing->name})";
                continue;
            }

            // Each product is its own all-or-nothing unit: if one panel's
            // columns reject the copy, the half-built account is rolled back
            // and the other products still get created, instead of a 500 that
            // leaves an orphan company with no owner login behind.
            try {
                $clone = DB::transaction(fn () => $this->createSibling($source, $owner, $target, $request));
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('Company clone failed', [
                    'company' => $source->id, 'target' => $target, 'error' => $e->getMessage(),
                ]);
                $skipped[] = \App\Support\ProductCatalog::label($target) . ' (failed: ' . $e->getMessage() . ')';
                continue;
            }

            $created[] = $clone;

            AdminAuditLog::log(auth('admin')->id(), 'Company cloned to product', 'Company', $clone->id, [
                'from_company' => $source->id,
                'from_type'    => $sourceType,
                'to_type'      => $target,
                'name'         => $clone->name,
            ]);
        }

        $message = $created
            ? 'Created ' . collect($created)->map(fn ($c) => \App\Support\ProductCatalog::label($c->product_type) . " ({$c->account_code})")->join(', ')
                . '. Each one starts its own 14-day trial; the owner signs in with the same email on that panel.'
            : '';
        if ($skipped) {
            $message = trim($message . ' Skipped: ' . implode(', ', $skipped) . '.');
        }

        if (!$created) {
            return back()->with('error', $message ?: 'Nothing to clone.');
        }

        return count($created) === 1
            ? redirect()->route('saas.admin.companies.show', $created[0]->id)->with('success', $message)
            : back()->with('success', $message);
    }

    /**
     * Is this customer already on that product? Same NTN or CNIC, or the same
     * owner email inside that product line — any of those means a sibling
     * exists and a second one would just be a duplicate account.
     */
    private function existingSibling(Company $source, User $owner, string $target): ?Company
    {
        $stored = \App\Support\NestErps::storedTypesFor($target);

        $byCompany = Company::whereIn('product_type', $stored)
            ->where('id', '!=', $source->id)
            ->where(function ($w) use ($source) {
                $matched = false;
                if (filled($source->ntn)) {
                    $w->orWhere('ntn', $source->ntn);
                    $matched = true;
                }
                if (filled($source->cnic)) {
                    $w->orWhere('cnic', $source->cnic);
                    $matched = true;
                }
                if (!$matched) {
                    $w->whereRaw('1 = 0');
                }
            })
            ->first();
        if ($byCompany) {
            return $byCompany;
        }

        $user = \App\Support\IdentityScope::findUserByEmail($owner->email, $target);

        return $user?->company_id ? Company::find($user->company_id) : null;
    }

    /** Build the sibling company + its single owner account. */
    private function createSibling(Company $source, User $owner, string $target, Request $request): Company
    {
        $data = [
            'name'              => $source->name,
            'owner_name'        => $source->owner_name,
            'product_type'      => $target,
            'email'             => $source->email,
            'ntn'               => $source->ntn,
            'cnic'              => $source->cnic,
            'phone'             => $source->phone,
            'mobile'            => $source->mobile,
            'address'           => $source->address,
            'city'              => $source->city,
            'province'          => $source->province,
            'business_activity' => $source->business_activity,
            'website'           => $source->website,
            'status'            => 'approved',
            'company_status'    => 'active',
            // Same product defaults a fresh signup on that panel would get.
            'standard_tax_rate'     => $target === 'di' ? 18.00 : 16.00,
            'fbr_pos_enabled'       => $target === 'fbrpos',
            'fbr_reporting_enabled' => $target === 'fbrpos',
        ];

        // Only an FBR POS sibling names an environment: the column is NOT NULL
        // on some deployments, so a non-FBR clone must leave it to its default
        // instead of writing an explicit null.
        if ($target === 'fbrpos') {
            $data['fbr_pos_environment'] = 'sandbox';
        }

        if ($target === 'pos') {
            $data['pra_reporting_enabled'] = false;
            $data['pra_environment'] = 'sandbox';
        }

        if (in_array($target, ['pos', 'fbrpos'], true)) {
            $posType = $source->pos_type ?: 'general';
            if (\Illuminate\Support\Facades\Schema::hasColumn('companies', 'pos_type')) {
                $data['pos_type'] = $posType;
            }
            $data += \App\Services\PosFeatureService::registrationAttributes($posType);
        }

        if (\App\Support\NestErps::isProductType($target)) {
            $vertical = \App\Support\NestErps::normalizeVertical($request->input('erps_vertical'));
            if (\Illuminate\Support\Facades\Schema::hasColumn('companies', \App\Support\NestErps::VERTICAL_COLUMN)) {
                $data[\App\Support\NestErps::VERTICAL_COLUMN] = $vertical;
            }
            if ($vertical === \App\Support\NestErps::HEALTH) {
                if (\Illuminate\Support\Facades\Schema::hasColumn('companies', 'health_org_type')) {
                    $data['health_org_type'] = 'clinic';
                }
                if (\Illuminate\Support\Facades\Schema::hasColumn('companies', 'health_modules')) {
                    $data['health_modules'] = \App\Services\HealthModuleService::ORG_TYPE_DEFAULTS['clinic'];
                }
            }
        }

        if (\Illuminate\Support\Facades\Schema::hasColumn('companies', 'agent_id')) {
            $data['agent_id'] = $source->agent_id;
        }

        $clone = Company::create($data);

        // ONE account: the owner. Teams are per product — the owner builds that
        // product's staff himself. Blank password = the same password he
        // already uses, so nothing new has to be communicated to him.
        $plain = $request->filled('admin_password') ? $request->input('admin_password') : null;
        $userData = [
            'name'       => $owner->name ?: $source->owner_name,
            'email'      => $owner->email,
            'phone'      => $owner->phone,
            'password'   => $plain ? Hash::make($plain) : $owner->password,
            'company_id' => $clone->id,
            'role'       => 'company_admin',
            'is_active'  => true,
            'pos_role'   => in_array($target, ['pos', 'fbrpos'], true) ? 'pos_admin' : null,
        ];
        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'username') && filled($owner->username)) {
            $userData['username'] = $owner->username;
        }
        User::create($userData);

        \App\Services\TrialSubscriptionService::ensureTrial($clone->id, $target, 14);

        CredentialLedgerService::record([
            'email' => $owner->email,
            'phone' => $source->phone ?: $source->mobile,
            'ntn'   => $source->ntn,
            'cnic'  => $source->cnic,
        ], $clone->id, $target);

        return $clone->fresh();
    }

    // ------------------------------------------------------------------------
    // SUBSCRIPTION OVERRIDE + USAGE LIMIT — admin-only actions
    // Rule: only ONE override active at a time; override always supersedes
    // subscription expiry; never modifies expires_at / never deletes the subscription.
    // ------------------------------------------------------------------------

    /**
     * Find the company's active subscription (or most-recent inactive one) and
     * force it back to active=true so an override always lands on the same row
     * that SubscriptionAccessService::hasAccess() reads. Wrapped in a transaction
     * + lockForUpdate to prevent concurrent admin requests from creating duplicates.
     */
    private function getOrCreateActiveSubscription(int $companyId): Subscription
    {
        return DB::transaction(function () use ($companyId) {
            $sub = Subscription::where('company_id', $companyId)
                ->orderByDesc('active')   // prefer active rows
                ->orderByDesc('id')        // then most recent
                ->lockForUpdate()
                ->first();
            if (!$sub) {
                $sub = Subscription::create([
                    'company_id' => $companyId,
                    'pricing_plan_id' => null,
                    'billing_cycle' => 'monthly',
                    'discount_percent' => 0,
                    'final_price' => 0,
                    'start_date' => now()->toDateString(),
                    'end_date' => null,
                    'active' => true,
                ]);
            } elseif (!$sub->active) {
                // Re-activate so hasAccess() (which filters active=true) reads it.
                $sub->update(['active' => true]);
            }
            return $sub;
        });
    }

    /**
     * A subscription grant should unlock the company it is given to. Lift a
     * pending / not-yet-approved company to approved + active so the grant
     * takes effect immediately. Never reverses a deliberate suspension or
     * rejection — use unsuspend / approve for those.
     */
    private function activateForGrant(Company $company): void
    {
        // Old trial-nag notifications are stale the moment an override is granted —
        // clear them so the dashboard doesn't keep showing "trial ending" messages.
        \App\Models\Notification::where('company_id', $company->id)
            ->whereIn('type', ['trial_reminder_day_1', 'trial_reminder_inv_5'])
            ->delete();

        if (in_array($company->status, ['suspended', 'rejected'], true)
            || in_array($company->company_status, ['suspended', 'rejected'], true)) {
            return;
        }
        if ($company->status !== 'approved' || $company->company_status !== 'active') {
            $company->update(['status' => 'approved', 'company_status' => 'active']);
        }
    }

    public function grantLifetime(Request $request, $id)
    {
        \App\Models\AdminUser::requireBillingAdministrator();
        $request->validate(['reason' => 'nullable|string|max:255']);
        $company = Company::findOrFail($id);
        $sub = $this->getOrCreateActiveSubscription($company->id);
        $sub->update([
            'override_type' => 'lifetime',
            'override_until' => null,
            'override_granted_at' => now(),
            'free_invoice_limit' => null,
            'override_reason' => $request->input('reason', 'Lifetime free access granted by admin'),
            'override_by' => auth('admin')->id(),
        ]);
        $this->activateForGrant($company);
        AdminAuditLog::log(auth('admin')->id(), 'Override granted: LIFETIME', 'Subscription', $sub->id, [
            'company' => $company->name, 'reason' => $sub->override_reason,
        ]);
        return back()->with('success', "Lifetime free access granted to '{$company->name}'.");
    }

    public function grantTemporary(Request $request, $id)
    {
        \App\Models\AdminUser::requireBillingAdministrator();
        if ($request->hasAny(['review_token', 'confirmed_last_day'])) {
            return $this->confirmTemporaryDay($request, $id);
        }
        $request->validate([
            'until' => 'required|date|after:today',
            'pricing_plan_id' => 'nullable|integer|exists:pricing_plans,id',
            'free_invoice_limit' => 'nullable|integer|min:1|max:1000000',
            'reason' => 'nullable|string|max:255',
        ]);
        $company = Company::findOrFail($id);

        // Which package the free access runs on (optional — empty keeps the
        // one the company already has). The override alone opens the FEATURE
        // gates, but every limit (team accounts, branches, invoice quota) and
        // every "your plan" label still reads the subscription's plan, and a
        // company with no plan at all trips the plan-limit middleware. Picking
        // a package here makes the trial behave like the real thing.
        $plan = null;
        if ($request->filled('pricing_plan_id')) {
            $plan = PricingPlan::find((int) $request->input('pricing_plan_id'));
            if (!$plan || \App\Support\ProductCatalog::normalize($plan->product_type)
                !== \App\Support\ProductCatalog::normalize($company->product_type)) {
                return back()->with('error', 'That package belongs to a different product — pick a package of this company\'s own product.');
            }
            if (\App\Services\PlanSellabilityService::isRetired($plan)) {
                return back()->with('error', \App\Services\PlanSellabilityService::retiredMessage($plan));
            }
        }

        $limit = $request->filled('free_invoice_limit') ? (int) $request->input('free_invoice_limit') : null;
        $limitLabel = $limit === null ? 'unlimited' : (string) $limit;
        $sub = $this->getOrCreateActiveSubscription($company->id);
        $previousPlanId = $sub->pricing_plan_id;
        $raw = $request->input('until');
        $dateOnly = is_string($raw) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $raw);
        $changes = [
            'override_type' => 'temporary',
            'temporary_grant_basis' => $dateOnly ? $raw : 'instant',
            'override_until' => $dateOnly
                ? \Illuminate\Support\Carbon::parse($raw, 'Asia/Karachi')->startOfDay()->addDay()
                : $raw,
            'override_granted_at' => now(),
            'free_invoice_limit' => $limit,
            'override_reason' => $request->input('reason') ?: 'Temporary access granted by admin',
            'override_by' => auth('admin')->id(),
        ];
        // Only touch the plan when the admin actually picked one — an empty
        // picker must never wipe a paying company's real package.
        if ($plan) {
            $changes['pricing_plan_id'] = $plan->id;
            // The free package must DIE WITH THE GRANT. Grant rows are often
            // plan-less carriers with no end date; pinning a package on one
            // without an end date would keep the company running free for ever
            // once the override lapses (hasAccess() only fails closed while the
            // row has no plan). Never shorten access a company already has.
            $until = \Illuminate\Support\Carbon::parse($request->input('until'))->endOfDay();
            $currentEnd = $sub->end_date ? \Illuminate\Support\Carbon::parse($sub->end_date) : null;
            if (!$currentEnd || $currentEnd->lt($until)) {
                $changes['end_date'] = $until->toDateString();
            }
        }
        $sub->update($changes);
        $this->activateForGrant($company);
        // A plan swap changes what the gates read — drop the cached answers.
        \App\Services\PosFeatureService::flushGateCaches();
        AdminAuditLog::log(auth('admin')->id(), 'Override granted: TEMPORARY', 'Subscription', $sub->id, [
            'company' => $company->name, 'until' => $sub->overrideDisplayDate()->toDateString(),
            'cutoff_pkt' => $sub->override_until->toDateTimeString(), 'basis' => $sub->temporary_grant_basis,
            'invoices' => $limitLabel, 'reason' => $sub->override_reason,
            'plan' => $plan?->name ?? 'unchanged', 'previous_plan_id' => $previousPlanId,
        ]);
        $planNote = $plan ? " on the {$plan->name} package" : '';
        return back()->with('success', "Temporary access granted to '{$company->name}'{$planNote} until " . $sub->overrideDisplayDate()->format('Y-m-d') . " ({$limitLabel} invoices).");
    }

    // Existing audit entries truncate timestamps. Require independent confirmation
    // by the billing admin, bound to the exact current grant, before changing it.
    private function confirmTemporaryDay(Request $request, $id)
    {
        $data = $request->validate([
            'review_token' => 'required|string|size:64',
            'confirmed_last_day' => 'required|date_format:Y-m-d',
            'verified_date_only' => 'accepted',
        ]);
        $admin = auth('admin')->id();

        return DB::transaction(function () use ($id, $admin, $data) {
            $company = Company::lockForUpdate()->findOrFail($id);
            $sub = Subscription::where('company_id', $company->id)->where('active', true)
                ->orderByDesc('id')->lockForUpdate()->first();
            if (!$sub || !$sub->needsTemporaryDateReview()
                || !hash_equals($sub->temporaryReviewToken($admin), $data['review_token'])
                || $sub->override_until->toDateString() !== $data['confirmed_last_day']) {
                return back()->with('error', 'Grant changed, expired or already reviewed. Refresh and check the current grant.');
            }

            $original = $sub->override_until;
            $cutoff = $original->copy()->addDay();
            // Never re-grant, reset invoice counting, change plan dates or activate the company.
            $changed = Subscription::whereKey($sub->id)->where('override_until', '>', now())
                ->whereNull('temporary_grant_basis')->update([
                    'temporary_grant_basis' => $data['confirmed_last_day'],
                    'override_until' => $cutoff,
                ]);
            if (!$changed) {
                return back()->with('error', 'Grant expired or changed. Refresh before reviewing.');
            }
            AdminAuditLog::log($admin, 'Temporary last date confirmed', 'Subscription', $sub->id, [
                'company_id' => $company->id, 'until' => $data['confirmed_last_day'],
                'previous_cutoff_pkt' => $original->toDateTimeString(), 'cutoff_pkt' => $cutoff->toDateTimeString(),
            ]);
            \App\Services\PosFeatureService::flushGateCaches();

            return back()->with('success', 'Temporary access through ' . $data['confirmed_last_day'] . ' (PKT).');
        });
    }

    public function removeOverride($id)
    {
        \App\Models\AdminUser::requireBillingAdministrator();
        $company = Company::findOrFail($id);
        $sub = Subscription::where('company_id', $company->id)->orderByDesc('id')->first();
        if (!$sub) {
            return back()->with('error', 'No subscription found for this company.');
        }
        $oldType = $sub->override_type;
        $sub->update([
            'override_type' => 'none',
            'override_until' => null,
            'override_granted_at' => null,
            'free_invoice_limit' => null,
            'override_reason' => null,
            'override_by' => null,
        ]);
        AdminAuditLog::log(auth('admin')->id(), 'Override REMOVED', 'Subscription', $sub->id, [
            'company' => $company->name, 'previous_type' => $oldType,
        ]);
        return back()->with('success', "Override removed for '{$company->name}'. Normal subscription rules now apply.");
    }

    /**
     * Re-queue one or more exempt_internal PRA bills as 'pending' so the
     * Desktop Agent can submit them at TaxRate 0.
     *
     * POST /admin/companies/{id}/requeue-exempt-internal
     * Body: ids[] (required — comma-separated or array of pos_transaction IDs)
     *
     * Safety invariants (same as the artisan command):
     *   - Only touches rows that are STILL exempt_internal AND have no PRA invoice number.
     *   - Only touches rows belonging to this company.
     *   - Super-admin only.
     */
    public function requeueExemptInternal(\Illuminate\Http\Request $request, $id)
    {
        $this->assertSuperAdmin();

        $company = Company::findOrFail($id);
        if ($company->product_type !== 'pos') {
            return back()->with('error', 'This action is only available for PRA POS companies.');
        }

        $request->validate([
            'ids'   => 'required|array|min:1',
            'ids.*' => 'integer|min:1',
        ]);

        $requestedIds = array_map('intval', $request->input('ids'));

        $updated = \Illuminate\Support\Facades\DB::table('pos_transactions')
            ->where('company_id', $company->id)          // scope to this company only
            ->whereIn('id', $requestedIds)
            ->where('pra_status', 'exempt_internal')       // safety: never touch other statuses
            ->whereNull('pra_invoice_number')              // safety: never overwrite a submitted row
            ->update([
                'pra_status' => 'pending',
                'updated_at' => now(),
            ]);

        AdminAuditLog::log(auth('admin')->id(), 'PRA exempt_internal re-queued', 'PosTransaction', null, [
            'company'      => $company->name,
            'company_id'   => $company->id,
            'requested_ids' => $requestedIds,
            'updated_count' => $updated,
        ]);

        if ($updated === 0) {
            return back()->with('error', 'No eligible bills found — they may have already been re-queued or submitted.');
        }

        return back()->with('success', "{$updated} bill(s) set to pending. The Desktop Agent will submit them at TaxRate 0 on its next poll.");
    }
}
