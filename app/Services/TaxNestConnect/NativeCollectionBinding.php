<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use App\Models\FbrPosTransaction;
use App\Models\User;
use App\Services\FbrPosFiscalResult;
use App\Services\FbrPosSubmissionEvidenceService;
use App\Services\LabImsAcknowledgement;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Observes new, explicitly paired native payments. This service has no transport, queue, retry or backfill operation. */
final class NativeCollectionBinding
{
    public const TABLE = 'connect_native_collection_bindings';

    public const SCHOOL = 'school_payment_received';

    public const HOSPITAL = 'hospital_payment_received';

    private const VERSION = 'connect-native-payment-v1';

    public static function enabled(): bool
    {
        return SandboxRuntime::permitsNewWork() && config('taxnest-connect.enabled') === true
            && config('taxnest-connect-native-collection.enabled') === true && Schema::hasTable(self::TABLE);
    }

    /** Display the optional original-payment field only inside a reviewed native owner workspace. */
    public static function offerOnForm(Company $company, int $branch, string $purpose): bool
    {
        $owner = auth('fbrpos')->user();
        return $branch > 0 && self::enabled() && ConnectOwner::account($owner, 'fbrpos')
            && (int) $owner->company_id === (int) $company->id && ! ConnectOwner::delegatedSession()
            && self::profile($company, $branch, $purpose) !== null;
    }

    private static function category(Company $company, string $purpose): bool
    {
        return match ($purpose) {
            self::SCHOOL => $company->isSchoolFeePilot(), self::HOSPITAL => $company->isHospitalCollectionPilot(), default => false,
        };
    }

    private static function table(string $purpose): string
    {
        return match ($purpose) {
            self::SCHOOL => 'school_fee_receipts', self::HOSPITAL => 'hospital_payments', default => abort(404)
        };
    }

    /** No native company setting, printed head label or catch-all zero tax default grants Connect authority. */
    private static function profile(Company $company, int $branch, string $purpose): ?array
    {
        if (! self::enabled() || ! self::category($company, $purpose) || ! $company->agent_enabled || ! $company->agentServesFbr()
            || ! $company->fbr_reporting_enabled || $company->fbr_pos_environment !== 'sandbox' || ! $company->isActive()
            || $company->status !== 'approved' || ! DB::table('branches')->where(['company_id' => $company->id, 'id' => $branch, 'is_active' => true])->lockForUpdate()->first(['id'])) {
            return null;
        }
        $all = config('taxnest-connect-native-collection.profiles');
        $p = is_array($all) ? ($all[$company->id.':'.$branch] ?? null) : null;
        if (! is_array($p) || ($p['purpose'] ?? null) !== $purpose || ($p['settlement'] ?? null) !== 'single_full_payment'
            || ! is_string($p['approval_reference'] ?? null) || ! preg_match('/\A[A-Za-z0-9_.:-]{1,96}\z/', $p['approval_reference'])
            || ! is_string($p['pos_id'] ?? null) || ! preg_match('/\A[1-9][0-9]{0,9}\z/', $p['pos_id'])
            || $p['pos_id'] !== (string) $company->fbr_pos_id || ! is_int($p['proof_id'] ?? null) || $p['proof_id'] < 1
            || ! is_string($p['device_uid'] ?? null) || ! preg_match('/\A[A-Za-z0-9_.:-]{1,100}\z/', $p['device_uid'])
            || ! is_array($p['heads'] ?? null) || empty($p['heads'])) {
            return null;
        }
        foreach ($p['heads'] as $code => $m) {
            if (! is_string($code) || ! preg_match('/\A[A-Za-z0-9_-]{1,20}\z/', $code) || ! is_array($m)
                || ! is_string($m['pct'] ?? null) || ! preg_match('/\A[0-9]{8}\z/', $m['pct'])
                || ! is_string($m['rate'] ?? null) || ! preg_match('/\A(?:100\.00|(?:0|[1-9][0-9]?)\.[0-9]{2})\z/', $m['rate'])) {
                return null;
            }
        }
        $identity = DB::table('fbr_pos_identities')->where(['company_id' => $company->id, 'branch_id' => $branch, 'terminal_id' => 0])->lockForUpdate()->first();
        $device = DB::table('pos_agent_devices')->where('company_id', $company->id)->where('device_uid', $p['device_uid'])->lockForUpdate()->first();
        $proof = DB::table('reviewed_device_proofs')->where(['company_id' => $company->id, 'device_uid' => $p['device_uid'], 'pos_id' => $p['pos_id'], 'environment' => 'sandbox'])
            ->orderByDesc('id')->lockForUpdate()->first();
        if (! $identity || $identity->pos_id !== $p['pos_id'] || $identity->device_uid !== $p['device_uid'] || $device?->device_uid !== $p['device_uid']
            || $proof?->action !== 'approve' || $proof->device_uid !== $p['device_uid'] || $proof->pos_id !== $p['pos_id'] || (int) $proof->id !== $p['proof_id']) {
            return null;
        }

        return $p;
    }

