<?php

namespace App\Models;

use App\Models\Scopes\CompanyScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class HealthLabTestPanel extends Model
{
    protected $fillable = ['company_id', 'code', 'name', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    protected static function booted(): void
    {
        static::addGlobalScope(new CompanyScope);
    }

    public function tests(): BelongsToMany
    {
        return $this->belongsToMany(HealthLabTest::class, 'health_lab_test_panel_members');
    }
}
