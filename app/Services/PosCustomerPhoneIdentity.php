<?php

namespace App\Services;

use App\Exceptions\PosQueuedContactReconciliation;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\FbrPosTransaction;
use App\Models\PosCustomer;
use App\Models\PosTransaction;
use App\Models\RestaurantOrder;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class PosCustomerPhoneIdentity
{
    public static function canonical(?string $phone): string
    {
        return PkPhone::normalize($phone) ?? preg_replace('/\D+/', '', (string) $phone);
    }

    /**
     * Validate a new explicit selection without resolving or changing identity.
     * Pass only a server-loaded snapshot whose saved contact the caller keeps.
     */
    public static function assertSelectionPhone(int $companyId, ?int $customerId, mixed $phone, ?object $saved = null, ?\DateTimeInterface $queuedAt = null): void
    {
        if ($customerId === null) {
            return;
        }

        if ($saved !== null && (int) ($saved->company_id ?? 0) === $companyId
            && (int) ($saved->customer_id ?? 0) === $customerId) {
            return;
        }

        $customer = PosCustomer::where('company_id', $companyId)->find($customerId);
        // A picker can remain open while another counter disables the row.
        // Preserve the existing rules for saved snapshots and queued receipts.
        if (!$customer || ($queuedAt === null && !self::activeProfile($customer))) {
            throw ValidationException::withMessages(['customer_id' => __('pos.customer_contact_changed')]);
        }

        $selectedPhone = self::canonical($customer->phone);
        $requestPhone = self::canonical(is_string($phone) || is_int($phone) ? (string) $phone : null);
        if ($selectedPhone !== '' && $requestPhone !== '' && $selectedPhone !== $requestPhone) {
            if ($queuedAt !== null) {
                if (self::phoneProvenAtQueueTime($customer, $requestPhone, $selectedPhone, $queuedAt)) {
                    return;
                }

                throw PosQueuedContactReconciliation::withMessages([
                    'customer_phone' => __('pos.customer_contact_changed'),
                ]);
            }
            throw ValidationException::withMessages(['customer_phone' => __('pos.customer_contact_changed')]);
        }
    }

    private static function phoneProvenAtQueueTime(PosCustomer $customer, string $phone, string $current, \DateTimeInterface $queuedAt): bool
    {
        // Client time alone is never evidence. The existing bounded queue
        // timestamp must line up with a complete, server-authored chain for the
        // SAME company and selected customer. Never use a phone to reassign a bill.
        if (!Schema::hasTable('audit_logs')) {
            return false;
        }
        $other = PosCustomer::where('company_id', $customer->company_id)->whereKeyNot($customer->id);
        self::constrain($other, 'phone', $phone, false);
        if ($other->exists()) {
            return false;
        }

        $changes = AuditLog::query()->where('company_id', $customer->company_id)
            ->where('entity_type', 'PosCustomer')->where('entity_id', $customer->id)
            ->where('action', 'pos_customer_contact_changed')
            ->where('created_at', '>=', $queuedAt)->orderBy('created_at')->orderBy('id')->limit(101)
            ->get(['id', 'old_values', 'new_values', 'created_at']);
        if ($changes->isEmpty() || $changes->count() > 100 || !$changes->first()->created_at->gt($queuedAt)) {
            return false;
        }
        foreach ($changes as $change) {
            $before = (array) $change->old_values;
            $after = (array) $change->new_values;
            if (!array_key_exists('phone', $before) || !array_key_exists('phone', $after)
                || self::canonical($before['phone']) !== $phone) {
                return false;
            }
            $phone = self::canonical($after['phone']);
        }

        return $phone === $current;
    }

    /** Exact compatible identities; a foreign number sharing a suffix is different. */
    public static function variants(string $phone): array
    {
        $canonical = self::canonical($phone);
        $digits = preg_replace('/\D+/', '', $phone);
        $variants = [$digits, $canonical, '00'.$canonical];
        if (str_starts_with($canonical, '92')) {
            $national = substr($canonical, 2);
            $variants = array_merge($variants, ['0'.$national, $national, '920'.$national, '00920'.$national]);
        }
        return array_values(array_unique(array_filter($variants, fn ($v) => $v !== '')));
    }

    public static function searchDigits(string $term): string
    {
        return preg_match('/^[0-9+().\s-]+$/uD', trim($term)) ? preg_replace('/\D+/', '', $term) : '';
    }

    /** Only new writes and exact resolution need a complete number. Keep partial search separate. */
    public static function completeCheckoutPhone(string $phone): bool
    {
        $digits = self::searchDigits($phone);
        if (strlen($digits) < 10 || strlen($digits) > 15) {
            return false;
        }
        $number = PkPhone::normalize($phone);
        return $number !== null && (!str_starts_with($number, '923') || strlen($number) === 12);
    }

    /** Bound SQL, portable across the supported MySQL/MariaDB/SQLite drivers. */
    public static function constrain($query, string $column, string $term, bool $partial = true): void
    {
        if (!preg_match('/^[a-z_][a-z0-9_]*(?:\.[a-z_][a-z0-9_]*)?$/D', $column)) throw new \InvalidArgumentException('Invalid phone column');
        $expression = "COALESCE($column,'')";
        foreach (['-', ' ', '(', ')', '+', '.', "\t", "\n", "\r"] as $separator) {
            // Column names are internal allowlisted identifiers; separators are constants.
            $expression = "REPLACE($expression,'$separator','')";
        }
        $digits = self::searchDigits($term);
        if ($digits === '') { $query->whereRaw('1=0'); return; }
        if (PkPhone::normalize($term) !== null) {
            $variants = self::variants($term);
            $query->whereRaw($expression.' IN ('.implode(',', array_fill(0, count($variants), '?')).')', $variants);
        } elseif ($partial && strlen($digits) >= 3) {
            $query->whereRaw($expression.' LIKE ?', ['%'.$digits.'%']);
        } else {
            $query->whereRaw($expression.' = ?', [$digits]);
        }
    }

    public static function exactMatches(int $companyId, ?string $phone): \Illuminate\Database\Eloquent\Collection
    {
        $query = PosCustomer::where('company_id', $companyId);
        self::constrain($query, 'phone', (string) $phone, false);

        return $query->orderBy('id')->limit(2)->get();
    }

    public static function activeProfile(PosCustomer $customer): bool
    {
        return !array_key_exists('is_active', $customer->getAttributes()) || (bool) $customer->is_active;
    }

    /** A settled restaurant order with a linked POS bill represents one visit, not two. */
    public static function unlinkedCompletedOrders(int $companyId)
    {
        $orders = RestaurantOrder::where('company_id', $companyId)->where('status', 'completed');
        if (Schema::hasColumn('restaurant_orders', 'pos_transaction_id')) {
            $orders->whereNull('pos_transaction_id');
        }
        return $orders;
    }

    /**
     * Exact, company-scoped checkout choices. Never choose by name, first row or
     * last digits. Inactive owners block creation but are never selectable.
     * Unlike automatic lookup (which only needs to detect a second owner), the
     * cashier must be able to choose the third or later matching active owner.
     */
    public static function checkoutChoices(int $companyId, string $phone, bool $fbr): array
    {
        $query = PosCustomer::where('company_id', $companyId);
        self::constrain($query, 'phone', $phone, false);
        $owners = $query->orderBy('id')->get();
        if ($owners->isEmpty()) {
            return ['status' => 'available', 'matches' => []];
        }
        $active = $owners->filter(fn ($owner) => self::activeProfile($owner));
        if ($active->isEmpty()) {
            return ['status' => 'inactive', 'matches' => []];
        }

        // Same completed-order scopes as the respective POS customer lookups,
        // aggregated by ID so shared phone numbers never pool their histories.
        $counts = static fn ($rows) => $rows->whereIn('customer_id', $active->modelKeys())
            ->selectRaw('customer_id, COUNT(*) as visits')->groupBy('customer_id')
            ->pluck('visits', 'customer_id');
        $model = $fbr ? FbrPosTransaction::class : PosTransaction::class;
        $bills = $counts($model::where('company_id', $companyId)->where('status', 'completed'));
        $orders = $fbr ? [] : $counts(self::unlinkedCompletedOrders($companyId));

        return [
            'status' => $owners->count() === 1 ? 'matched' : 'ambiguous',
            'matches' => $active->values()->map(fn (PosCustomer $owner) => [
                ...$owner->only(['id', 'name', 'phone', 'address']),
                'total_orders' => (int) ($bills[$owner->id] ?? 0) + (int) ($orders[$owner->id] ?? 0),
            ])->all(),
        ];
    }

    /** Keep inactive owners in the ambiguity check. Older schemas lack the flag. */
    public static function automaticMatchBlock(\Illuminate\Database\Eloquent\Collection $matches): ?string
    {
        if ($matches->count() > 1) {
            return 'ambiguous';
        }
        $customer = $matches->first();
        if ($customer && !self::activeProfile($customer)) {
            return 'inactive';
        }

        return null;
    }

    /** Selectable rows only. Ownership checks must still include inactive profiles. */
    public static function selectableCustomers(int $companyId)
    {
        $query = PosCustomer::where('company_id', $companyId);
        if (Schema::hasColumn('pos_customers', 'is_active')) {
            $query->where('is_active', true);
        }
        return $query;
    }

    public static function phoneSuggestions(int $companyId, string $phone): \Illuminate\Database\Eloquent\Collection
    {
        $query = self::selectableCustomers($companyId);
        self::constrain($query, 'phone', $phone);

        return $query->limit(5)->get(['id', 'name', 'phone', 'address']);
    }

    /** Search by a complete phone first. Names and partial numbers are suggestions. */
    public static function checkoutSearch(int $companyId, string $term, array $columns): array
    {
        $digits = self::searchDigits($term);
        $fullPhone = $digits !== '' && PkPhone::normalize($term) !== null;
        $query = self::selectableCustomers($companyId);
        if ($fullPhone) {
            self::constrain($query, 'phone', $term, false);
        } else {
            $query->where(function ($suggestions) use ($term, $digits) {
                $suggestions->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($term).'%']);
                if (strlen($digits) >= 3) {
                    $suggestions->orWhere(fn ($phone) => self::constrain($phone, 'phone', $term));
                }
            });
        }

        return [
            $query->orderBy('id')->limit(8)->get($columns),
            $fullPhone && self::exactMatches($companyId, $term)->count() > 1,
        ];
    }

    public static function historyKey(?string $phone): string
    {
        return self::searchDigits((string) $phone) === '' ? '' : self::canonical($phone);
    }

    /** One company's profiles, including inactive ones. Never guess between shared numbers. */
    public static function uniquePhoneOwners(iterable $profiles): array
    {
        $owners = [];
        foreach ($profiles as $profile) {
            $key = self::historyKey($profile->phone);
            if ($key === '') continue;
            $owners[$key] = array_key_exists($key, $owners) ? null : (int) $profile->id;
        }

        return $owners;
    }

    public static function uniquelyIdentifies(PosCustomer $customer): bool
    {
        if (!$customer->phone) {
            return false;
        }

        $matches = self::exactMatches((int) $customer->company_id, $customer->phone);

        return $matches->count() === 1 && (int) $matches->first()->id === (int) $customer->id;
    }

    /** A save from checkout selects an exact profile or creates a new one. */
    public static function findOrCreateAtCheckout(int $companyId, string $phone, array $attributes): array
    {
        return DB::transaction(function () use ($companyId, $phone, $attributes): array {
            Company::whereKey($companyId)->lockForUpdate()->firstOrFail();
            $matches = self::exactMatches($companyId, $phone);
            $blocked = self::automaticMatchBlock($matches);
            if ($blocked === 'ambiguous') {
                return ['success' => false, 'message' => __('pos.customer_phone_ambiguous')];
            }
            if ($blocked === 'inactive') {
                return ['success' => false, 'inactive' => true, 'message' => __('pos.receipt_customer').' · '.__('pos.inactive_word')];
            }
            if ($existing = $matches->first()) {
                return ['success' => true, 'customer' => $existing, 'existing' => true];
            }

            return ['success' => true, 'customer' => PosCustomer::create([
                'company_id' => $companyId,
                'name' => trim((string) ($attributes['name'] ?? '')) ?: $phone,
                'phone' => $phone,
                'email' => $attributes['email'] ?? null,
                'address' => $attributes['address'] ?? null,
                'type' => 'unregistered',
            ])];
        }, 3);
    }

    /** Explicit edits on the PRA and FBR customer management screens. */
    public static function updateProfile(PosCustomer $customer, array $attributes, int $actorId): void
    {
        if (!array_key_exists('phone', $attributes)) {
            $customer->update($attributes);
            return;
        }

        $companyId = (int) $customer->company_id;
        $phone = trim((string) $attributes['phone']);
        $locks = [];
        try {
            if ($phone !== '') {
                foreach (self::creationLockKeys($companyId, $phone) as $key) {
                    $lock = Cache::lock($key, 60);
                    $lock->block(3);
                    $locks[] = $lock;
                }
            }
            DB::transaction(function () use ($customer, $attributes, $companyId, $phone, $actorId): void {
                Company::whereKey($companyId)->lockForUpdate()->firstOrFail();
                $current = PosCustomer::where('company_id', $companyId)->lockForUpdate()->findOrFail($customer->id);
                $oldPhone = trim((string) $current->phone);
                if ($phone === $oldPhone) {
                    unset($attributes['phone']);
                    $current->update($attributes);
                    return;
                }
                if ($oldPhone !== trim((string) $customer->phone)) {
                    throw ValidationException::withMessages(['phone' => __('pos.customer_contact_changed')]);
                }
                if ($phone !== '') {
                    $digits = self::searchDigits($phone);
                    if (strlen($digits) < 10 || strlen($digits) > 15) {
                        throw ValidationException::withMessages(['phone' => __('pos.customer_contact_invalid')]);
                    }
                    $conflict = PosCustomer::where('company_id', $companyId)->whereKeyNot($customer->id);
                    self::constrain($conflict, 'phone', $phone, false);
                    if ($conflict->exists()) {
                        throw ValidationException::withMessages(['phone' => __('pos.customer_contact_duplicate')]);
                    }
                }
                $before = $current->only(['name', 'phone']);
                $attributes['phone'] = $phone === '' ? null : $phone;
                $current->update($attributes);
                AuditLogService::log('pos_customer_contact_changed', 'PosCustomer', $current->id,
                    $before, $current->only(['name', 'phone']), $companyId, $actorId);
            }, 3);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['phone' => __('pos.customer_contact_changed')]);
        } finally {
            foreach (array_reverse($locks) as $lock) {
                $lock->release();
            }
        }
    }

    /** Match the existing customer-create mutex for equivalent typed formats. */
    public static function creationLockKeys(int|string $companyId, string $phone): array
    {
        $variants = self::variants($phone);
        $keys = array_map(fn ($number) => 'poscust:'.$companyId.':'.$number, array_unique($variants));
        sort($keys, SORT_STRING);
        return $keys;
    }
}