    /** Called only under SandboxIntake's currently authenticated fbr_pos grant transaction. */
    public static function reserve(object $g, array $input): array
    {
        abort_unless(self::enabled() && DB::transactionLevel() > 0, 404);
        abort_unless($g->environment === 'sandbox' && $g->service === 'fbr_pos' && $g->generation > 0, 401);
        $v = validator($input, ['external_invoice_id' => ['required', 'string', 'regex:/\A[A-Za-z0-9_.:-]{1,128}\z/'],
            'native_request_key' => ['required', 'string', 'uuid'], 'purpose' => ['required', 'in:'.self::SCHOOL.','.self::HOSPITAL]])->validate();
        abort_if(array_diff(array_keys($input), array_keys($v)) !== [], 422);
        $c = Company::whereKey($g->company_id)->lockForUpdate()->firstOrFail();
        $p = self::profile($c, (int) $g->branch_id, $v['purpose']);
        abort_unless($p, 409, 'Reviewed native payment profile unavailable.');
        $identity = new InvoiceIdentity((int) $c->id, (int) $g->branch_id, 'sandbox', 'fbr_pos', $v['external_invoice_id']);
        $key = hash('sha256', strtolower($v['native_request_key']));
        $b = DB::table(self::TABLE)->where('identity_hash', $identity->key())->lockForUpdate()->first();
        if ($b) {
            abort_unless($b->purpose === $v['purpose'] && hash_equals($b->request_hash, $key), 409);

            return ['binding_reference' => $b->id, 'state' => $b->state, 'environment' => 'sandbox', 'dispatch' => false];
        }
        abort_if(DB::table(self::TABLE)->where(['company_id' => $c->id, 'purpose' => $v['purpose'], 'request_hash' => $key])->lockForUpdate()->first()
            || DB::table(self::table($v['purpose']))->where('company_id', $c->id)->where('request_key', $v['native_request_key'])->lockForUpdate()->first(['id'])
            || DB::table('connect_invoice_inbox')->where('identity_hash', $identity->key())->lockForUpdate()->first(['id']), 409);
        $id = (string) Str::uuid();
        DB::table(self::TABLE)->insert(['id' => $id, 'company_id' => $c->id, 'branch_id' => $g->branch_id, 'generation' => $g->generation, 'grant_id' => $g->id,
            'purpose' => $v['purpose'], 'request_hash' => $key, 'identity_hash' => $identity->key(), 'external_encrypted' => Crypt::encryptString($v['external_invoice_id']),
            'profile_hash' => InvoiceIdentity::digest($p), 'pos_id' => $p['pos_id'], 'device_uid' => $p['device_uid'], 'proof_id' => $p['proof_id'],
            'state' => 'reserved', 'expires_epoch' => now()->addMinutes(20)->timestamp, 'created_at' => now(), 'updated_at' => now()]);

        return ['binding_reference' => $id, 'state' => 'reserved', 'environment' => 'sandbox', 'dispatch' => false];
    }

