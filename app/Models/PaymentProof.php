<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class PaymentProof extends Model
{
    protected static function booted(): void
    {
        static::saving([\App\Services\TaxNestConnect\BankTransferClaim::class, 'proof']);
    }

    protected $fillable = [
        'company_id',
        'amount',
        'payment_method',
        'auto_access_until',
        'reference',
        'payment_date',
        'proof_path',
        'status',
        'pricing_plan_id',
        'billing_cycle',
        // Add-on lanes (Aug 2026): 'subscription' (default), 'extra_branch'
        // + kitne slots maange gaye, ya 'pos_addon' + kaun se feature codes.
        'request_type',
        'extra_branch_qty',
        'addon_codes',
        'addon_quote_snapshot',
        'subscription_id',
        'notes',
        'verified_by',
        'verified_at',
        'reject_reason',
        'file_pruned_at',
        'distributor_quote_snapshot',
        'distributor_net_amount',
        'franchise_id_at_verification', 'franchise_rate_at_verification', 'franchise_attribution_conflict',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'payment_date' => 'date',
        'auto_access_until' => 'datetime',
        'verified_at' => 'datetime',
        'file_pruned_at' => 'datetime',
        'extra_branch_qty' => 'integer',
        'addon_quote_snapshot' => 'array',
        'distributor_quote_snapshot' => 'array',
        'distributor_net_amount' => 'decimal:2',
        'franchise_rate_at_verification' => 'decimal:2',
        'franchise_attribution_conflict' => 'boolean',
    ];

    /** Add-ons retain their existing independent fulfilment paths. */
    public const ADDON_KINDS = ['extra_branch', 'pos_addon', 'ai_pages'];

    public const CONNECT_PURCHASE = 'connect_purchase';

    public const HISTORICAL_DISCOUNT_ORIGIN = 'history_discount';

    public function isDocumentarySettlement(): bool
    {
        return in_array($this->admin_settlement_origin, ['allocated', self::HISTORICAL_DISCOUNT_ORIGIN], true);
    }

    /** hasColumn() per call = DB round trip; per-request memo. */
    private static ?bool $kindColumn = null;

    private static ?bool $addonCodesColumn = null;

    private static ?bool $addonQuoteSnapshotColumn = null;

    public static function kindColumnExists(): bool
    {
        if (self::$kindColumn === null) {
            try {
                self::$kindColumn = Schema::hasColumn('payment_proofs', 'request_type');
            } catch (\Throwable $e) {
                self::$kindColumn = false;
            }
        }

        return self::$kindColumn;
    }

    public static function addonCodesColumnExists(): bool
    {
        if (self::$addonCodesColumn === null) {
            try {
                self::$addonCodesColumn = self::kindColumnExists()
                    && Schema::hasColumn('payment_proofs', 'addon_codes');
            } catch (\Throwable $e) {
                self::$addonCodesColumn = false;
            }
        }

        return self::$addonCodesColumn;
    }

    public static function addonQuoteSnapshotColumnExists(): bool
    {
        if (self::$addonQuoteSnapshotColumn === null) {
            try {
                self::$addonQuoteSnapshotColumn = self::addonCodesColumnExists()
                    && Schema::hasColumn('payment_proofs', 'addon_quote_snapshot');
            } catch (\Throwable $e) {
                self::$addonQuoteSnapshotColumn = false;
            }
        }

        return self::$addonQuoteSnapshotColumn;
    }

    /** Legacy and otherwise unclassified request types remain subscription proofs. */
    public function kind(): string
    {
        // The persisted row already carries its kind. A process-wide schema
        // memo can be stale after an isolated test drops/recreates the table.
        if ($this->isConnectPurchase() || in_array($this->request_type, self::ADDON_KINDS, true)) {
            return $this->request_type;
        }

        return 'subscription';
    }

    public function isConnectPurchase(): bool
    {
        return $this->request_type === self::CONNECT_PURCHASE;
    }

    public function isExtraBranch(): bool
    {
        return $this->kind() === 'extra_branch';
    }

    public function isPosAddon(): bool
    {
        return $this->kind() === 'pos_addon';
    }

    /** AI Reader page top-up (Digital Invoice, Sep 2026). */
    public function isAiPages(): bool
    {
        return $this->kind() === 'ai_pages';
    }

    /**
     * Pages requested on an ai_pages proof, validated against the server pack
     * list so an edited snapshot can never credit an arbitrary number.
     */
    public function aiPagesRequested(): int
    {
        if (!$this->isAiPages() || !self::addonQuoteSnapshotColumnExists()
            || !is_array($this->addon_quote_snapshot)) {
            return 0;
        }

        $pages = (int) ($this->addon_quote_snapshot['pages'] ?? 0);

        return array_key_exists($pages, \App\Services\AiPageCreditService::PACKS) ? $pages : 0;
    }

    public function aiPagesQuotedPrice(): float
    {
        return round((float) ($this->addon_quote_snapshot['price'] ?? $this->amount), 2);
    }

    /** Feature codes requested on a pos_addon proof (JSON column → clean list). */
    public function addonCodeList(): array
    {
        if (!$this->isPosAddon()) {
            return [];
        }

        $decoded = json_decode((string) $this->addon_codes, true);
        if (!is_array($decoded)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            $decoded,
            fn ($code) => is_string($code) && isset(\App\Services\PosAddonPricingService::definitions()[$code])
        )));
    }

    /**
     * Server quote captured when the shop submitted this add-on proof.
     * Old rows intentionally return null and use the legacy live-quote path.
     */
    public function addonQuoteSnapshot(): ?array
    {
        if (!$this->isPosAddon() || !self::addonQuoteSnapshotColumnExists()
            || !is_array($this->addon_quote_snapshot)) {
            return null;
        }

        $snapshot = $this->addon_quote_snapshot;
        $cycle = \App\Services\PosAddonPricingService::normalizeCycle($snapshot['cycle'] ?? null);
        $codes = array_values(array_unique(array_filter(
            $snapshot['codes'] ?? [],
            fn ($code) => is_string($code) && isset(\App\Services\PosAddonPricingService::definitions()[$code])
        )));
        $lines = is_array($snapshot['lines'] ?? null) ? $snapshot['lines'] : [];
        $safeLines = [];
        foreach ($codes as $code) {
            if (!array_key_exists($code, $lines) || !is_numeric($lines[$code])) {
                return null;
            }
            $safeLines[$code] = max(0, (int) round((float) $lines[$code]));
        }

        $total = array_sum($safeLines);
        if (empty($codes) || !isset($snapshot['total']) || !is_numeric($snapshot['total'])
            || $total !== (int) round((float) $snapshot['total'])
            || !isset($snapshot['months'], $snapshot['until'])
            || (int) $snapshot['months'] < 1
            || !is_string($snapshot['until'])
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $snapshot['until'])) {
            return null;
        }

        $snapshot['cycle'] = $cycle;
        $snapshot['codes'] = $codes;
        $snapshot['lines'] = $safeLines;
        $snapshot['total'] = $total;
        $snapshot['months'] = (int) $snapshot['months'];

        return $snapshot;
    }

    /**
     * Package/renewal proofs only. Har wo jagah jahan "pending proof" ka matlab
     * "renewal review mein hai" hai (lock modal, expiry popup, one-pending rule)
     * ko is scope se guzarna chahiye — warna ek add-on request renewal ka
     * form chhupa deti hai.
     */
    public function scopeSubscriptionKind(Builder $q): Builder
    {
        if (!self::kindColumnExists()) {
            return $q;
        }

        return $q->where(function ($w) {
            $w->whereNull('request_type')->orWhereNotIn('request_type', [...self::ADDON_KINDS, self::CONNECT_PURCHASE]);
        });
    }

    public function scopeWithoutConnectPurchase(Builder $q): Builder
    {
        // The review query may run against a legacy or freshly migrated
        // connection. Do not seed the process-wide add-on schema memo here.
        $model = $q->getModel();
        if (! $model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), 'request_type')) {
            return $q;
        }

        return $q->where(fn (Builder $w) => $w
            ->whereNull('request_type')->orWhere('request_type', '<>', self::CONNECT_PURCHASE));
    }

    public function scopeExtraBranchKind(Builder $q): Builder
    {
        if (!self::kindColumnExists()) {
            // Column abhi migrate nahi hua — koi extra-branch row ho hi nahi sakti.
            return $q->whereRaw('1 = 0');
        }

        return $q->where('request_type', 'extra_branch');
    }

    public function scopePosAddonKind(Builder $q): Builder
    {
        if (!self::addonCodesColumnExists()) {
            // Lane abhi migrate nahi hui — koi pos_addon row ho hi nahi sakti.
            return $q->whereRaw('1 = 0');
        }

        return $q->where('request_type', 'pos_addon');
    }

    public function scopeAiPagesKind(Builder $q): Builder
    {
        if (!self::addonQuoteSnapshotColumnExists()) {
            return $q->whereRaw('1 = 0');
        }

        return $q->where('request_type', 'ai_pages');
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function pricingPlan()
    {
        return $this->belongsTo(PricingPlan::class);
    }
}
