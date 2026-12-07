<?php

namespace App\Models;

use App\Models\Scopes\CompanyScope;
use App\Services\HealthScopeService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HealthLabCollectionCentre extends Model
{
    protected $fillable = ['company_id', 'branch_id', 'code', 'name', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    protected static function booted(): void
    {
        static::addGlobalScope(new CompanyScope);
    }

    public static function visibleTo(User $user): Builder
    {
        return HealthScopeService::applyBranchScope(self::query()->where('company_id', $user->company_id), $user);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