    /** Called inside the original native creation transaction ONLY, after the actual receipt exists. */
    public static function confirm(?string $intent, Company $company, string $purpose, int $source): void
    {
        if ($intent === null) {
            return;
        }
        abort_unless(self::enabled() && DB::transactionLevel() > 0 && Str::isUuid($intent), 409);
        $b = DB::table(self::TABLE)->where(['id' => $intent, 'company_id' => $company->id, 'purpose' => $purpose])->lockForUpdate()->first();
        abort_unless($b && $b->state === 'reserved' && $b->expires_epoch > now()->timestamp, 409);
        $actor = auth('fbrpos')->user();
        $owner = $actor instanceof User ? User::whereKey($actor->id)->where('company_id', $company->id)->lockForUpdate()->first() : null;
        abort_unless(ConnectOwner::account($owner, 'fbrpos')
            && ! ConnectOwner::delegatedSession(), 403);
        $grant = DB::table('connect_api_grants')->where(['id' => $b->grant_id, 'company_id' => $b->company_id, 'branch_id' => $b->branch_id,
            'environment' => 'sandbox', 'service' => 'fbr_pos', 'generation' => $b->generation])->whereNotNull('token_hash')->lockForUpdate()->first();
        $p = self::profile($company, (int) $b->branch_id, $purpose);
        abort_unless($grant && $p && hash_equals($b->profile_hash, InvoiceIdentity::digest($p)), 409);
        $row = DB::table(self::table($purpose))->where(['id' => $source, 'company_id' => $company->id, 'branch_id' => $b->branch_id])->lockForUpdate()->first();
        abort_unless($row && (int) $row->collected_by === (int) $owner->id && ! $row->fbr_pos_transaction_id
            && hash_equals($b->request_hash, hash('sha256', strtolower((string) $row->request_key))), 409);
        $native = self::native($b, $row);
        abort_unless($native, 409, 'Native source must be a single, fully settled payment on the original sandbox route.');
        $item = $native['code'];
        $mapping = $p['heads'][$item] ?? null;
        $head = DB::table($purpose === self::SCHOOL ? 'school_fee_heads' : 'hospital_services')->where(['company_id' => $company->id, 'code' => $item, 'active' => true])->lockForUpdate()->first();
        abort_unless(is_array($mapping) && $head && $head->code === $item && $head->ims_tax_rate !== null && $head->ims_pct_code === $mapping['pct']
            && self::rate($head->ims_tax_rate) === $mapping['rate'], 409, 'Exact reviewed payment mapping required.');
        $external = Crypt::decryptString($b->external_encrypted);
        $identity = new InvoiceIdentity((int) $company->id, (int) $b->branch_id, 'sandbox', 'fbr_pos', $external);
        abort_unless(hash_equals($b->identity_hash, $identity->key()), 409);
        abort_if(DB::table('connect_invoice_inbox')->where('identity_hash', $identity->key())->lockForUpdate()->first(['id']), 409);
        $gross = $native['amount'];
        $rate = (int) str_replace('.', '', $mapping['rate']);
        $div = 10000 + $rate;
        $net = intdiv($gross * 10000 + intdiv($div, 2), $div);
        $date = CarbonImmutable::parse($row->collected_at, (string) config('app.timezone'))->setTimezone('Asia/Karachi')->format('Y-m-d\TH:i:sP');
        $payload = ['schema_version' => self::VERSION, 'purpose' => $purpose, 'external_invoice_id' => $external, 'issued_at' => $date, 'currency' => 'PKR',
            'lines' => [['item_code' => $item, 'quantity' => '1.000', 'pct_code' => $mapping['pct'], 'tax_rate' => $mapping['rate'], 'line_total' => self::money($gross)]],
            'subtotal' => self::money($net), 'tax_amount' => self::money($gross - $net), 'invoice_total' => self::money($gross), 'payment_method' => $row->payment_method];
        $inbox = app(InvoiceInbox::class)->receive($identity, $payload, true);
        DB::table(self::table($purpose))->where('id', $source)->update(['connect_collection_intent_id' => $intent, 'collected_at' => $row->collected_at]);
        DB::table(self::TABLE)->where('id', $intent)->update(['state' => 'confirmed', 'source_id' => $source, 'inbox_id' => $inbox->id,
            'native_digest' => InvoiceIdentity::digest($native), 'updated_at' => now()]);
    }

    public static function replay(?string $intent, object $row): void
    {
        if ($intent !== null) {
            abort_unless(is_string($row->connect_collection_intent_id ?? null) && hash_equals($row->connect_collection_intent_id, $intent), 409);
        }
    }

