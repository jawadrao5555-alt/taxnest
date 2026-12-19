<?php

namespace App\Services;

use App\Models\Company;
use App\Models\DistributionStockMovement;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\Exception\MathException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class DistributionStockLedger
{
    public function record(User $actor, int $warehouseId, int $unitId, string $quantity, string $requestKey): DistributionStockMovement
    {
        $companyId = $this->activeAdministratorCompanyId($actor);
        $requestKey = $this->normalizedRequestKey($requestKey);
        $quantity = $this->exactQuantity($quantity);

        try {
            return DB::transaction(function () use ($actor, $companyId, $warehouseId, $unitId, $quantity, $requestKey) {
                // Serialize posts to the same warehouse, including its first stock movement.
                $warehouse = DB::table('distribution_warehouses')->where('company_id', $companyId)
                    ->where('id', $warehouseId)->lockForUpdate()->first();
                abort_unless($warehouse, 404);

                if ($existing = $this->replay($companyId, $requestKey, $warehouseId, $unitId, $quantity)) {
                    return $existing;
                }

                $unit = DB::table('distribution_item_units')->where('company_id', $companyId)
                    ->where('id', $unitId)->lockForUpdate()->first();
                abort_unless($unit, 404);
                $factor = (int) $unit->base_units_per_unit;
                if ($factor < 1 || $quantity->isZero()) {
                    throw ValidationException::withMessages(['quantity' => 'The quantity and unit conversion must produce a nonzero movement.']);
                }

                $stockKey = ['company_id' => $companyId, 'warehouse_id' => $warehouseId, 'item_id' => (int) $unit->item_id];
                $current = DB::table('distribution_stock_balances')->where($stockKey)->lockForUpdate()->first();
                try {
                    $delta = $quantity->multipliedBy($factor)->toBigInteger()->toInt();
                    $balance = BigInteger::of((string) ($current->quantity_base_units ?? 0))->plus($delta)->toInt();
                } catch (MathException) {
                    throw ValidationException::withMessages(['quantity' => 'The quantity must fit as an exact, whole number of base units.']);
                }
                if ($balance < 0) {
                    throw ValidationException::withMessages(['quantity' => 'There is not enough stock at this warehouse.']);
                }

                $movement = DistributionStockMovement::create($stockKey + [
                    'item_unit_id' => $unitId,
                    'request_key' => $requestKey,
                    'quantity' => (string) $quantity,
                    'unit_code' => $unit->code,
                    'base_units_per_unit' => $factor,
                    'delta_base_units' => $delta,
                    'balance_after_base_units' => $balance,
                    'recorded_by' => $actor->getKey(),
                ]);
                DB::table('distribution_stock_balances')->updateOrInsert($stockKey, ['quantity_base_units' => $balance]);

                return $movement;
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            // A simultaneous retry for another warehouse can race the tenant-wide key.
            return $this->replay($companyId, $requestKey, $warehouseId, $unitId, $quantity) ?? throw $exception;
        }
    }

    /** @return array{debit: DistributionStockMovement, credit: DistributionStockMovement} */
    public function transfer(User $actor, int $sourceWarehouseId, int $destinationWarehouseId, int $unitId, string $quantity, string $requestKey): array
    {
        $companyId = $this->activeAdministratorCompanyId($actor);
        $requestKey = $this->normalizedRequestKey($requestKey);
        $quantity = $this->exactQuantity($quantity);
        if ($sourceWarehouseId === $destinationWarehouseId) {
            throw ValidationException::withMessages(['destination_warehouse_id' => 'Choose a different destination warehouse.']);
        }
        if (! $quantity->isPositive()) {
            throw ValidationException::withMessages(['quantity' => 'Transfer a positive quantity.']);
        }

        try {
            return DB::transaction(function () use ($actor, $companyId, $sourceWarehouseId, $destinationWarehouseId, $unitId, $quantity, $requestKey) {
                // Opposite-direction transfers acquire the same warehouse locks in the same order.
                $warehouseIds = [$sourceWarehouseId, $destinationWarehouseId];
                sort($warehouseIds, SORT_NUMERIC);
                foreach ($warehouseIds as $warehouseId) {
                    $warehouse = DB::table('distribution_warehouses')->where('company_id', $companyId)
                        ->where('id', $warehouseId)->lockForUpdate()->first(['id']);
                    abort_unless($warehouse, 404);
                }
                if ($prior = $this->replayTransfer($companyId, $requestKey, $sourceWarehouseId, $destinationWarehouseId, $unitId, $quantity)) {
                    return $prior;
                }

                $debit = $this->record($actor, $sourceWarehouseId, $unitId, (string) $quantity->negated(), (string) Str::uuid());
                $credit = $this->record($actor, $destinationWarehouseId, $unitId, (string) $quantity, (string) Str::uuid());
                DB::table('distribution_stock_transfers')->insert([
                    'company_id' => $companyId,
                    'request_key' => $requestKey,
                    'source_movement_id' => $debit->id,
                    'destination_movement_id' => $credit->id,
                ]);

                return ['debit' => $debit, 'credit' => $credit];
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            // Disjoint warehouse pairs can race a reused company request key.
            // Both movements have already rolled back before resolving that race.
            return $this->replayTransfer($companyId, $requestKey, $sourceWarehouseId, $destinationWarehouseId, $unitId, $quantity)
                ?? throw $exception;
        }
    }

    /**
     * Read-only DS-02 preflight for a proposed goods receipt. Ordered amounts
     * are supplied by the caller until purchase orders have a durable ledger;
     * this result is never authority to post stock or a supplier payable.
     * Conversion factors are current snapshots and must be rechecked under a
     * write lock by any future posting operation.
     *
     * @param array<int, array{unit_id:int, ordered:string, received:string, damaged:string}> $lines
     * @return array<int, array<string, int|string>>
     */
    public function previewGoodsReceipt(User $actor, int $warehouseId, array $lines): array
    {
        $companyId = $this->activeAdministratorCompanyId($actor);
        abort_unless(DB::table('distribution_warehouses')->where('company_id', $companyId)
            ->where('id', $warehouseId)->exists(), 404);
        if (count($lines) < 1 || count($lines) > 100 || ! array_is_list($lines)) {
            throw ValidationException::withMessages(['lines' => 'Choose between 1 and 100 receipt lines.']);
        }

        $seen = [];
        foreach ($lines as $line) {
            if (! is_array($line) || ! isset($line['unit_id']) || ! is_int($line['unit_id']) || $line['unit_id'] < 1
                || ! isset($line['ordered'], $line['received'], $line['damaged'])
                || ! is_string($line['ordered']) || ! is_string($line['received']) || ! is_string($line['damaged'])) {
                throw ValidationException::withMessages(['lines' => 'Each receipt line needs a unit and exact quantities.']);
            }
            $unitId = $line['unit_id'];
            if (isset($seen[$unitId])) {
                throw ValidationException::withMessages(['lines' => 'A unit may appear only once in this preview.']);
            }
            $seen[$unitId] = true;
        }
        // Read the bounded conversion set together so a concurrent edit cannot
        // mix old and new factors across lines in one advisory preview.
        $units = DB::table('distribution_item_units as u')
            ->join('distribution_items as i', 'i.id', '=', 'u.item_id')
            ->where('u.company_id', $companyId)->where('i.company_id', $companyId)
            ->whereIn('u.id', array_keys($seen))
            ->get(['u.id', 'u.item_id', 'u.code', 'u.base_units_per_unit', 'i.sku', 'i.name', 'i.base_unit'])
            ->keyBy('id');
        $result = [];
        foreach ($lines as $index => $line) {
            $unitId = $line['unit_id'];
            $unit = $units->get($unitId);
            abort_unless($unit, 404);
            // SQLite can retain fractional or mixed text in an integer column.
            // Never silently truncate a conversion in an exact receipt preview.
            // Reject floats before filter_var converts them to strings. PHP's
            // display precision can round a near-integer conversion to a whole unit.
            $rawFactor = $unit->base_units_per_unit;
            $factor = is_int($rawFactor) || is_string($rawFactor)
                ? filter_var($rawFactor, FILTER_VALIDATE_INT)
                : false;
            // Use the same unsigned-integer bound in SQLite previews and MariaDB.
            if ($factor === false || $factor < 1 || $factor > 4_294_967_295) {
                throw ValidationException::withMessages(['lines' => 'The unit conversion is unavailable.']);
            }
            try {
                $ordered = $this->receiptBaseUnits($line['ordered'], $factor);
                $received = $this->receiptBaseUnits($line['received'], $factor);
                $damaged = $this->receiptBaseUnits($line['damaged'], $factor);
            } catch (MathException $exception) {
                throw ValidationException::withMessages(['lines' => 'Quantities must convert to exact whole base units.']);
            } catch (ValidationException $exception) {
                // Keep preview validation on its public `lines` field even when
                // the shared stock quantity parser rejects the input first.
                if (isset($exception->errors()['lines'])) {
                    throw $exception;
                }
                throw ValidationException::withMessages(['lines' => 'Enter exact nonnegative receipt quantities.']);
            }
            if ($ordered < 1 || $damaged > $received) {
                throw ValidationException::withMessages(['lines' => 'Ordered quantity must be positive and damage cannot exceed receipt.']);
            }
            $accepted = $received - $damaged;
            $result[] = [
                'line' => $index + 1, 'item_id' => (int) $unit->item_id,
                'sku' => $unit->sku, 'name' => $unit->name, 'base_unit' => $unit->base_unit,
                'unit_id' => $unitId, 'unit_code' => $unit->code, 'base_units_per_unit' => $factor,
                'ordered_base_units' => $ordered, 'received_base_units' => $received,
                'damaged_base_units' => $damaged, 'accepted_base_units' => $accepted,
                'received_variance_base_units' => $received - $ordered,
                'variance_base_units' => $accepted - $ordered,
                'status' => $accepted < $ordered ? 'partial' : ($accepted > $ordered ? 'over' : 'exact'),
            ];
        }
        return $result;
    }

    /** Read-only item totals in first appearance order, alongside the original unit discrepancies. */
    public function reconcileGoodsReceipt(User $actor, int $warehouseId, array $lines): array
    {
        $preview = $this->previewGoodsReceipt($actor, $warehouseId, $lines);
        $fields = ['ordered_base_units', 'received_base_units', 'damaged_base_units', 'accepted_base_units'];
        $items = [];
        $reviewLineNumbers = [];
        $supplierReview = [];
        foreach ($preview as $line) {
            $id = $line['item_id'];
            // Opposite pack variances may cancel in the item totals. Point
            // reviewers back to the original lines without changing stock math.
            if ($line['variance_base_units'] !== 0 || $line['damaged_base_units'] > 0) {
                $reviewLineNumbers[] = $line['line'];
                $supplierReview[$id] ??= [
                    'item_id' => $id, 'sku' => $line['sku'], 'name' => $line['name'],
                    'base_unit' => $line['base_unit'], 'lines' => [],
                ];
                $supplierReview[$id]['lines'][] = $line['line'];
            }

            $items[$id] ??= ['item_id' => $id] + array_fill_keys($fields, 0);
            foreach ($fields as $field) {
                if ($line[$field] > PHP_INT_MAX - $items[$id][$field]) {
                    throw ValidationException::withMessages(['lines' => 'The combined item quantity exceeds the supported range.']);
                }
                $items[$id][$field] += $line[$field];
            }
        }

        $exceptions = [];
        foreach ($items as $id => $item) {
            $ordered = $item['ordered_base_units'];
            $variance = $item['accepted_base_units'] - $ordered;
            $items[$id]['received_variance_base_units'] = $item['received_base_units'] - $ordered;
            $items[$id]['variance_base_units'] = $variance;
            $items[$id]['status'] = $variance < 0 ? 'partial' : ($variance > 0 ? 'over' : 'exact');

            // Supplier follow-up uses net usable quantities in the item's base
            // unit. Damage is informational and must not be added to shortage.
            if (isset($supplierReview[$id])) {
                $supplierReview[$id] += [
                    'short' => max(0, -$variance), 'excess' => max(0, $variance),
                    'damaged' => $item['damaged_base_units'],
                ];
            }

            // Review only. Damage is already excluded from accepted quantity.
            // Even an exact net delivery may contain damaged stock.
            if ($variance !== 0 || $item['damaged_base_units'] > 0) {
                $exceptions[] = [
                    'item_id' => $id,
                    'received_variance_base_units' => $items[$id]['received_variance_base_units'],
                    'damaged_base_units' => $item['damaged_base_units'],
                    'accepted_short_base_units' => max(0, -$variance),
                    'accepted_excess_base_units' => max(0, $variance),
                ];
            }
        }

        return [
            'lines' => $preview,
            'items' => array_values($items),
            'exceptions' => $exceptions,
            'review_line_numbers' => $reviewLineNumbers,
            'supplier_review' => array_values($supplierReview),
        ];
    }

    private function receiptBaseUnits(string $quantity, int $factor): int
    {
        $value = $this->exactQuantity($quantity);
        if ($value->isNegative()) {
            throw ValidationException::withMessages(['lines' => 'Receipt quantities cannot be negative.']);
        }
        return $value->multipliedBy($factor)->toBigInteger()->toInt();
    }

    /**
     * Current balance and one newest-first page for a single warehouse and item.
     * The current balance can change between pages; the cursor advances through
     * the immutable movement rows without repeating newer movements.
     */
    public function stockAt(User $actor, int $warehouseId, int $itemId, int $pageSize = 50, ?int $beforeMovementId = null): array
    {
        $companyId = $this->activeAdministratorCompanyId($actor);

        if ($pageSize < 1 || $pageSize > 100) {
            throw ValidationException::withMessages(['page_size' => 'Choose between 1 and 100 movements per page.']);
        }
        if ($beforeMovementId !== null && $beforeMovementId < 1) {
            throw ValidationException::withMessages(['before_movement_id' => 'Use a positive movement ID.']);
        }

        return DB::transaction(function () use ($companyId, $warehouseId, $itemId, $pageSize, $beforeMovementId) {
            // Readers share the warehouse lock. Posts take it exclusively before
            // writing either ledger table, so the balance and page agree.
            $warehouse = DB::table('distribution_warehouses')->where('company_id', $companyId)
                ->where('id', $warehouseId)->sharedLock()->first(['id', 'code', 'name']);
            abort_unless($warehouse, 404);
            $item = DB::table('distribution_items')->where('company_id', $companyId)
                ->where('id', $itemId)->first(['id', 'sku', 'name', 'base_unit']);
            abort_unless($item, 404);

            $stockKey = ['company_id' => $companyId, 'warehouse_id' => $warehouseId, 'item_id' => $itemId];
            $balance = DB::table('distribution_stock_balances')->where($stockKey)->value('quantity_base_units');
            $rows = DistributionStockMovement::query()->where($stockKey)
                ->when($beforeMovementId !== null, fn ($query) => $query->where('id', '<', $beforeMovementId))
                ->orderByDesc('id')->limit($pageSize + 1)
                ->get(['id', 'quantity', 'unit_code', 'base_units_per_unit', 'delta_base_units', 'balance_after_base_units', 'created_at']);
            $page = $rows->take($pageSize);

            return [
                'warehouse' => (array) $warehouse,
                'item' => (array) $item,
                'quantity_base_units' => (int) ($balance ?? 0),
                'movements' => $page->map(fn (DistributionStockMovement $movement) => [
                    'id' => (int) $movement->id,
                    'quantity' => $movement->quantity,
                    'unit_code' => $movement->unit_code,
                    'base_units_per_unit' => $movement->base_units_per_unit,
                    'delta_base_units' => $movement->delta_base_units,
                    'balance_after_base_units' => $movement->balance_after_base_units,
                    'created_at' => $movement->created_at->toISOString(),
                ])->all(),
                'next_before_movement_id' => $rows->count() > $pageSize ? (int) $page->last()->id : null,
            ];
        }, 3);
    }

    private function administratorCompanyId(User $actor): int
    {
        $companyId = (int) $actor->company_id;
        abort_unless($actor->exists && $companyId && User::query()->whereKey($actor->getKey())
            ->where('company_id', $companyId)->where('role', 'company_admin')->where('is_active', true)->exists(), 403);

        return $companyId;
    }

    private function activeAdministratorCompanyId(User $actor): int
    {
        $companyId = $this->administratorCompanyId($actor);
        if (app()->bound('currentCompanyId') && app('currentCompanyId')) {
            abort_unless((int) app('currentCompanyId') === $companyId, 403);
        }
        abort_unless(Company::query()->whereKey($companyId)->where('company_status', 'active')->exists(), 403);

        return $companyId;
    }

    private function normalizedRequestKey(string $requestKey): string
    {
        if (! Str::isUuid($requestKey)) {
            throw ValidationException::withMessages(['request_key' => 'Use a valid request key.']);
        }

        return strtolower($requestKey);
    }

    private function exactQuantity(string $quantity): BigDecimal
    {
        if (! preg_match('/\A-?(0|[1-9]\d{0,11})(\.\d{1,6})?\z/', $quantity)) {
            throw ValidationException::withMessages(['quantity' => 'Enter an exact quantity with up to six decimal places.']);
        }

        return BigDecimal::of($quantity)->toScale(6);
    }

    /** @return array{debit: DistributionStockMovement, credit: DistributionStockMovement}|null */
    private function replayTransfer(int $companyId, string $requestKey, int $sourceWarehouseId, int $destinationWarehouseId, int $unitId, BigDecimal $quantity): ?array
    {
        $transfer = DB::table('distribution_stock_transfers')->where('company_id', $companyId)->where('request_key', $requestKey)->first();
        if (! $transfer) {
            return null;
        }
        $movements = DistributionStockMovement::query()->where('company_id', $companyId)
            ->whereKey([$transfer->source_movement_id, $transfer->destination_movement_id])->get()->keyBy('id');
        $debit = $movements->get($transfer->source_movement_id);
        $credit = $movements->get($transfer->destination_movement_id);
        if (! $debit || ! $credit || (int) $debit->warehouse_id !== $sourceWarehouseId
            || (int) $credit->warehouse_id !== $destinationWarehouseId || (int) $debit->item_unit_id !== $unitId
            || (int) $credit->item_unit_id !== $unitId || $credit->quantity !== (string) $quantity
            || $debit->quantity !== (string) $quantity->negated()) {
            throw ValidationException::withMessages(['request_key' => 'This request key was already used for a different stock transfer.']);
        }

        return ['debit' => $debit, 'credit' => $credit];
    }

    private function replay(int $companyId, string $requestKey, int $warehouseId, int $unitId, BigDecimal $quantity): ?DistributionStockMovement
    {
        $previous = DistributionStockMovement::query()->where('company_id', $companyId)->where('request_key', $requestKey)->first();
        if ($previous && ((int) $previous->warehouse_id !== $warehouseId || (int) $previous->item_unit_id !== $unitId
            || $previous->quantity !== (string) $quantity)) {
            throw ValidationException::withMessages(['request_key' => 'This request key was already used for a different stock movement.']);
        }

        return $previous;
    }
}
