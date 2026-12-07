<?php

namespace App\Models;

use App\Models\Scopes\CompanyScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class HealthLabOrderItem extends Model
{
    protected $fillable = [
        'company_id', 'health_lab_test_id', 'test_code', 'test_name', 'price_paisa', 'unit_cost_paisa',
        'reference_range', 'formula_definition',
    ];

    protected $casts = [
        'price_paisa' => 'integer',
        'unit_cost_paisa' => 'integer',
        'reference_range' => 'array',
        'formula_definition' => 'array',
    ];

    protected $hidden = ['unit_cost_paisa'];

    protected static function booted(): void
    {
        static::addGlobalScope(new CompanyScope);
        static::updating(function (self $item): void {
            if ($item->isDirty(['unit_cost_paisa', 'reference_range', 'formula_definition'])) {
                throw new \LogicException('The laboratory order cost, reference range and formula are fixed at placement.');
            }
        });
    }

    public function specimens(): HasMany
    {
        return $this->hasMany(HealthLabSpecimen::class)->orderByDesc('sequence');
    }

    public function latestSpecimen(): HasOne
    {
        return $this->hasOne(HealthLabSpecimen::class)->latestOfMany('sequence');
    }

    public function results(): HasMany
    {
        return $this->hasMany(HealthLabResult::class)->orderByDesc('revision');
    }

    public function latestResult(): HasOne
    {
        return $this->hasOne(HealthLabResult::class)->latestOfMany('revision');
    }
}