    private static function native(object $b, object $r): ?array
    {
        $school = $b->purpose === self::SCHOOL;
        if ((int) $r->company_id !== (int) $b->company_id || (int) $r->branch_id !== (int) $b->branch_id
            || ! is_string($r->collected_at) || ! Str::isUuid($r->request_key) || ! hash_equals($b->request_hash, hash('sha256', strtolower($r->request_key)))
            || ! in_array($r->payment_method, ['cash', 'card'], true) || (int) $r->amount_paisa < 1 || (int) $r->amount_paisa > 9999999999
            || $r->balance_paisa === null || (int) $r->balance_paisa !== 0) {
            return null;
        }
        $route = json_decode((string) $r->fiscal_route_snapshot, true);
        if (! is_array($route) || ($route['version'] ?? null) !== ($school ? 1 : 2) || ($route['category'] ?? null) !== ($school ? 'school' : 'hospital')
            || ($route['source'] ?? null) !== ($school ? 'school_receipt' : 'hospital_payment') || ($route['company_id'] ?? null) !== (int) $b->company_id
            || ($route['route'] ?? null) !== 'ims' || ($route['eligible'] ?? null) !== true || ($route['environment'] ?? null) !== 'sandbox'
            || ($route['connection_mode'] ?? null) !== 'fiscal_device' || ($route['pos_id'] ?? null) !== $b->pos_id
            || ($route['adapter_version'] ?? null) !== 'standalone-fbr-pos-v2') {
            return null;
        }
        $parentId = $school ? $r->account_id : $r->invoice_id;
        if (! $school && ($route['invoice_id'] ?? null) !== (int) $parentId) {
            return null;
        }
        $parent = DB::table($school ? 'school_fee_accounts' : 'hospital_invoices')->where(['company_id' => $b->company_id, 'branch_id' => $b->branch_id, 'id' => $parentId])->lockForUpdate()->first();
        $gross = (int) $r->amount_paisa;
        if (! $parent || $gross !== (int) ($school ? $parent->payable_paisa : $parent->total_paisa)
            || ($school && ($gross !== (int) $r->paid_paisa || $gross !== (int) $r->payable_paisa || $gross !== (int) $parent->paid_paisa))) {
            return null;
        }
        $other = DB::table(self::table($b->purpose))->where('company_id', $b->company_id)->where($school ? 'account_id' : 'invoice_id', $parentId)->where('id', '!=', $r->id)->lockForUpdate()->first(['id']);
        if ($other) {
            return null;
        }
        $lines = json_decode((string) ($school ? $r->fee_lines : $parent->service_lines), true);
        $key = $school ? 'fee_head' : 'service_head';
        if (! is_array($lines) || ! array_is_list($lines) || count($lines) !== 1 || ! is_string($lines[0][$key] ?? null)
            || ($lines[0]['amount_paisa'] ?? null) !== $gross || ($school ? $r->fee_head : $parent->service_head) !== $lines[0][$key]) {
            return null;
        }
        if ($school) {
            $source = json_decode((string) $parent->fee_lines, true);
            if (! is_array($source) || count($source) !== 1 || ($source[0][$key] ?? null) !== $lines[0][$key] || ($source[0]['amount_paisa'] ?? null) !== $gross) {
                return null;
            }
        }

        return ['purpose' => $b->purpose, 'source' => (int) $r->id, 'parent' => (int) $parentId, 'company' => (int) $r->company_id, 'branch' => (int) $r->branch_id,
            'request' => $b->request_hash, 'route' => InvoiceIdentity::digest($route), 'code' => $lines[0][$key], 'amount' => $gross, 'date' => $r->collected_at, 'method' => $r->payment_method];
    }

    private static function money(int $p): string
    {
        return intdiv($p, 100).'.'.str_pad((string) ($p % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function rate(mixed $v): ?string
    {
        if (! is_scalar($v) || ! preg_match('/\A([0-9]{1,3})(?:\.([0-9]{1,2})0*)?\z/', (string) $v, $m)) {
            return null;
        }

        return (int) $m[1].'.'.str_pad($m[2] ?? '', 2, '0');
    }

    /** Native engine checks this before creating its first mirror. A lost saved mirror can never be recreated. */
    public static function mirrorAllowed(Company $company, string $purpose, object $source): bool
    {
        if (($source->connect_collection_intent_id ?? null) === null) {
            return ! Schema::hasTable(self::TABLE) || ! DB::table(self::TABLE)->where(['company_id' => $company->id, 'purpose' => $purpose, 'source_id' => $source->id])->exists();
        }
        if (! self::enabled()) {
            return false;
        }
        $b = DB::table(self::TABLE)->where(['id' => $source->connect_collection_intent_id, 'company_id' => $company->id, 'purpose' => $purpose,
            'source_id' => $source->id, 'branch_id' => $source->branch_id])->lockForUpdate()->first();
        if (! $b || $b->state !== 'confirmed' || $b->mirror_id !== null || $source->fbr_pos_transaction_id !== null) {
            return false;
        }
        $p = self::profile($company, (int) $b->branch_id, $purpose);
        $n = self::native($b, $source);

        return $p && $n && hash_equals($b->profile_hash, InvoiceIdentity::digest($p)) && hash_equals($b->native_digest, InvoiceIdentity::digest($n));
    }

    /** Called by the existing native engine inside its first mirror creation transaction. No additional mirror or send. */
    public static function linkMirror(object $source, FbrPosTransaction $bill): void
    {
        if (($id = $source->connect_collection_intent_id ?? null) === null) {
            return;
        }
        abort_unless(self::enabled() && DB::transactionLevel() > 0, 409);
        $b = DB::table(self::TABLE)->where('id', $id)->lockForUpdate()->first();
        $record = $b ? DB::table('connect_invoice_inbox')->where('id', $b->inbox_id)->lockForUpdate()->first() : null;
        $payload = $record ? FrozenInvoiceSource::read($record) : null;
        abort_unless($b && $b->mirror_id === null && $b->state === 'confirmed' && $payload && self::matchesBill($b, $bill, $payload), 409);
        $bill->forceFill(['connect_collection_intent_id' => $id])->save();
        DB::table(self::TABLE)->where('id', $id)->update(['mirror_id' => $bill->id, 'state' => 'bound', 'updated_at' => now()]);
    }

    private static function matchesBill(object $b, FbrPosTransaction $bill, array $p): bool
    {
        if (($p['schema_version'] ?? null) !== self::VERSION || ($p['purpose'] ?? null) !== $b->purpose || $bill->invoice_mode !== 'fbr'
            || $bill->transaction_type !== 'sale' || $bill->status !== 'completed' || (int) $bill->company_id !== (int) $b->company_id || (int) $bill->branch_id !== (int) $b->branch_id
            || $bill->invoice_number !== ($b->purpose === self::SCHOOL ? 'SF-' : 'HP-').$b->source_id || $bill->payment_method !== $p['payment_method']
            || self::decimal($bill->getRawOriginal('total_amount')) !== $p['invoice_total'] || self::decimal($bill->getRawOriginal('tax_amount')) !== $p['tax_amount']
            || self::decimal($bill->getRawOriginal('subtotal')) !== $p['subtotal'] || self::decimal($bill->getRawOriginal('discount_amount')) !== '0.00'
            || ! $bill->created_at || $bill->created_at->copy()->timezone('Asia/Karachi')->format('Y-m-d\TH:i:sP') !== $p['issued_at']
            || $bill->customer_name !== null || $bill->customer_phone !== null || $bill->customer_ntn !== null) {
            return false;
        }
        $items = DB::table('fbr_pos_transaction_items')->where('transaction_id', $bill->id)->orderBy('id')->lockForUpdate()->limit(2)->get();
        $line = $p['lines'][0] ?? [];
        $item = $items->first();

        return $items->count() === 1 && $item->item_name === ($b->purpose === self::SCHOOL ? 'School fee payment' : 'Hospital payment')
            && $item->hs_code === ($line['pct_code'] ?? null) && self::rate($item->tax_rate) === ($line['tax_rate'] ?? null)
            && self::decimal($item->total) === $p['invoice_total'] && self::decimal($item->tax_amount) === $p['tax_amount']
            && self::decimal($item->subtotal) === $p['subtotal'] && self::decimal($item->unit_price) === $p['subtotal']
            && self::decimal($item->discount) === '0.00' && self::decimal($item->item_discount) === '0.00' && (float) $item->quantity === 1.0
            && ((bool) $item->is_tax_exempt) === ($line['tax_rate'] === '0.00') && $item->uom === 'U';
    }

    private static function decimal(mixed $v): ?string
    {
        if (! is_scalar($v) || ! preg_match('/\A([0-9]{1,12})(?:\.([0-9]{1,2})0*)?\z/', (string) $v, $m)) {
            return null;
        }

        return (int) $m[1].'.'.str_pad($m[2] ?? '', 2, '0');
    }

    public static function owns(FbrPosTransaction $bill): bool
    {
        // The mark travels with the native mirror, independent of feature flags or an absent sidecar.
        if (! empty($bill->connect_collection_intent_id)) {
            return true;
        }
        if (! $bill->exists || ! Schema::hasTable(self::TABLE)) {
            return false;
        }

        return DB::table(self::TABLE)->where('mirror_id', $bill->id)->exists();
    }

    /** Apply inside ordinary retry selectors, including atomic claim UPDATEs. */
    public static function excludeBound(\Illuminate\Database\Eloquent\Builder $query): void
    {
        if (Schema::hasColumn('fbr_pos_transactions', 'connect_collection_intent_id')) {
            $query->whereNull('fbr_pos_transactions.connect_collection_intent_id');
        }
        if (Schema::hasTable(self::TABLE)) {
            $query->whereNotExists(fn ($b) => $b->selectRaw('1')->from(self::TABLE.' as cb')
                ->whereColumn('cb.mirror_id', 'fbr_pos_transactions.id'));
        }
    }

    private static function bound(FbrPosTransaction $bill): ?object
    {
        if (empty($bill->connect_collection_intent_id) || ! Schema::hasTable(self::TABLE)) {
            return null;
        }

        return DB::table(self::TABLE)->where(['id' => $bill->connect_collection_intent_id, 'company_id' => $bill->company_id, 'branch_id' => $bill->branch_id,
            'mirror_id' => $bill->id, 'state' => 'bound'])->lockForUpdate()->first();
    }

    public static function reviewedProofId(FbrPosTransaction $bill): ?int
    {
        $b = self::bound($bill);

        return $b ? (int) $b->proof_id : null;
    }

    public static function matchesOriginalDevice(FbrPosTransaction $bill, ?string $deviceUid): bool
    {
        $b = self::bound($bill);
        if (! $b || ! $deviceUid || $b->device_uid !== $deviceUid
            || ($bill->fbr_pos_id_snapshot !== null && $bill->fbr_pos_id_snapshot !== $b->pos_id)
            || ($bill->fbr_requested_environment_snapshot !== null && $bill->fbr_requested_environment_snapshot !== 'sandbox')
            || ($bill->fbr_device_uid_snapshot !== null && $bill->fbr_device_uid_snapshot !== $b->device_uid)) {
            return false;
        }
        $receipt = DB::table(self::table($b->purpose))->where(['id' => $b->source_id, 'company_id' => $b->company_id, 'branch_id' => $b->branch_id,
            'connect_collection_intent_id' => $b->id, 'fbr_pos_transaction_id' => $bill->id])->lockForUpdate()->first();
        $record = DB::table('connect_invoice_inbox')->where(['id' => $b->inbox_id, 'identity_hash' => $b->identity_hash, 'company_id' => $b->company_id,
            'branch_id' => $b->branch_id, 'environment' => 'sandbox', 'service' => 'fbr_pos', 'dispatch_intended' => true])->lockForUpdate()->first();
        $payload = $record ? FrozenInvoiceSource::read($record) : null;
        $n = $receipt ? self::native($b, $receipt) : null;

        return $payload && $n && hash_equals($b->native_digest, InvoiceIdentity::digest($n)) && self::matchesBill($b, $bill, $payload);
    }

    public static function canClaim(Company $company, FbrPosTransaction $bill, ?string $deviceUid): bool
    {
        $b = self::bound($bill);
        if (! $b || ! self::enabled() || (int) $b->company_id !== (int) $company->id || ! self::matchesOriginalDevice($bill, $deviceUid)) {
            return false;
        }
        $p = self::profile($company, (int) $b->branch_id, $b->purpose);

        return $p && hash_equals($b->profile_hash, InvoiceIdentity::digest($p))
            && DB::table('connect_api_grants')->where(['id' => $b->grant_id, 'company_id' => $b->company_id, 'branch_id' => $b->branch_id,
                'service' => 'fbr_pos', 'environment' => 'sandbox', 'generation' => $b->generation])->whereNotNull('token_hash')->lockForUpdate()->first(['id'])
            && ! DB::table(FbrPosSubmissionEvidenceService::TABLE)->where('transaction_id', $bill->id)->lockForUpdate()->first(['id']);
    }

    public static function permitsFiscalNumber(FbrPosTransaction $bill, string $number): bool
    {
        $b = self::bound($bill);
        if (! $b || FbrPosFiscalResult::number($number) !== $number || ! str_starts_with($number, $b->pos_id) || $number === $b->pos_id) {
            return false;
        }
        $record = DB::table('connect_invoice_inbox')->where('id', $b->inbox_id)->first();
        $p = $record ? FrozenInvoiceSource::read($record) : null;
        $r = DB::table(self::table($b->purpose))->where(['id' => $b->source_id, 'company_id' => $b->company_id])->first(['request_key']);
        if (! $p || ! $r) {
            return false;
        }
        $fold = static fn ($s) => strtoupper(preg_replace('/[^a-z0-9]/i', '', (string) $s));
        foreach ([$p['external_invoice_id'], $r->request_key, $bill->invoice_number, $bill->id, $b->source_id, $b->id, $record->reference, $b->pos_id] as $foreign) {
            if ($fold($foreign) === $fold($number)) {
                return false;
            }
        }

        return ! DB::table('fbr_pos_transactions')->where('id', '!=', $bill->id)->where('fbr_invoice_number', $number)
            ->where('fbr_requested_environment_snapshot', 'sandbox')->where('fbr_pos_id_snapshot', $b->pos_id)->exists();
    }

    private static function fiscalKey(object $b, string $number): string
    {
        return hash('sha256', 'sandbox/'.$b->pos_id.'/'.strtoupper($number));
    }

    /** The original authenticated callback owns this positive evidence. All reads require its durable unique reservation. */
    public static function reserveAcknowledgement(FbrPosTransaction $bill, string $number): bool
    {
        if (DB::transactionLevel() < 1 || ! self::permitsFiscalNumber($bill, $number) || ! ($b = self::bound($bill))) {
            return false;
        }
        $hash = self::fiscalKey($b, $number);
        if ($b->fiscal_identity_hash !== null) {
            return hash_equals($b->fiscal_identity_hash, $hash);
        }
        try {
            return DB::transaction(fn () => DB::table(self::TABLE)->where('id', $b->id)->whereNull('fiscal_identity_hash')
                ->update(['fiscal_identity_hash' => $hash, 'updated_at' => now()]) === 1);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            return false;
        }
    }

    /** Protect native copy-back as well, including a repaired or cross-linked mutable native pointer. */
    public static function hasAcknowledgement(FbrPosTransaction $bill, string $number): bool
    {
        $b = self::bound($bill);
        return $b && is_string($b->fiscal_identity_hash)
            && hash_equals($b->fiscal_identity_hash, self::fiscalKey($b, $number))
            && self::permitsFiscalNumber($bill, $number);
    }

    /** Return true for a protected source or mirror even when evidence is incomplete.
     * Native callers may use their existing copyback only for an unrelated ordinary receipt.
     */
    public static function copyIfBound(string $purpose, int $sourceId, FbrPosTransaction $bill): bool
    {
        $source = DB::table(self::table($purpose))->where(['id' => $sourceId, 'company_id' => $bill->company_id]);
        $row = $source->first();
        if (! $row) {
            return true;
        }
        if (empty($row->connect_collection_intent_id) && ! self::owns($bill)
            && (! Schema::hasTable(self::TABLE) || ! DB::table(self::TABLE)->where(['company_id' => $bill->company_id, 'purpose' => $purpose, 'source_id' => $sourceId])->exists())) {
            return false;
        }

        return DB::transaction(function () use ($bill, $purpose, $sourceId, $source) {
            Company::withoutGlobalScopes()->whereKey($bill->company_id)->lockForUpdate()->first(['id']);
            $r = (clone $source)->lockForUpdate()->first();
            $current = FbrPosTransaction::withoutGlobalScopes()->whereKey($bill->id)->where('company_id', $bill->company_id)->lockForUpdate()->first();
            $b = $current ? self::bound($current) : null;
            if (! $r || ! $b || $b->purpose !== $purpose || (int) $b->source_id !== $sourceId || $r->connect_collection_intent_id !== $b->id
                || (int) $r->fbr_pos_transaction_id !== (int) $current->id || ! self::matchesOriginalDevice($current, $b->device_uid)) {
                return true;
            }
            $original = DB::table('connect_invoice_inbox')->where('id', $b->inbox_id)->lockForUpdate()->first();
            $out = $original ? self::status($original) : null;
            if (($out['status'] ?? null) === 'ims_local_accepted') {
                $source->update(['collected_at' => $r->collected_at, 'fbr_status' => 'submitted', 'fbr_invoice_number' => $out['fiscal_number'], 'fbr_qr_payload' => $out['qr_payload'],
                    'fbr_response_code' => '100', 'fbr_error_message' => null, 'updated_at' => now()]);
            } elseif ($r->fbr_invoice_number === null && $r->fbr_qr_payload === null) {
                if (($out['status'] ?? null) === 'ims_rejected') {
                    $source->update(['collected_at' => $r->collected_at, 'fbr_status' => 'failed', 'fbr_response_code' => $out['response_code'], 'fbr_error_message' => null, 'updated_at' => now()]);
                } elseif (in_array($current->fbr_status, ['queued', 'pending', 'processing', 'verification_pending'], true)) {
                    $source->update(['collected_at' => $r->collected_at, 'fbr_status' => $current->fbr_status, 'fbr_response_code' => null, 'fbr_error_message' => null, 'updated_at' => now()]);
                }
            }
            return true;
        }, 3);
    }

    public static function reserved(InvoiceIdentity $identity): bool
    {
        return Schema::hasTable(self::TABLE) && DB::table(self::TABLE)->where('identity_hash', $identity->key())->lockForUpdate()->first(['id']) !== null;
    }

    public static function status(object $record): array
    {
        $pending = ['status' => 'verification_pending', 'fiscal_number' => null, 'qr_payload' => null, 'central_verification' => 'unknown'];
        if (! Schema::hasTable(self::TABLE)) {
            return $pending;
        }
        $b = DB::table(self::TABLE)->where(['inbox_id' => $record->id, 'company_id' => $record->company_id, 'branch_id' => $record->branch_id,
            'identity_hash' => $record->identity_hash, 'state' => 'bound'])->first();
        $bill = $b ? FbrPosTransaction::withoutGlobalScopes()->whereKey($b->mirror_id)->first() : null;
        if (! $bill || ! self::matchesOriginalDevice($bill, $b->device_uid) || $bill->fbr_pos_id_snapshot !== $b->pos_id
            || $bill->fbr_device_uid_snapshot !== $b->device_uid || $bill->fbr_requested_environment_snapshot !== 'sandbox') {
            return $pending;
        }
        $e = DB::table(FbrPosSubmissionEvidenceService::TABLE)->where(['company_id' => $b->company_id, 'transaction_id' => $bill->id])->first();
        if (! $e || (int) $e->reviewed_device_proof_id !== (int) $b->proof_id || ! $e->callback_at || ! $e->submission_claim_hash
            || ! hash_equals((string) $e->pos_id_fingerprint, hash('sha256', $b->pos_id)) || ! $e->response_hash
            || (int) $e->dispatch_count !== 1 || $e->requested_environment !== 'sandbox'
            || $e->channel !== 'local_fiscal_device' || $e->endpoint_class !== 'local_fbr_ims' || $e->device_uid !== $b->device_uid) {
            return $pending;
        }
        $out = app(LabImsAcknowledgement::class)->lookup((int) $b->company_id, (int) $b->branch_id, (int) $bill->id, $bill->invoice_number, 'sandbox');

        if ($out['status'] === 'ims_rejected' && $bill->fbr_status === 'failed' && empty($bill->fbr_invoice_number)
            && $b->fiscal_identity_hash === null && $e->result_state === 'rejected' && $e->fiscal_number_fingerprint === null
            && $out['response_code'] !== null && $out['response_code'] !== '100' && $out['response_code'] === $bill->fbr_response_code) {
            return $out;
        }

        return $out['status'] === 'ims_local_accepted' && $bill->fbr_response_code === '100' && is_string($b->fiscal_identity_hash) && hash_equals($b->fiscal_identity_hash, self::fiscalKey($b, (string) $out['fiscal_number'])) && self::permitsFiscalNumber($bill, (string) $out['fiscal_number'])
            ? array_replace($out, ['central_verification' => 'unknown']) : $pending;
    }

    public static function deviceFor(object $record): ?string
    {
        if (! Schema::hasTable(self::TABLE)) {
            return null;
        }
        $b = DB::table(self::TABLE)->where(['inbox_id' => $record->id, 'identity_hash' => $record->identity_hash, 'company_id' => $record->company_id,
            'branch_id' => $record->branch_id, 'state' => 'bound'])->first();
        $bill = $b ? FbrPosTransaction::withoutGlobalScopes()->find($b->mirror_id) : null;

        return $bill && self::matchesOriginalDevice($bill, $b->device_uid) ? $b->device_uid : null;
    }

    public static function isPayload(array $source): bool
    {
        return ($source['schema_version'] ?? null) === self::VERSION;
    }
}
